<?php
/**
 * GET /api/bulk/status?batch_id=123 — progress for a batch submitted via /api/bulk/submit or the
 * CLI submit_batch.php. Same fields bulk/status.php prints, as JSON, scoped to the authenticated
 * user's own batches only.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../oauth/validate_token.php';
require_bearer();
$userId = require_verified_user($conn);

header('Content-Type: application/json');

$batchId = trim((string)($_GET['batch_id'] ?? ''));
if ($batchId === '' || !ctype_digit($batchId)) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_request', 'message' => 'batch_id (integer) is required']);
    exit;
}

$stmt = $conn->prepare('SELECT user_id, list_name, status, total_emails, valid_count, invalid_count, processed_count, created_at FROM csv_list WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $batchId);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$row) {
    http_response_code(404);
    echo json_encode(['error' => 'not_found', 'message' => "Batch $batchId not found"]);
    exit;
}
// Same ownership scoping as the duplicate-email lookup in validate_email_core() — a user can
// only see their own batches. user_id=0 batches (anonymous/CLI-submitted with no --user-id) are
// intentionally not visible here; only a batch submitted by (or attributed to) this same account.
if ((int)$row['user_id'] !== $userId) {
    http_response_code(404); // 404, not 403 — don't reveal that a batch ID belonging to someone else exists
    echo json_encode(['error' => 'not_found', 'message' => "Batch $batchId not found"]);
    exit;
}

require_once __DIR__ . '/queue_lib.php';
$redis = get_redis();
$keys = bulk_redis_keys($batchId);

$total = (int)($redis->get($keys['total']) ?? $row['total_emails'] ?? 0);
$completed = (int)($redis->get($keys['completed']) ?? $row['processed_count'] ?? 0);
$valid = (int)($redis->get($keys['valid']) ?? $row['valid_count'] ?? 0);
$invalid = (int)($redis->get($keys['invalid']) ?? $row['invalid_count'] ?? 0);
$errors = (int)($redis->get($keys['errors']) ?? 0);
$redisStatus = $redis->get($keys['status']);
$startedAt = (int)($redis->get($keys['started_at']) ?? 0);

// NOT derived from the raw queue lengths (bulk:pending/bulk:domains) — a batch is queued to BOTH
// simultaneously (see queue_lib.php) so either worker type can run, but only ONE of them actually
// gets drained; the other sits at its original length forever, which would make a fully-finished
// batch (worker_batch.php ran, worker.php never did) permanently report the untouched flat queue's
// length as "remaining". completed/total is authoritative regardless of which worker type ran.
$elapsed = $startedAt > 0 ? (time() - $startedAt) : 0;
$rate = $elapsed > 0 ? round($completed / $elapsed, 2) : 0;
$remaining = max(0, $total - $completed);
$eta = ($rate > 0 && $remaining > 0) ? (int) round($remaining / $rate) : null;

echo json_encode([
    'batch_id'          => (int)$batchId,
    'list_name'         => $row['list_name'],
    'status'            => $redisStatus ?: $row['status'],
    'created_at'        => $row['created_at'],
    'total'             => $total,
    'completed'         => $completed,
    'percent_complete'  => $total > 0 ? round(100 * $completed / $total, 1) : 0,
    'valid'             => $valid,
    'invalid'           => $invalid,
    'other'             => max(0, $completed - $valid - $invalid),
    'errors'            => $errors,
    'remaining'         => $remaining,
    'elapsed_seconds'   => $elapsed,
    'rate_per_second'   => $rate,
    'eta_seconds'       => $eta,
]);
