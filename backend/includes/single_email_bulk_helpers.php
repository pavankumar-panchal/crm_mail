<?php
/**
 * Shared logic for talking to the single_email bulk validation service, used by both
 * the CLI cron script (single_email_bulk_bridge.php) and the browser-triggered API
 * endpoint (api/validate_emails.php). Kept as plain functions (not CLI-guarded) so
 * both call sites can require it directly.
 *
 * Design note on writeback: results are matched back to MailPilot's `emails` rows by
 * looking up raw_emailid at writeback time (not by carrying an in-memory submit-time
 * map), so a later, independent HTTP request (browser polling /api/validate_emails)
 * can perform writeback for a batch it didn't itself submit — the CLI script's
 * submit+poll+writeback happen in one process run, but the API endpoint's submit
 * (POST) and writeback (GET, once complete) are necessarily two separate requests.
 */

function single_email_http($method, $path, $config, $body = null)
{
    $ch = curl_init();
    $url = rtrim($config['base_url'], '/') . $path;
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => array_filter([
            'Authorization: Bearer ' . $config['bearer_token'],
            $body !== null ? 'Content-Type: application/json' : null,
        ]),
        CURLOPT_TIMEOUT => 60,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $raw = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        return [null, "cURL error: $err"];
    }
    $decoded = json_decode($raw, true);
    if ($httpCode >= 400) {
        return [null, "HTTP $httpCode: " . ($decoded['message'] ?? $raw)];
    }
    return [$decoded, null];
}

function single_email_humanize_sub_status($subStatus, $status)
{
    if ($subStatus === '' || $subStatus === null) {
        return ucfirst(str_replace('_', ' ', $status));
    }
    return ucfirst(str_replace('_', ' ', $subStatus));
}

/**
 * Pulls a batch of MailPilot's unvalidated emails and submits them to single_email.
 * Returns ['batch_id' => int, 'total_queued' => int, 'emails' => string[]] on success,
 * or ['error' => string] on failure. $workerId may be null to ignore worker_id sharding.
 */
function single_email_submit_batch($conn, array $config, ?int $workerId, int $batchSize, string $extraWhereSql = '')
{
    $where = "domain_processed = 0";
    $params = [];
    $types = '';
    if ($workerId !== null) {
        $where .= " AND worker_id = ?";
        $params[] = $workerId;
        $types .= 'i';
    }
    if ($extraWhereSql !== '') {
        // Caller-supplied, e.g. getUserFilterAnd() from includes/user_filtering.php —
        // already a trusted literal fragment ("AND user_id = 5"), not user input.
        $where .= " $extraWhereSql";
    }

    $stmt = $conn->prepare("SELECT raw_emailid FROM emails WHERE $where AND raw_emailid IS NOT NULL AND raw_emailid <> '' LIMIT ?");
    $types .= 'i';
    $params[] = $batchSize;
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $result = $stmt->get_result();

    $emails = [];
    while ($row = $result->fetch_assoc()) {
        $emails[] = $row['raw_emailid'];
    }
    $stmt->close();

    if (empty($emails)) {
        return ['error' => null, 'batch_id' => null, 'total_queued' => 0, 'emails' => []];
    }

    [$submitResp, $submitErr] = single_email_http('POST', '/api/bulk/submit', $config, ['emails' => $emails]);
    if ($submitErr) {
        return ['error' => $submitErr];
    }
    $batchId = $submitResp['batch_id'] ?? null;
    if (!$batchId) {
        return ['error' => 'submit response had no batch_id: ' . json_encode($submitResp)];
    }

    return [
        'error' => null,
        'batch_id' => (int)$batchId,
        'total_queued' => (int)($submitResp['total_queued'] ?? count($emails)),
        'workers_launched' => (int)($submitResp['workers_launched'] ?? 0),
        'emails' => $emails,
    ];
}

