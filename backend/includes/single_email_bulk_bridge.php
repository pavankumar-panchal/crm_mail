<?php

// This machine has more than one `php` on PATH — the system one (found first when you
// just type `php ...`) doesn't have the pdo_pgsql extension, only XAMPP's own
// /opt/lampp/bin/php does. Instead of failing with a cryptic "could not find driver" the
// moment config/db.php tries to connect, re-invoke this same script under the right
// binary automatically — so plain `php single_email_bulk_bridge.php` just works no
// matter which `php` the caller's shell resolves to.
if (!extension_loaded('pdo_pgsql')) {
    $correctPhp = '/opt/lampp/bin/php';
    if (PHP_BINARY !== $correctPhp && is_executable($correctPhp)) {
        $args = array_map('escapeshellarg', array_slice($argv, 1));
        passthru(escapeshellarg($correctPhp) . ' ' . escapeshellarg(__FILE__) . ' ' . implode(' ', $args), $exitCode);
        exit($exitCode);
    }
    fwrite(STDERR, "ERROR: pdo_pgsql not available in " . PHP_BINARY . ", and $correctPhp not found/executable either.\n");
    fwrite(STDERR, "Run this with a PHP build that has pdo_pgsql (e.g. /opt/lampp/bin/php).\n");
    exit(1);
}

date_default_timezone_set('Asia/Kolkata');

if (php_sapi_name() !== 'cli') {
    die("CLI only\n");
}

set_time_limit(0);
ini_set('memory_limit', '256M');


$CONFIGURED_WORKER_ID = null; // shared/generic file — worker id comes from the CLI argument instead
// ============================================================

$workerId = $CONFIGURED_WORKER_ID;
if ($workerId === null && isset($argv[1]) && $argv[1] !== '') {
    $workerId = intval($argv[1]);
}
$batchSize = isset($argv[2]) ? max(1, intval($argv[2])) : 2000;


$lockFile = __DIR__ . '/../storage/single_email_bulk_bridge_' . ($workerId ?? 'any') . '.lock';
if (!is_dir(dirname($lockFile))) {
    mkdir(dirname($lockFile), 0755, true);
}
$lock = fopen($lockFile, 'c');
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . "] Already running (worker_id=" . ($workerId ?? 'any') . "). Exiting.\n");
    exit(0);
}
register_shutdown_function(function () use ($lock) {
    @flock($lock, LOCK_UN);
    @fclose($lock);
});

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/single_email_bulk_helpers.php';
$singleEmailConfig = require __DIR__ . '/../config/single_email_api.php';

function bridge_log($msg)
{
    fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . "] $msg\n");
}

// Keeps draining batch after batch — submit, poll to completion, write back, repeat —
// for as long as there's still unvalidated email left, instead of doing one batch and
// exiting to wait for the next cron tick. A cron tick landing while this is still
// draining just sees the lock held and skips (see the flock() above) — the drain
// continues regardless of the external schedule. Only two things stop it: running out
// of work (the normal, expected end) or the shared rate limit being hit (see below —
// stops cleanly rather than spinning uselessly against a 429, next cron tick resumes it).
$totalBatches = 0;
$totalValidated = 0;
$runStart = time();

while (true) {
    // ── pull a batch and submit ──────────────────────────────────────────────
    bridge_log("Looking for unvalidated emails" . ($workerId !== null ? " (worker_id=$workerId)" : '') . "...");
    $submit = single_email_submit_batch($conn, $singleEmailConfig, $workerId, $batchSize);
    if ($submit['error']) {
        // A rate-limit hit is an expected, graceful stopping point — not a failure to
        // alarm about — the next cron tick (or the shared quota window resetting) picks
        // this back up automatically. Anything else genuinely is an error.
        $isRateLimit = (stripos($submit['error'], '429') !== false || stripos($submit['error'], 'rate_limited') !== false || stripos($submit['error'], 'too many') !== false);
        if ($isRateLimit) {
            bridge_log("Rate limited — stopping this run cleanly. Next cron tick (or quota reset) will continue.");
            break;
        }
        bridge_log("ERROR submitting batch: {$submit['error']}");
        exit(1);
    }
    if ($submit['total_queued'] === 0) {
        bridge_log("No unvalidated emails left" . ($workerId !== null ? " for worker_id=$workerId" : '') . ". Done draining.");
        break;
    }
    $batchId = $submit['batch_id'];
    bridge_log("Submitted {$submit['total_queued']} email(s) as batch_id=$batchId ({$submit['workers_launched']} worker(s)).");

    // ── poll until done (or timeout) ─────────────────────────────────────────
    $maxWaitSeconds = max(120, $submit['total_queued'] * 2); // generous — real SMTP round trips take time
    $pollIntervalSeconds = 3;
    $waited = 0;
    $done = false;
    while ($waited < $maxWaitSeconds) {
        sleep($pollIntervalSeconds);
        $waited += $pollIntervalSeconds;
        [$statusResp, $statusErr] = single_email_batch_status($singleEmailConfig, $batchId);
        if ($statusErr) {
            bridge_log("WARNING polling status: $statusErr");
            continue;
        }
        $pct = $statusResp['percent_complete'] ?? 0;
        bridge_log("  batch $batchId: {$statusResp['completed']}/{$statusResp['total']} ($pct%)");
        if (($statusResp['remaining'] ?? 1) <= 0 && $pct >= 100) {
            $done = true;
            break;
        }
    }
    if (!$done) {
        bridge_log("WARNING: batch $batchId did not finish within {$maxWaitSeconds}s — writing back whatever results exist so far.");
    }

    // ── fetch results and write back into MailPilot's schema ────────────────
    $written = single_email_writeback_batch($conn, $singleEmailConfig, $batchId);
    bridge_log("Wrote back $written result(s) into MailPilot's emails table + email_validation_results.");

    $totalBatches++;
    $totalValidated += $submit['total_queued'];
}

$elapsed = time() - $runStart;
bridge_log("Run summary: $totalBatches batch(es), $totalValidated email(s) submitted, {$elapsed}s elapsed.");
