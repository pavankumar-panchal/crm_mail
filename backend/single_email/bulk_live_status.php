<?php
/**
 * Live JSON snapshot of the bulk-validation pipeline — which workers are active right now, what
 * each is doing, and how every non-finished batch is progressing. Powers live_dashboard.html's
 * polling loop. Same CLI-or-HTTP-with-secret pattern as view_logs.php/migrate_production_schema.php
 * (deliberately NOT routed through routes/api.php's bearer-token flow — this is an ops/monitoring
 * tool for whoever holds the secret, not a per-user API).
 */

// This file lives at the app root, not under public/ — Apache's SetEnv (public/.htaccess) never
// reaches it regardless of whether the request is HTTP or CLI, so DB_HOST/etc are simply unset
// here otherwise (confirmed live: "Database connection failed" the moment this was first
// deployed). Same fallback bulk/bootstrap.php uses for CLI scripts, applied here too since this
// file is reached both ways — fills in only whatever the process environment doesn't already have.
$cliEnvFile = __DIR__ . '/config/.env.cli';
if (is_readable($cliEnvFile)) {
    foreach (file($cliEnvFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        if ($k !== '' && getenv($k) === false) putenv($k . '=' . trim($v));
    }
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/modules/redis_cache.php';
require_once __DIR__ . '/bulk/queue_lib.php';

define('LOG_VIEWER_SECRET', 'a17f9c3e6d0b4285f931cc7028e6b4a1d9573fa26b8e0c4d'); // same key as view_logs.php

$isCli = (PHP_SAPI === 'cli');
if (!$isCli && !hash_equals(LOG_VIEWER_SECRET, (string)($_GET['key'] ?? ''))) {
    http_response_code(403);
    header('Content-Type: text/plain');
    exit("Forbidden. Pass ?key=<the secret>.\n");
}

header('Content-Type: application/json');
header('Cache-Control: no-store');

$redis = get_redis();
$nowTs = time();

// ---- Every batch that isn't finished yet, with live Redis-backed progress ---- (computed first —
// the worker list below is scoped to these batch IDs, so a batch that finished a while ago doesn't
// leave a wall of stale "finished, 0 domains" cards from small/test batches cluttering the view;
// see the worker-filtering step further down).
$batches = [];
$currentBatchIds = [];
$res = $conn->query("SELECT id, list_name, status FROM csv_list WHERE status IN ('pending','submitting','running') ORDER BY id ASC");
while ($row = $res->fetch_assoc()) {
    $batchId = (string) $row['id'];
    $keys = bulk_redis_keys($batchId);
    $total = (int) ($redis->get($keys['total']) ?? 0);
    if ($total === 0) continue; // not actually queued yet — nothing meaningful to show
    $currentBatchIds[$batchId] = true;
    $completed = (int) ($redis->get($keys['completed']) ?? 0);
    $startedAt = (int) ($redis->get($keys['started_at']) ?? 0);
    $elapsed = $startedAt > 0 ? max(1, $nowTs - $startedAt) : null;
    $rate = $elapsed ? round($completed / $elapsed, 2) : 0.0;
    $remaining = max(0, $total - $completed);
    $batches[] = [
        'batch_id'    => $batchId,
        'list_name'   => $row['list_name'],
        'status'      => $row['status'],
        'total'       => $total,
        'completed'   => $completed,
        'percent'     => round($completed / $total * 100, 1),
        'valid'       => (int) ($redis->get($keys['valid']) ?? 0),
        'invalid'     => (int) ($redis->get($keys['invalid']) ?? 0),
        'remaining'   => $remaining,
        'rate_per_sec'=> $rate,
        'eta_sec'     => $rate > 0 ? (int) round($remaining / $rate) : null,
        'elapsed_sec' => $elapsed,
    ];
}

// ---- Parse recent worker_activity.log entries into a per-worker live picture ----
$logPath = __DIR__ . '/storage/worker_activity.log';
$lookbackSec = 20 * 60; // ignore anything older — a 'started' this old with no 'finished' is a
                        // crashed/killed worker, not a genuinely long-running one
$workers = []; // name => running state, built up event-by-event in chronological log order

if (is_readable($logPath)) {
    // Tail the last few MB rather than reading a potentially huge file whole — plenty of history
    // for "what's active right now" without the read cost scaling with the log's full lifetime.
    $maxBytes = 2 * 1024 * 1024;
    $size = filesize($logPath);
    $fh = fopen($logPath, 'r');
    if ($fh && $size > $maxBytes) fseek($fh, $size - $maxBytes);
    $chunk = $fh ? stream_get_contents($fh) : '';
    if ($fh) fclose($fh);

    foreach (explode("\n", $chunk) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        // Strip the "[timestamp] " plain-text prefix (see logging.php's _log_write_entry) before
        // decoding the JSON that follows it.
        $bracketEnd = strpos($line, '] ');
        if ($bracketEnd === false) continue;
        $entry = json_decode(substr($line, $bracketEnd + 2), true);
        if (!is_array($entry) || !isset($entry['worker'], $entry['event'])) continue;

        $ts = strtotime($entry['timestamp'] ?? '');
        if ($ts === false || ($nowTs - $ts) > $lookbackSec) continue;

        $name = $entry['worker'];
        if (!isset($workers[$name])) {
            $workers[$name] = [
                'pid' => $entry['pid'] ?? null, 'batch_id' => $entry['batch_id'] ?? null,
                'status' => 'unknown', 'started_at' => null, 'last_event_at' => $ts,
                'domains' => 0, 'emails' => 0, 'current_domain' => null, 'claim_progress' => null,
            ];
        }
        $w = &$workers[$name];
        $w['last_event_at'] = max($w['last_event_at'], $ts);
        if (isset($entry['batch_id'])) $w['batch_id'] = $entry['batch_id'];

        if ($entry['event'] === 'started') {
            $w['started_at'] = $ts;
            $w['status'] = 'active';
        } elseif ($entry['event'] === 'claimed_domain') {
            $w['status'] = 'active';
            $w['current_domain'] = $entry['domain'] ?? null;
            $w['claim_progress'] = null; // fresh claim — any in-progress counter from the last one is stale
            $w['domains']++;
            $w['emails'] += (int) ($entry['accounts'] ?? 0);
        } elseif ($entry['event'] === 'progress') {
            // Mid-claim heartbeat (see bulk_process_one_domain_group()) — refreshes liveness without
            // double-counting domains/emails, which 'claimed_domain' above already accounted for at
            // the claim's full size upfront.
            $w['status'] = 'active';
            $w['current_domain'] = $entry['domain'] ?? $w['current_domain'];
            if (isset($entry['processed'], $entry['of'])) {
                $w['claim_progress'] = $entry['processed'] . '/' . $entry['of'];
            }
        } elseif ($entry['event'] === 'finished') {
            $w['status'] = 'finished';
            $w['current_domain'] = null;
            $w['claim_progress'] = null;
            if (isset($entry['domains'])) $w['domains'] = (int) $entry['domains'];
            if (isset($entry['emails'])) $w['emails'] = (int) $entry['emails'];
        } elseif ($entry['event'] === 'idle_exit') {
            $w['status'] = 'idle_exit';
            $w['current_domain'] = null;
            $w['claim_progress'] = null;
        }
        unset($w);
    }
}

// A worker whose last event is 'active' but hasn't logged anything in a while (no 'finished' line
// ever arrived) most likely crashed or was killed rather than being genuinely still busy — flag it
// as stale instead of showing it as active forever.
$staleAfterSec = 150;
foreach ($workers as &$w) {
    $w['elapsed_sec'] = $w['started_at'] !== null ? ($nowTs - $w['started_at']) : null;
    $secondsSinceEvent = $nowTs - $w['last_event_at'];
    if ($w['status'] === 'active' && $secondsSinceEvent > $staleAfterSec) $w['status'] = 'stale';
    // Distinct from a normal 'finished' — this worker never got any domain to claim at all (the
    // batch simply didn't have enough unique domains for every forked worker), not "idle" in the
    // sense of having work available and not doing it. Answers "did anyone sit there doing
    // nothing" precisely instead of lumping it in with workers that did real work and finished.
    if ($w['status'] === 'finished' && $w['domains'] === 0) $w['status'] = 'no_work';
}
unset($w);

$workersList = [];
foreach ($workers as $name => $w) $workersList[] = array_merge(['name' => $name], $w);

// Scoped to what's actually relevant right now: any worker still genuinely active/stale (so a
// worker never just vanishes mid-work), plus finished/idle-exited workers ONLY if they belong to a
// batch that's still in progress AND finished recently — otherwise a small/test batch that
// completed a while ago leaves a wall of "finished, 0 domains" cards with nothing to do with what's
// running now (confirmed confusing live: 22 of 30 workers from an unrelated 24-email test batch
// showing 0 domains, because a batch that size genuinely can't give 30 workers anything each —
// correct, efficient behavior, but cluttered the view badly next to the real batch's workers).
$recentFinishedWindowSec = 180;
$workersList = array_values(array_filter($workersList, function ($w) use ($currentBatchIds, $nowTs, $recentFinishedWindowSec) {
    if (in_array($w['status'], ['active', 'stale'], true)) return true;
    $belongsToCurrentBatch = $w['batch_id'] !== null && isset($currentBatchIds[(string) $w['batch_id']]);
    $recentlyFinished = ($nowTs - $w['last_event_at']) <= $recentFinishedWindowSec;
    return $belongsToCurrentBatch && $recentlyFinished;
}));

usort($workersList, fn($a, $b) => strcmp($a['name'], $b['name']));
$activeCount = count(array_filter($workersList, fn($w) => $w['status'] === 'active'));

// ---- Ground-truth live process count (independent of the log — catches anything the log parsing
// above might miss or misclassify) ----
$liveProcessCount = null;
if (function_exists('shell_exec')) {
    $cronCount = (int) trim((string) shell_exec('pgrep -f cron_process_pending.php | wc -l'));
    $batchCount = (int) trim((string) shell_exec('pgrep -f worker_batch.php | wc -l'));
    $liveProcessCount = $cronCount + $batchCount;
}

echo json_encode([
    'timestamp'          => date('c'),
    'active_workers'     => $activeCount,
    'live_process_count' => $liveProcessCount,
    'workers'            => $workersList,
    'batches'            => $batches,
], JSON_UNESCAPED_SLASHES);
