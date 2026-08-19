<?php
/**
 * GET /api/bulk/results?batch_id=123&limit=500&offset=0 — per-email results for a batch,
 * paginated. Scoped to the authenticated user's own batches, same as api_status.php.
 *
 * Reads the submitted email list from Redis (bulk:emails_list:$batchId — a permanent record,
 * never drained by workers), then looks each one up in bulk:results:$batchId (a Redis HASH the
 * worker writes the full compact result into right after validate_email_core() returns).
 *
 * NOT queried from `emails WHERE csv_list_id = ?` — that column doesn't reliably identify a
 * batch's rows: validate_email_core() reuses an existing row for a repeated (user_id, email) pair
 * without updating csv_list_id, and worse, a 24h whole-result cache hit returns a real answer
 * WITHOUT EVER TOUCHING THE DATABASE AT ALL (see validate_email_core()'s early-return on a
 * validation_cache hit). The Redis hash is the only place that second case's result reliably
 * exists — falls back to a DB lookup by (user_id, email) for batches processed before this hash
 * existed, since that at least catches the "reused an existing row" case.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../oauth/validate_token.php';
require_once __DIR__ . '/queue_lib.php';
require_bearer();
$userId = require_verified_user($conn);

header('Content-Type: application/json');

$batchId = trim((string)($_GET['batch_id'] ?? ''));
if ($batchId === '' || !ctype_digit($batchId)) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_request', 'message' => 'batch_id (integer) is required']);
    exit;
}
$limit = isset($_GET['limit']) ? max(1, min(2000, (int)$_GET['limit'])) : 500;
$offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;

$stmt = $conn->prepare('SELECT user_id, total_emails FROM csv_list WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $batchId);
$stmt->execute();
$batchRow = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$batchRow || (int)$batchRow['user_id'] !== $userId) {
    http_response_code(404); // same "don't reveal other users' batch IDs" reasoning as api_status.php
    echo json_encode(['error' => 'not_found', 'message' => "Batch $batchId not found"]);
    exit;
}

$redis = get_redis();
$keys = bulk_redis_keys($batchId);
$pageEmails = $redis->lrange($keys['emails_list'], $offset, $offset + $limit - 1);

$rows = [];
if (!empty($pageEmails)) {
    // Fallback DB lookup only for whatever the Redis hash doesn't have (older batches processed
    // before 'results_hash' existed, or the rare case a worker crashed between validating and
    // writing to the hash) — same (user_id, LOWER(email)) matching validate_email_core() itself
    // uses to de-duplicate.
    $needsDbFallback = [];
    foreach ($pageEmails as $email) {
        $cached = $redis->hget($keys['results_hash'], strtolower($email));
        if ($cached !== null) {
            $compact = json_decode($cached, true);
            $rows[$email] = is_array($compact) ? $compact : ['status' => 'unknown'];
        } else {
            $needsDbFallback[] = $email;
        }
    }

    if (!empty($needsDbFallback)) {
        $placeholders = implode(',', array_fill(0, count($needsDbFallback), '?'));
        $stmt = $conn->prepare(
            "SELECT raw_emailid, sp_domain, validation_status, validation_response, catch_all
             FROM emails WHERE user_id = ? AND LOWER(raw_emailid) IN ($placeholders)"
        );
        $params = array_map('strtolower', $needsDbFallback);
        $bindArgs = array_merge(['i' . str_repeat('s', count($params)), $userId], $params);
        $refs = [];
        foreach ($bindArgs as $k => $v) $refs[$k] = &$bindArgs[$k];
        call_user_func_array([$stmt, 'bind_param'], $refs);
        $stmt->execute();
        $res = $stmt->get_result();
        $byLower = [];
        while ($r = $res->fetch_assoc()) $byLower[strtolower($r['raw_emailid'])] = $r;
        $stmt->close();

        foreach ($needsDbFallback as $email) {
            $match = $byLower[strtolower($email)] ?? null;
            $rows[$email] = $match ? [
                'email'        => $email,
                'domain'       => $match['sp_domain'],
                'status'       => $match['validation_status'],
                'sub_status'   => $match['validation_response'],
                'catch_all'    => (bool)($match['catch_all'] ?? false),
            ] : ['status' => 'pending']; // genuinely not processed yet (or still in flight)
        }
    }
}

// Rebuild in the original submitted order (the hash/DB lookups above are unordered maps).
$ordered = [];
foreach ($pageEmails as $email) {
    $r = $rows[$email] ?? ['status' => 'pending'];
    $r['email'] = $email; // always the address actually submitted, regardless of source
    $ordered[] = $r;
}

echo json_encode([
    'batch_id'      => (int)$batchId,
    'total_emails'  => (int)$batchRow['total_emails'],
    'limit'         => $limit,
    'offset'        => $offset,
    'returned'      => count($ordered),
    'results'       => $ordered,
]);