/** Live status for a batch — same shape single_email's own /api/bulk/status returns. */
function single_email_batch_status($config, int $batchId)
{
    return single_email_http('GET', "/api/bulk/status?batch_id=$batchId", $config);
}

/**
 * Fetches every result for a batch and writes it into MailPilot's schema:
 *  - emails: fast "current verdict" columns (domain_status only becomes 1 on an exact
 *    'valid' verdict — this gates real campaign sends elsewhere in the app, so it's
 *    deliberately conservative).
 *  - email_validation_results: full structured detail, one row per attempt.
 * Matches results back to MailPilot rows by raw_emailid (case-insensitive) rather than
 * relying on submit-time state, so this can run in a request that didn't submit the
 * batch itself. Returns the number of MailPilot rows updated.
 */
function single_email_writeback_batch($conn, array $config, int $batchId): int
{
    $offset = 0;
    $limit = 500;
    $written = 0;

    $selStmt = $conn->prepare("SELECT id FROM emails WHERE LOWER(raw_emailid) = LOWER(?)");
    $updStmt = $conn->prepare("
        UPDATE emails
        SET domain_processed = 1,
            domain_verified = 1,
            domain_status = ?,
            validation_status = ?,
            validation_response = ?
        WHERE id = ?
    ");
    $insStmt = $conn->prepare("
        INSERT INTO email_validation_results
            (email_id, email, status, sub_status, confidence, free_email, domain, account,
             resolved_ip, mx_found, mx_record, smtp_provider, smtp_status, ehlo_status,
             rcpt_to_status, source, source_batch_id, raw_response)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'single_email', ?, ?)
    ");

    do {
        [$resultsResp, $resultsErr] = single_email_http('GET', "/api/bulk/results?batch_id=$batchId&limit=$limit&offset=$offset", $config);
        if ($resultsErr) {
            break;
        }
        $rows = $resultsResp['results'] ?? [];
        foreach ($rows as $r) {
            $email = strtolower($r['email'] ?? '');
            if ($email === '') {
                continue;
            }
            $status = (string)($r['status'] ?? 'unknown');
            $subStatus = (string)($r['sub_status'] ?? '');
            $domainStatus = ($status === 'valid') ? 1 : 0;
            $readableResponse = single_email_humanize_sub_status($subStatus, $status);
            $rawJson = json_encode($r);

            $confidence = isset($r['confidence']) ? intval($r['confidence']) : null;
            $freeEmail = !empty($r['free_email']) ? 1 : 0;
            $domain = $r['domain'] ?? null;
            $account = $r['account'] ?? null;
            $resolvedIp = $r['resolved_ip'] ?? null;
            $mxFound = !empty($r['mx_found']) ? 1 : 0;
            $mxRecord = $r['mx_record'] ?? null;
            $smtpProvider = $r['smtp_provider'] ?? null;
            $smtpStatus = $r['smtp_status'] ?? null;
            $ehloStatus = $r['EHLO'] ?? null;
            $rcptToStatus = $r['RCPT_to'] ?? null;

            // Match to every MailPilot row with this address (a re-imported list can
            // create more than one), not just the one that happened to be in this batch.
            $selStmt->bind_param('s', $email);
            $selStmt->execute();
            $matchRes = $selStmt->get_result();
            while ($match = $matchRes->fetch_assoc()) {
                $emailId = (int)$match['id'];

                $updStmt->bind_param('issi', $domainStatus, $status, $readableResponse, $emailId);
                $updStmt->execute();

                $insStmt->bind_param(
                    'isssiisssisssssis',
                    $emailId, $email, $status, $subStatus, $confidence, $freeEmail, $domain, $account,
                    $resolvedIp, $mxFound, $mxRecord, $smtpProvider, $smtpStatus, $ehloStatus,
                    $rcptToStatus, $batchId, $rawJson
                );
                $insStmt->execute();

                $written++;
            }
        }
        $offset += $limit;
    } while (count($rows) === $limit);

    $selStmt->close();
    $updStmt->close();
    $insStmt->close();

    return $written;
}
