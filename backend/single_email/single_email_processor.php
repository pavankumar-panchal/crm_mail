<?php
// Single email processor: validate -> domain verify -> smtp verify
// Accepts POST: email, user_id, optional user_name

// Suppress deprecated/notice-level warnings so only JSON is output
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
ini_set('display_errors', '0');
// Allow enough time for multi-port SMTP probing
@set_time_limit(60);

require_once __DIR__ . '/../config/db.php';

// Project-root-relative path constant. Functions that read/write files outside their own
// directory (config/disposable_domains.txt, storage/) must use this instead of their own
// __DIR__ — a __DIR__-relative path silently breaks the moment that function moves to a
// different file/directory, which is exactly what happened during the modules/ split below:
// smtp_log()/is_disposable_domain() used __DIR__.'/../...' assuming they still lived directly in
// includes/, so once they moved into includes/modules/ that path resolved one level too deep
// (includes/storage/ and includes/config/, neither of which exist) — silently breaking log
// writes AND silently falling back from the 8,574-domain disposable list to a ~60-domain
// hardcoded fallback, with no error, because both failure points are wrapped in is_dir()/
// is_readable() checks that just treat "wrong path" the same as "file legitimately absent".
if (!defined('APP_ROOT_DIR')) define('APP_ROOT_DIR', dirname(__DIR__));

// Split out of this file (2024→2025-08 was a single ~2200-line file) into focused modules under
// includes/modules/ — organizational only, not architectural: this is a procedural codebase with
// no namespacing, so every function here is still a plain global function regardless of which
// file it's defined in. Order matters only in that each module must be loaded before anything
// that calls its functions — smtp_protocol.php, for instance, calls cache.php's domain_cache_*()
// and dns_resolution.php's resolve_mx_tiers(), so both must load first.
require_once __DIR__ . '/modules/logging.php';
require_once __DIR__ . '/modules/classification.php';
require_once __DIR__ . '/modules/validation_rules.php';
require_once __DIR__ . '/modules/cache.php';
require_once __DIR__ . '/modules/dns_resolution.php';
require_once __DIR__ . '/modules/smtp_protocol.php';

// HTTP-only bootstrapping (headers, OPTIONS preflight, bearer auth) — skipped when this file is
// included purely for its function definitions (e.g. retry_processor.php running from cron,
// which has no HTTP request/headers/Authorization to check in the first place). Without this
// guard, a CLI include died immediately on "missing_authorization" before ever reaching the
// retry-queue logic it was included for.
if (!defined('SMTP_INCLUDE_ONLY')) {
    header('Content-Type: application/json');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }

    // Use the existing DB-backed token validator and require a Bearer token
    require_once __DIR__ . '/../oauth/validate_token.php';
    require_bearer();
}

// Only expose raw DB/exception details when APP_DEBUG is on (local/dev); never in production
function is_app_debug()
{
    $debugEnv = getenv('APP_DEBUG');
    return ($debugEnv === '1' || strcasecmp($debugEnv ?: '', 'true') === 0);
}

// Require that the authenticated user's email is verified — same CLI/HTTP-only split as the
// bootstrapping above, since this depends on $GLOBALS['oauth_user_id'] which only require_bearer()
// (HTTP-only) ever sets. retry_processor.php re-verifies each already-queued email directly by
// email_id, not on behalf of an authenticated user, so this check doesn't apply to it.
if (!defined('SMTP_INCLUDE_ONLY')) {
try {
    // Ensure the column exists (best effort, ignore errors if not permitted)
    try {
        $colRes = $conn->query("SHOW COLUMNS FROM users LIKE 'email_verified'");
        if ($colRes && $colRes->num_rows === 0) {
            @$conn->query("ALTER TABLE users ADD COLUMN email_verified TINYINT(1) NOT NULL DEFAULT 0");
        }
    } catch (Throwable $e) {
        // ignore
    }

    $authUserId = isset($GLOBALS['oauth_user_id']) ? (int)$GLOBALS['oauth_user_id'] : 0;
    if ($authUserId <= 0) {
        http_response_code(401);
        echo json_encode(['error' => 'unauthorized', 'message' => 'Missing or invalid authentication']);
        exit;
    }
    $stmtChk = $conn->prepare('SELECT email_verified FROM users WHERE id = ? LIMIT 1');
    if ($stmtChk) {
        $stmtChk->bind_param('i', $authUserId);
        $stmtChk->execute();
        $resChk = $stmtChk->get_result();
        if (!$rowChk = $resChk->fetch_assoc()) {
            $stmtChk->close();
            http_response_code(401);
            echo json_encode(['error' => 'unauthorized', 'message' => 'User not found']);
            exit;
        }
        $stmtChk->close();
        $isVerified = (int)($rowChk['email_verified'] ?? 0) === 1;
        if (!$isVerified) {
            http_response_code(403);
            echo json_encode(['error' => 'forbidden', 'message' => 'Email not verified. Please verify your email to use this endpoint.']);
            exit;
        }
    } else {
        http_response_code(500);
        echo json_encode(['error' => 'server_error']);
        exit;
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'server_error']);
    exit;
}
}



















































