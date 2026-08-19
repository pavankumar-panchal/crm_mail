<?php
/**
 * Submit a batch of emails (millions, if needed) for bulk validation.
 *
 * Usage:
 *   php submit_batch.php --file=/path/to/emails.txt --name="My list" [--user-id=0]
 *
 * Input file: one email per line, OR a real CSV with an "email" column (header auto-detected —
 * see bulk_detect_email_header_column() in queue_lib.php). Blank lines and lines starting with #
 * are skipped. Reads and pushes to Redis in chunks — never loads the whole file into memory, so a
 * multi-million-line file is fine on modest RAM.
 *
 * Creates one csv_list row (the batch record — already existed in the schema, previously unused)
 * and pushes every email into Redis, both as a flat queue (worker.php) and grouped by domain
 * (worker_batch.php) — see bulk_queue_lines() in queue_lib.php, shared with the HTTP bulk-submit
 * API (bulk/api_submit.php) so both entry points queue identically. Prints the batch ID — you
 * need it for worker.php/worker_batch.php and status.php.
 */
require_once __DIR__ . '/bootstrap.php';

$opts = getopt('', ['file:', 'name:', 'user-id::']);
if (empty($opts['file']) || !is_readable($opts['file'])) {
    fwrite(STDERR, "Usage: php submit_batch.php --file=/path/to/emails.txt --name=\"My list\" [--user-id=0]\n");
    exit(1);
}
$filePath = $opts['file'];
$listName = $opts['name'] ?? basename($filePath);
$userId = isset($opts['user-id']) ? (int)$opts['user-id'] : 0;

// file_name is just the basename, not the full (potentially much longer) path.
$batchId = (string) bulk_create_batch_row($conn, $userId, $listName, basename($filePath));
echo "Batch ID: $batchId\n";

$redis = get_redis();
$keys = bulk_redis_keys($batchId);
$redis->set($keys['status'], 'submitting');
$redis->set($keys['started_at'], (string)time());

$total = bulk_queue_lines($redis, $keys, $batchId, bulk_lines_from_file($filePath));

$redis->set($keys['total'], (string)$total);
$redis->set($keys['status'], 'running');

$updStmt = $conn->prepare("UPDATE csv_list SET total_emails = ?, status = 'running' WHERE id = ?");
$updStmt->bind_param('ii', $total, $batchId);
$updStmt->execute();
$updStmt->close();

echo "Queued $total emails into batch $batchId.\n";
echo "This batch is queued BOTH ways — pick ONE worker type, don't run both against the same\n";
echo "batch (each processes every email independently, so running both double-validates):\n";
echo "\n";
echo "  Flat (one connection per email):\n";
echo "    php worker.php --batch-id=$batchId\n";
echo "    bash launch_workers.sh $batchId <worker_count>\n";
echo "\n";
echo "  Domain-grouped (one connection per DOMAIN, many RCPTs — faster at scale, see\n";
echo "  email_verification_idea.pdf's 'Reuse Connections' section):\n";
echo "    php worker_batch.php --batch-id=$batchId\n";
echo "    bash launch_workers_batch.sh $batchId <worker_count>\n";
