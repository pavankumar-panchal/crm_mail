<?php
/**
 * Bulk validation worker. Run several of these in parallel (see launch_workers.sh) — each one
 * independently claims emails from the shared Redis queue and validates them via
 * validate_email_core(), the exact same function the single-email HTTP endpoint uses. No logic
 * is duplicated between single and bulk validation; this is a thin loop around the same engine.
 *
 * Claiming is atomic by construction: Redis's LPOP is a single-threaded, atomic operation, so two
 * workers can never pop the same email — no locking, no race condition, no "SKIP LOCKED" needed
 * (which the MySQL server here doesn't support anyway — MariaDB 10.4).
 *
 * Domain-level protections (rate limiting to avoid triggering provider blocks, the 3-month
 * MX/DNS cache, the 24h per-email result cache) are already built into validate_email_core() and
 * are backed by shared MySQL tables — every worker benefits from what every OTHER worker already
 * resolved/cached, and all workers collectively respect the same per-domain throttle. Running 50
 * workers does not mean 50x the risk of hammering one mail server; it means 50x the parallelism
 * across DIFFERENT domains, which is exactly what you want at bulk scale.
 *
 * Usage:
 *   php worker.php --batch-id=123 [--worker-name=worker-1] [--idle-exit-after=10]
 */
require_once __DIR__ . '/bootstrap.php';

$opts = getopt('', ['batch-id:', 'worker-name::', 'idle-exit-after::']);
if (empty($opts['batch-id'])) {
    fwrite(STDERR, "Usage: php worker.php --batch-id=<id> [--worker-name=worker-1] [--idle-exit-after=10]\n");
    exit(1);
}
$batchId = $opts['batch-id'];
$workerName = $opts['worker-name'] ?? ('worker-' . getmypid());
// Exit after N consecutive empty pops (queue drained) rather than polling forever — a worker
// that outlives its queue is wasted process overhead, not a crash.
$idleExitAfter = isset($opts['idle-exit-after']) ? (int)$opts['idle-exit-after'] : 10;

$redis = get_redis();
$keys = bulk_redis_keys($batchId);

$batchRow = null;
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

echo "[$workerName] starting on batch $batchId\n";
$processed = 0;
$idleRounds = 0;

while (true) {
    // BLPOP blocks server-side for up to 5s waiting for an item instead of a tight poll loop —
    // near-zero CPU/network waste while waiting, near-zero latency once something's queued.
    $popped = $redis->blpop([$keys['pending']], 5);
    if ($popped === null || !isset($popped[1])) {
        $idleRounds++;
        if ($idleRounds >= $idleExitAfter) {
            echo "[$workerName] queue empty for " . ($idleExitAfter * 5) . "s, exiting.\n";
            break;
        }
        continue;
    }
    $idleRounds = 0;
    $email = $popped[1];

    try {
        $result = validate_email_core($conn, $email, $batchUserId, null, 'bulk-worker', $workerName, $batchId);
        $status = $result['compact']['status'] ?? 'unknown';
        // Captured regardless of whether validate_email_core() actually wrote/touched a DB row —
        // a 24h validation_cache hit returns a real compact result without ever reaching the
        // emails-table INSERT/UPDATE. See queue_lib.php's 'results_hash' key comment.
        $redis->hset($keys['results_hash'], strtolower($email), json_encode($result['compact'] ?? []));
        $redis->incr($keys['completed']);
        if (in_array($status, ['valid', 'catch_all'], true)) {
            $redis->incr($keys['valid']);
        } elseif (in_array($status, ['invalid', 'do_not_mail'], true)) {
            $redis->incr($keys['invalid']);
        }
    } catch (Throwable $e) {
        $redis->incr($keys['completed']);
        $redis->incr($keys['errors']);
        sip_log("[bulk worker $workerName] exception validating $email: " . $e->getMessage());
    }

    $processed++;
    if ($processed % 100 === 0) {
        $completed = $redis->get($keys['completed']);
        $total = $redis->get($keys['total']);
        echo "[$workerName] processed $processed (batch total: $completed/$total)\n";
    }
}

// Reconcile MySQL's queryable batch record with Redis's live counters, and mark done only when
// nothing is left in the queue AND every worker has actually finished, not just this one.
$remaining = $redis->llen($keys['pending']);
$completed = (int)($redis->get($keys['completed']) ?? 0);
$total = (int)($redis->get($keys['total']) ?? 0);
$validCount = (int)($redis->get($keys['valid']) ?? 0);
$invalidCount = (int)($redis->get($keys['invalid']) ?? 0);

// total_emails is deliberately re-asserted here, not just left alone: validate_email_core() still
// runs the original single-email flow's csv_list stats-refresh query on every call (unchanged,
// since bulk reuses that exact code path), which recomputes total_emails from COUNT(*) of emails
// actually LINKED via csv_list_id — undercounting whenever an email was a duplicate of a
// pre-existing row from outside this batch and so reused that row instead of getting a fresh one
// tagged with this batch's ID. Redis's counter is the one that saw every submitted email
// regardless of DB-row deduplication, so it's the authoritative source for this specific field.
$updStmt = $conn->prepare("UPDATE csv_list SET total_emails = ?, processed_count = ?, valid_count = ?, invalid_count = ? WHERE id = ?");
$updStmt->bind_param('iiiii', $total, $completed, $validCount, $invalidCount, $batchId);
$updStmt->execute();
$updStmt->close();

if ($remaining === 0 && $completed >= $total) {
    $redis->set($keys['status'], 'done');
    $doneStmt = $conn->prepare("UPDATE csv_list SET status = 'completed' WHERE id = ?");
    $doneStmt->bind_param('i', $batchId);
    $doneStmt->execute();
    $doneStmt->close();
    echo "[$workerName] batch $batchId complete: $completed/$total processed.\n";
} else {
    echo "[$workerName] done, this worker processed $processed emails. Batch still has $remaining pending.\n";
}
