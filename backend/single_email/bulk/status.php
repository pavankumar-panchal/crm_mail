<?php
/**
 * Check progress of a bulk validation batch.
 * Usage: php status.php --batch-id=123
 */
require_once __DIR__ . '/bootstrap.php';

$opts = getopt('', ['batch-id:']);
if (empty($opts['batch-id'])) {
    fwrite(STDERR, "Usage: php status.php --batch-id=<id>\n");
    exit(1);
}
$batchId = $opts['batch-id'];

$redis = get_redis();
$keys = bulk_redis_keys($batchId);

$total = (int)($redis->get($keys['total']) ?? 0);
$completed = (int)($redis->get($keys['completed']) ?? 0);
$valid = (int)($redis->get($keys['valid']) ?? 0);
$invalid = (int)($redis->get($keys['invalid']) ?? 0);
$errors = (int)($redis->get($keys['errors']) ?? 0);
// NOT $redis->llen($keys['pending']) — a batch is queued to BOTH the flat queue AND the
// domain-grouped queue (see queue_lib.php) so either worker type can run, but only ONE actually
// gets drained; the other sits at its original length forever, which would make a batch
// finished via worker_batch.php permanently report the untouched flat queue's length here.
$remaining = max(0, $total - $completed);
$status = $redis->get($keys['status']) ?? 'unknown';
$startedAt = (int)($redis->get($keys['started_at']) ?? 0);

$elapsed = $startedAt > 0 ? (time() - $startedAt) : 0;
$rate = $elapsed > 0 ? round($completed / $elapsed, 2) : 0;
$eta = ($rate > 0 && $remaining > 0) ? round($remaining / $rate) : null;

echo "Batch $batchId — status: $status\n";
echo "Total:      $total\n";
echo "Completed:  $completed" . ($total > 0 ? " (" . round(100 * $completed / $total, 1) . "%)" : "") . "\n";
echo "Remaining:  $remaining\n";
echo "  valid/catch_all:   $valid\n";
echo "  invalid/do_not_mail: $invalid\n";
echo "  other (risky/etc): " . max(0, $completed - $valid - $invalid) . "\n";
echo "  errors:            $errors\n";
echo "Elapsed:    {$elapsed}s\n";
echo "Rate:       {$rate}/s\n";
if ($eta !== null) echo "ETA:        ~{$eta}s remaining\n";
