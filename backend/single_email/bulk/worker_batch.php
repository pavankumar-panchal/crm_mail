<?php
/**
 * Domain-grouped bulk validation worker — email_verification_idea.pdf's "Reuse Connections" +
 * "Domain Deduplication" recommendations: one worker claims a whole DOMAIN at a time (not one
 * email), verifies every account at that domain over ONE shared SMTP connection (one EHLO, one
 * MAIL FROM, many RCPT TOs), and detects catch-all once per domain instead of once per email.
 *
 * The actual per-domain work (bulk_process_one_domain_group()) and final reconciliation
 * (bulk_reconcile_batch()) live in bootstrap.php — shared with cron_process_pending.php, which
 * does the same job on a schedule for servers where this script can't be auto-launched via
 * shell_exec (see bulk/api_submit.php). This file is just the long-running loop around that unit.
 *
 * Claiming a domain is atomic the same way claiming an email is in worker.php: Redis's BLPOP on
 * the domain queue is single-threaded/atomic, so two workers can never claim the same domain.
 *
 * Usage:
 *   php worker_batch.php --batch-id=123 [--worker-name=worker-1] [--idle-exit-after=10]
 */
require_once __DIR__ . '/bootstrap.php';

$opts = getopt('', ['batch-id:', 'worker-name::', 'idle-exit-after::']);
if (empty($opts['batch-id'])) {
    fwrite(STDERR, "Usage: php worker_batch.php --batch-id=<id> [--worker-name=worker-1] [--idle-exit-after=10]\n");
    exit(1);
}
$batchId = $opts['batch-id'];
$workerName = $opts['worker-name'] ?? ('batch-worker-' . getmypid());
$idleExitAfter = isset($opts['idle-exit-after']) ? (int)$opts['idle-exit-after'] : 10;

$redis = get_redis();
$keys = bulk_redis_keys($batchId);

$stmt = $conn->prepare("SELECT user_id FROM csv_list WHERE id = ? LIMIT 1");
$stmt->bind_param('i', $batchId);
$stmt->execute();
$batchRow = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$batchRow) {
    fwrite(STDERR, "Batch $batchId not found.\n");
    exit(1);
}
$batchUserId = (int)$batchRow['user_id'];

echo "[$workerName] starting on batch $batchId (domain-grouped)\n";
worker_activity_log($workerName, 'started', ['batch_id' => $batchId]);
$processedEmails = 0;
$processedDomains = 0;
$idleRounds = 0;

while (true) {
    // Blocks server-side for up to 5s waiting for a domain instead of a tight poll loop.
    $stats = bulk_process_one_domain_group($conn, $redis, $keys, $batchId, $batchUserId, $workerName, 5);
    if ($stats === null) {
        $idleRounds++;
        if ($idleRounds >= $idleExitAfter) {
            echo "[$workerName] domain queue empty for " . ($idleExitAfter * 5) . "s, exiting.\n";
            worker_activity_log($workerName, 'idle_exit', ['batch_id' => $batchId, 'idle_seconds' => $idleExitAfter * 5]);
            break;
        }
        continue;
    }
    $idleRounds = 0;
    $processedEmails += $stats['emails'];
    $processedDomains++;

    if ($processedDomains % 20 === 0) {
        $completed = $redis->get($keys['completed']);
        $total = $redis->get($keys['total']);
        echo "[$workerName] $processedDomains domains / $processedEmails emails processed (batch total: $completed/$total)\n";
    }
}

$isDone = bulk_reconcile_batch($conn, $redis, $keys, $batchId);
worker_activity_log($workerName, 'finished', [
    'batch_id' => $batchId, 'domains' => $processedDomains, 'emails' => $processedEmails, 'batch_done' => $isDone,
]);
if ($isDone) {
    echo "[$workerName] batch $batchId complete.\n";
} else {
    $remainingDomains = (int) $redis->llen($keys['domains']);
    $remainingFlat = (int) $redis->llen($keys['pending']);
    echo "[$workerName] done, this worker processed $processedDomains domains / $processedEmails emails. Batch still has $remainingDomains domain(s) / $remainingFlat flat item(s) pending.\n";
}