// MAIN: accept POST input, JSON body, or GET for quick testing; run validation, domain & smtp checks
// Guard: skip execution when included by other scripts (e.g. retry_processor.php)
if (!defined('SMTP_INCLUDE_ONLY')) {
try {
    $requestStartTime = microtime(true);
    // Gather input from POST form-data, JSON body, or GET (for quick manual testing)
    $input = [];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = $_POST;
        $raw = trim(file_get_contents('php://input'));
        if ($raw !== '') {
            $json = json_decode($raw, true);
            if (is_array($json)) {
                // JSON body fields take precedence
                $input = array_merge($input, $json);
            } elseif (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'json') !== false) {
                // Content-Type explicitly claimed JSON but it didn't parse — a real client error,
                // worth a clear message. A non-JSON Content-Type (form-data/urlencoded) failing to
                // parse as JSON is expected and not an error — $_POST already has those fields.
                http_response_code(400);
                echo json_encode(['error' => 'invalid_json', 'message' => 'Malformed JSON body: ' . json_last_error_msg()]);
                exit;
            }
        }
    } else {
        http_response_code(405);
        echo json_encode(['error' => 'method_not_allowed']);
        exit;
    }

    // Default behavior: return compact/minimal JSON unless caller requests full output via full=1
    $full_requested = false;
    $rawFullFlag = $input['full'] ?? $input['full_response'] ?? $input['full_output'] ?? null;
    if (!is_null($rawFullFlag)) {
        $tmp = filter_var($rawFullFlag, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $full_requested = ($tmp === null) ? false : $tmp;
    }

    // user_id is optional now; use 0 for anonymous/non-authenticated calls.
    // If protected by oauth/validate_token.php upstream, map oauth token client to user_id
    $user_id = intval($input['user_id'] ?? 0);
    if ($user_id === 0) {
        if (isset($GLOBALS['oauth_user_id'])) {
            $user_id = (int)$GLOBALS['oauth_user_id'];
        } elseif (isset($GLOBALS['oauth_client_id']) && is_string($GLOBALS['oauth_client_id'])) {
            if (preg_match('/^(verify|api):user:(\d+)$/', $GLOBALS['oauth_client_id'], $m)) {
                $user_id = intval($m[2]);
            }
        }
    }
    // Rate limit per authenticated caller (falls back to IP if somehow unauthenticated — shouldn't
    // happen since require_bearer() already ran, but defensive). Complements the existing
    // domain-level throttle (which protects mail servers we probe) by bounding total request
    // volume per caller — the real defense against this endpoint being used as an open SMTP-probe
    // proxy, or a buggy client looping indefinitely. 300/hour is generous for real bulk-verify use.
    $rateLimitKey = $user_id > 0 ? "single_email:user:$user_id" : "single_email:ip:" . (get_request_client_ip() ?? 'unknown');
    if (!client_rate_limit_check($conn, $rateLimitKey, 3600, 300)) {
        http_response_code(429);
        echo json_encode(['error' => 'rate_limited', 'message' => 'Too many verification requests. Please slow down and try again later.']);
        exit;
    }

    $user_name = trim($input['user_name'] ?? '');
    // accept email, raw_email, or email_id as input keys (email_id kept for backward compatibility)
    $input_email = trim($input['email'] ?? $input['raw_email'] ?? $input['email_id'] ?? '');
    // no longer require user_id; proceed with anonymous (user_id=0) if not provided
    if ($input_email === '') {
        http_response_code(400);
        echo json_encode(build_compact('', 'invalid', '', '', 'invalid', false, false, 'email is required'));
        exit;
    }

    // Normalize and sanitize like CSV flow
    $raw_input_email = $input_email;
    $email = normalize_gmail_for_processor($input_email);
    $email = preg_replace('/[^\x20-\x7E]/', '', $email);
    $emailKey = strtolower($email);

    // capture client IP for logging, storage, and rate limiting (shared helper, config/db.php)
    $client_ip = get_request_client_ip();

    // validate full email before DB work
    if (!is_valid_email($email)) {
        http_response_code(400);
        echo json_encode(build_compact($input_email, 'invalid', '', '', 'invalid', false, false, 'Invalid email format'));
        exit;
    }

    // ── 24-hour per-email result cache ────────────────────────────────────────────────────────
    // Same email checked again within 24h returns the identical compact response immediately —
    // skips domain resolution AND the live SMTP handshake entirely, not just one step of it.
    // Only applies to the standard compact response; full_requested always runs fresh since the
    // full payload includes DB state (email_id, per-request timestamps) a cache entry can't carry.
    if (empty($full_requested)) {
        $cachedCompact = validation_cache_get($conn, $emailKey, 'email');
        if ($cachedCompact !== null) {
            record_request_metric($conn, 'single-email', $requestStartTime, true, $cachedCompact['status'] ?? 'unknown');
            echo json_encode($cachedCompact, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
    }

    // Duplicate check: if the email already exists, reuse the row (do not error).
    // When a user_id is provided (>0) prefer user-scoped duplicate lookup so each user has their own entries.
    $existing = false;
    $email_id = null;
    if ($user_id > 0) {
        $stmt = $conn->prepare("SELECT id FROM emails WHERE user_id = ? AND LOWER(raw_emailid) = LOWER(?) LIMIT 1");
        if ($stmt) {
            $stmt->bind_param('is', $user_id, $email);
            $stmt->execute();
            $r = $stmt->get_result();
            if ($r && $row = $r->fetch_assoc()) {
                $existing = true;
                $email_id = intval($row['id']);
            }
            $stmt->close();
        }
    } else {
        $stmt = $conn->prepare("SELECT id FROM emails WHERE LOWER(raw_emailid) = LOWER(?) LIMIT 1");
        if ($stmt) {
            $stmt->bind_param('s', $email);
            $stmt->execute();
            $r = $stmt->get_result();
            if ($r && $row = $r->fetch_assoc()) {
                $existing = true;
                $email_id = intval($row['id']);
            }
            $stmt->close();
        }
    }

    list($sp_account, $sp_domain) = explode('@', $email) + [null, null];
    if ($sp_account === null || !is_valid_account_name($sp_account)) {
        echo json_encode(build_compact($email, 'invalid', $sp_domain ?? '', '', 'invalid', false, false, 'Invalid account name in email'));
        exit;
    }

    // ── Email classification (computed before SMTP to allow fast-fail) ──────────────────────────
    $isDisposable = is_disposable_domain($sp_domain);
    $isRoleBased  = is_role_based_account($sp_account);
    $isFreeEmail  = is_free_email_domain($sp_domain);

    // Resolve primary MX record for display (robust: getmxrr + dns_get_record fallback)
    $mxHosts = resolve_mx($conn, $sp_domain);
    $primaryMxRecord = $mxHosts[0] ?? '';
    $smtpProvider = detect_smtp_provider($primaryMxRecord);
    // hasMX is true if we found a dedicated MX record (not just an A-record fallback)
    // A domain is considered to have MX if the resolved host differs from the domain itself,
    // OR if getmxrr/dns_get_record(MX) returned any result.
    $hasMX = !empty($primaryMxRecord) && ($primaryMxRecord !== $sp_domain || @dns_get_record($sp_domain, DNS_MX) !== []);

    // Exclusions
    $excludedAccounts = get_excluded_accounts($conn);
    $excludedDomains = get_excluded_domains_with_ips($conn);
    $domain_verified = 0;
    $domain_status = 0;
    $validation_response = 'Not Verified Yet';
    if (in_array(strtolower($sp_account), $excludedAccounts)) {
        $domain_verified = 1;
        $domain_status = 1;
        $validation_response = 'Excluded: Account';
    } elseif (array_key_exists(strtolower($sp_domain), $excludedDomains)) {
        $domain_verified = 1;
        $domain_status = 1;
        $validation_response = $excludedDomains[strtolower($sp_domain)];
    }

    // Insert into emails only when not existing
    if (!$existing) {
        // ensure client_ip column exists (safe to run; will be skipped if already present)
        $colCheck = $conn->query("SHOW COLUMNS FROM emails LIKE 'client_ip'");
        if ($colCheck && $colCheck->num_rows === 0) {
            // best-effort alter; ignore errors to avoid hard failures on restricted DB users
            @$conn->query("ALTER TABLE emails ADD COLUMN client_ip VARCHAR(45) DEFAULT NULL AFTER domain_processed");
        }
        $dp = 0;
        if ($user_id > 0) {
            $ins = $conn->prepare("INSERT INTO emails (user_id, raw_emailid, sp_account, sp_domain, domain_verified, domain_status, validation_response, domain_processed, client_ip, csv_list_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)");
            if (!$ins) {
                $reason = 'DB insert prepare failed' . (is_app_debug() ? (': ' . $conn->error) : '');
                echo json_encode(build_compact($email, 'invalid', $sp_domain, '', 'invalid', false, false, $reason));
                exit;
            }
            $ins->bind_param('isssiisis', $user_id, $email, $sp_account, $sp_domain, $domain_verified, $domain_status, $validation_response, $dp, $client_ip);
        } else {
            $ins = $conn->prepare("INSERT INTO emails (raw_emailid, sp_account, sp_domain, domain_verified, domain_status, validation_response, domain_processed, client_ip, csv_list_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL)");
            if (!$ins) {
                $reason = 'DB insert prepare failed' . (is_app_debug() ? (': ' . $conn->error) : '');
                echo json_encode(build_compact($email, 'invalid', $sp_domain, '', 'invalid', false, false, $reason));
                exit;
            }
            $ins->bind_param('sssiisis', $email, $sp_account, $sp_domain, $domain_verified, $domain_status, $validation_response, $dp, $client_ip);
        }

        if (!$ins->execute()) {
            $err = $ins->error;
            $ins->close();
            $reason = 'Insert failed' . (is_app_debug() ? (': ' . $err) : '');
            echo json_encode(build_compact($email, 'invalid', $sp_domain, '', 'invalid', false, false, $reason));
            exit;
        }
        $email_id = $conn->insert_id;
        $ins->close();
    }

    $out = ['status' => 'success', 'email_id' => $email_id, 'email' => $email, 'account' => $sp_account, 'domain' => $sp_domain, 'excluded' => ($domain_verified === 1)];

    if ($domain_verified === 1) {
        // skip verification if excluded
        $out['validation'] = ['domain' => ['domain_verified' => 1, 'domain_status' => $domain_status, 'message' => $validation_response], 'smtp' => null, 'overall' => 'excluded'];
        // build minimal compact response for excluded entries
        $excluded_compact = [
            'email' => $email,
            'status' => 'valid',
            'confidence' => 100, // explicit allow-list entry, not a guess
            'domain' => $sp_domain,
            'resolved_ip' => '',
            'smtp_status' => 'valid',
            'EHLO' => 'valid',
            'RCPT_to' => 'valid',
            'reason' => $validation_response
        ];
        if (!empty($full_requested)) {
            echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } else {
            echo json_encode(build_compact($email, 'valid', $sp_domain, '', 'valid', true, true, $validation_response), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        exit;
    }

    // Run domain resolution
    $domainResult = resolve_domain($conn, $email_id);
    $out['validation']['domain'] = $domainResult;

    // ── Short-circuit SMTP for disposable emails and spam traps only ─────────────────────────
    // NOTE: Free-email providers (Gmail, Yahoo, Hotmail etc.) are NOT short-circuited here.
    // ZeroBounce/industry testing confirms Gmail returns proper 550 5.1.1 rejections for
    // non-existent mailboxes. Free-email only affects sub_status, NOT the SMTP flow.
    if ($isDisposable) {
        $smtpResult = [
            'validation_status'   => 'do_not_mail',
            'validation_response' => 'Disposable email provider',
            'domain_status'       => 0,
            'steps'               => ['smtp_connection' => false, 'ehlo' => false, 'starttls' => false, 'mail_from' => false, 'rcpt_to' => false],
            'ip'                  => null,
        ];
    } elseif (is_spamtrap($conn, $email)) {
        // ── Spam trap: immediately flag as do_not_mail ──────────────────────────────────────
        $smtpResult = [
            'validation_status'   => 'do_not_mail',
            'validation_response' => 'Known spam trap address',
            'domain_status'       => 0,
            'steps'               => ['smtp_connection' => false, 'ehlo' => false, 'starttls' => false, 'mail_from' => false, 'rcpt_to' => false],
            'ip'                  => null,
        ];
    } else {
        // ── Check retry queue: return cached result if a previous greylisted attempt resolved ─
        $retryCache = get_retry_result($conn, $email);
        if ($retryCache !== null) {
            $smtpResult = [
                'validation_status'   => $retryCache['final_status'],
                'validation_response' => $retryCache['final_response'] . ' (retry cache)',
                'domain_status'       => in_array($retryCache['final_status'], ['valid','risky','unknown'], true) ? 1 : 0,
                'steps'               => ['smtp_connection' => true, 'ehlo' => true, 'starttls' => false, 'mail_from' => true, 'rcpt_to' => ($retryCache['final_status'] === 'valid')],
                'ip'                  => null,
            ];
        } else {
            // ── Domain rate limiting: avoid hammering domains and triggering 421/450 blocks ──
            $throttleOk = domain_rate_limit_check($conn, $sp_domain);
            if (!$throttleOk) {
                $smtpResult = [
                    'validation_status'   => 'unknown',
                    'validation_response' => 'Domain rate limit reached; retry shortly',
                    'domain_status'       => 1,
                    'steps'               => ['smtp_connection' => false, 'ehlo' => false, 'starttls' => false, 'mail_from' => false, 'rcpt_to' => false],
                    'ip'                  => null,
                ];
            } else {
                // Run full SMTP verification for ALL emails including free-email providers.
                // Gmail/Yahoo return proper 550 5.1.1 for non-existent mailboxes from reputable IPs.
                $smtpResult = smtp_verify($conn, $email_id);

                // ── Queue for retry if greylisted ─────────────────────────────────────────
                if (($smtpResult['validation_status'] ?? '') === 'greylisted') {
                    queue_for_retry($conn, $email_id, $email, $sp_domain);
                }
            }
        }
    }
    $out['validation']['smtp'] = $smtpResult;

    // Prefer to show a single, primary IP for quick UI: use SMTP IP if available, otherwise the first resolved IP
    $primaryIp = null;
    if (!empty($smtpResult['ip']) && filter_var($smtpResult['ip'], FILTER_VALIDATE_IP)) {
        $primaryIp = $smtpResult['ip'];
    } elseif (!empty($domainResult['ips']) && is_array($domainResult['ips'])) {
        // pick first IPv4 preferred, otherwise first available
        $ipv4 = null;
        $ipv6 = null;
        foreach ($domainResult['ips'] as $candidate) {
            if (filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && $ipv4 === null) $ipv4 = $candidate;
            if (filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) && $ipv6 === null) $ipv6 = $candidate;
        }
        $primaryIp = $ipv4 ?? $ipv6 ?? ($domainResult['ips'][0] ?? null);
    }
    if ($primaryIp) {
        $out['validation']['domain']['ips'] = [$primaryIp];
        $out['validation']['domain']['message'] = $primaryIp;
    } else {
        $out['validation']['domain']['ips'] = [];
        $out['validation']['domain']['message'] = $domainResult['message'] ?? 'No IPs';
    }

    // Overall decision — map smtp verdict to final label
    $validVerdict = $smtpResult['validation_status'] ?? '';
    $verdictMap = [
        'valid'       => 'valid',
        'invalid'     => 'invalid',
        'risky'       => 'risky',
        'unknown'     => 'unknown',
        'greylisted'  => 'greylisted',  // 4xx temp defer — show honestly
        'retryable'   => 'retryable',   // soft-retry 4xx — show honestly
        'do_not_mail' => 'do_not_mail',
        'catch_all'   => 'valid',       // Show catch-all as valid top-level
    ];
    if ($validVerdict !== '' && isset($verdictMap[$validVerdict])) {
        $overall = $verdictMap[$validVerdict];
    } elseif (!empty($domainResult['resolved'])) {
        $overall = 'unknown';
    } else {
        $overall = 'invalid';
    }
    $out['validation']['overall'] = $overall;

    // ── Compute sub_status and final enriched status ─────────────────────────────────────────
    $smtpVerdictRaw = $smtpResult['validation_status'] ?? '';
    $respText = strtolower($smtpResult['validation_response'] ?? '');
    // catch_all: explicit verdict OR risky with catch-all phrasing
    $hasCatchPhrase = (
        strpos($respText, 'catch-all')    !== false ||
        strpos($respText, 'catch_all')    !== false ||
        strpos($respText, 'accept-all')   !== false ||
        strpos($respText, 'accept all')   !== false ||
        strpos($respText, 'accept-all provider') !== false
    );
    $isCatchAll = ($smtpVerdictRaw === 'catch_all') ||
                  ($hasCatchPhrase && $smtpVerdictRaw === 'risky');

    // Disposable → override status to do_not_mail
    if ($isDisposable) {
        $overall = 'do_not_mail';
    } elseif ($isCatchAll) {
        // user requested catch-all domains to return 'valid' top-level
        $overall = 'valid';
    }
    // Prepend sub_status
    $subStatus = compute_sub_status(
        $sp_account, $sp_domain,
        $smtpResult['validation_status'] ?? 'unknown',
        $smtpResult['validation_response'] ?? '',
        $isCatchAll, $isDisposable, $isRoleBased, $isFreeEmail, $hasMX
    );
    $out['validation']['overall'] = $overall;

    // Quick, human-friendly summary for fast decisions
    $quick_label = $overall;
    $quick_reason = '';
    // excluded case
    if (!empty($out['excluded']) && $out['excluded'] === true) {
        $quick_label = 'excluded';
        $quick_reason = $validation_response ?? ($out['validation']['domain']['message'] ?? 'Excluded by rules');
    } elseif (!empty($smtpResult['validation_status'])) {
        $quick_label = $isDisposable ? 'do_not_mail' : $smtpResult['validation_status'];
        $quick_reason = $smtpResult['validation_response'] ?? '';
    } elseif (!empty($domainResult['resolved'])) {
        $quick_label = 'unknown';
        $quick_reason = $domainResult['message'] ?? 'Domain resolves but SMTP not verified';
    } else {
        $quick_label = 'invalid';
        $quick_reason = $domainResult['message'] ?? ($smtpResult['validation_response'] ?? 'No MX/A records or SMTP response');
    }

    // Map to a simple boolean when possible (only `valid` => true)
    $quick_valid_bool = ($quick_label === 'valid');
    $out['result'] = $overall; // machine-friendly top-level result
    $out['quick_status'] = ['label' => $quick_label, 'is_valid' => $quick_valid_bool, 'reason' => $quick_reason];

    // Very short summary for quick consumption (single-line reason)
    $short_reason = is_string($quick_reason) ? preg_replace('/[\r\n\t]+/', ' ', trim($quick_reason)) : '';
    if (strlen($short_reason) > 180) $short_reason = substr($short_reason, 0, 177) . '...';
    $out['valid'] = $quick_valid_bool;
    $out['status'] = $quick_label;
    $out['reason'] = $short_reason;

    // Update csv_list counts for the related list(s) if any (safe, minimal)
    // We only touch csv_list stats aggregated from emails (keep relation only)
    $conn->query(
        "UPDATE csv_list cl JOIN (SELECT csv_list_id, COUNT(*) AS total_emails, SUM(CASE WHEN domain_status=1 THEN 1 ELSE 0 END) AS valid_count, SUM(CASE WHEN domain_status=0 THEN 1 ELSE 0 END) AS invalid_count FROM emails WHERE csv_list_id IS NOT NULL GROUP BY csv_list_id) e ON e.csv_list_id = cl.id SET cl.total_emails = e.total_emails, cl.valid_count = e.valid_count, cl.invalid_count = e.invalid_count"
    );

    // Compact response — ZeroBounce-style fields
    // smtp_status mirrors overall when catch_all overrides, otherwise use raw verdict
    $compactSmtpStatus = $isCatchAll ? 'catch_all' : ($smtpResult['validation_status'] ?? 'unknown');

    $compact = [
        'email'         => $email,
        'status'        => $overall,
        'sub_status'    => $subStatus,
        'confidence'    => compute_confidence_score($smtpVerdictRaw, $hasMX, $isCatchAll, $isDisposable),
        'free_email'    => $isFreeEmail,
        'domain'        => $sp_domain,
        'account'       => $sp_account,
        'resolved_ip'   => $primaryIp ?? '',
        'mx_found'      => $hasMX,
        'mx_record'     => $primaryMxRecord,
        'smtp_provider' => $smtpProvider,
        'smtp_status'   => $compactSmtpStatus,
        'EHLO'          => (!empty($smtpResult['steps']['ehlo']) ? 'valid' : 'invalid'),
        'RCPT_to'       => (!empty($smtpResult['steps']['rcpt_to']) ? 'valid' : 'invalid'),
    ];
    $out['compact'] = $compact;

    // Store in the 24h per-email cache — but only for stable/final verdicts. 'risky'/'unknown'/
    // 'greylisted' are explicitly inconclusive-for-now states (the retry queue exists precisely
    // to re-check them sooner than 24h), so freezing one of those into the cache for a full day
    // would fight the retry mechanism instead of complementing it.
    $cacheableVerdicts = ['valid', 'invalid', 'do_not_mail'];
    if (in_array($overall, $cacheableVerdicts, true)) {
        validation_cache_set($conn, $emailKey, 'email', $compact, 86400); // 24 hours
    }

    // write a simple request log into email_client_logs for analytics/debugging
    try {
        ensure_email_client_logs_dns_columns($conn);
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $route = $_SERVER['REQUEST_URI'] ?? null;
        $mxHostsChecked = !empty($mxHosts) ? implode(',', $mxHosts) : null;
        $resolvedIpUsed = $primaryIp ?? null;
        $logStmt = $conn->prepare("INSERT INTO email_client_logs (email_id, raw_email, client_ip, user_id, user_agent, route, mx_hosts_checked, resolved_ip_used) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        if ($logStmt) {
            $logStmt->bind_param('ississss', $email_id, $email, $client_ip, $user_id, $ua, $route, $mxHostsChecked, $resolvedIpUsed);
            $logStmt->execute();
            $logStmt->close();
        }
    } catch (Exception $e) {
        // do not fail main request on logging error
        sip_log('email_client_logs insert error: ' . $e->getMessage());
    }

    // Final output: by default return only compact minimal JSON; return full output only when full_requested is true
    record_request_metric($conn, 'single-email', $requestStartTime, false, $overall ?? 'unknown');
    if (!empty($full_requested)) {
        echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } else {
        echo json_encode($out['compact'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
} catch (Exception $e) {
    $errMsg = $e->getMessage();
    sip_log('Exception: ' . $errMsg . "\n" . $e->getTraceAsString());
    // write an explicit log file as well
    $logFile = __DIR__ . '/../storage/single_email_processor.log';
    @file_put_contents($logFile, date('c') . ' Exception: ' . $errMsg . "\n" . $e->getTraceAsString() . "\n\n", FILE_APPEND);
    if (isset($requestStartTime)) {
        record_request_metric($conn, 'single-email', $requestStartTime, false, 'error');
    }
    // Only include the raw exception message when APP_DEBUG is on; always logged to file above regardless
    http_response_code(500);
    $reason = 'Server error' . (is_app_debug() ? (': ' . $errMsg) : '');
    // return compact-shaped error
    echo json_encode(build_compact($input_email ?? '', 'invalid', '', '', 'invalid', false, false, $reason));
}
    exit; // only reached during real HTTP execution, never when included via SMTP_INCLUDE_ONLY —
          // this exit used to sit outside the guard entirely, which meant retry_processor.php
          // (and anything else including this file for its functions) died here immediately,
          // before ever reaching its own logic that runs after the require.
} // end SMTP_INCLUDE_ONLY guard