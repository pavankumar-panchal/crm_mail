<?php
/**
 * Cron-driven bulk batch processor — for servers where /api/bulk/submit's auto-launch can't spawn
 * worker_batch.php (shell_exec/escapeshellarg disabled — confirmed on relyonmails2.com's hardened
 * Plesk PHP config). disable_functions blocks a PHP SCRIPT from calling shell_exec() on ITSELF;
 * it does NOT stop cron (a separate system process) from directly launching a PHP script — so
 * scheduling THIS file as a cron job sidesteps the restriction entirely, no shell_exec involved.
 *
 * Scans every non-completed batch and processes whatever's queued for it — same
 * bulk_process_one_domain_group()/bulk_reconcile_batch() logic worker_batch.php uses (see
 * bootstrap.php), just driven by "everything pending" instead of one named --batch-id.
 *
 * Long-running by design, NOT a fixed-window dispatch: one invocation keeps working for as long as
 * there is genuinely pending work anywhere — including batches submitted after it started (each
 * worker re-polls every CRON_BATCH_REFRESH_SEC) — only winding down once a full round finds nothing
 * to do for CRON_IDLE_EXIT_SEC straight. A single invocation may legitimately run for hours against
 * a large/slow batch; CRON_MAX_RUNTIME_SEC is a safety ceiling for a genuinely wedged run, not a
 * normal cutoff. The 5-minute schedule below is a supervisor, not a work-dispatch interval: the
 * NX lock means a tick that finds a still-alive run just skips (cheap no-op); a tick that finds the
 * previous run has idle-exited (or crashed) starts fresh and picks up wherever things stand.
 *
 * Plesk setup (Websites & Domains -> relyonmails2.com -> Scheduled Tasks -> Add Task):
 *   Command:  /opt/plesk/php/8.2/bin/php
 *   Arguments: -d max_execution_time=0 /var/www/vhosts/relyonmails2.com/httpdocs/email_validation/bulk/cron_process_pending.php
 *   Schedule: every 5 minutes (keeps a worker pool alive quickly after any idle-exit or crash —
 *   does NOT mean batches only advance every 5 minutes; a live run keeps processing continuously)
 *
 * Or as a raw crontab line (same effect, if you're setting it up directly instead of through the
 * Plesk UI):
 *   *\/5 * * * * /opt/plesk/php/8.2/bin/php /var/www/vhosts/relyonmails2.com/httpdocs/email_validation/bulk/cron_process_pending.php >> /var/www/vhosts/relyonmails2.com/httpdocs/email_validation/storage/bulk_logs/cron.log 2>&1
 */
require_once __DIR__ . '/bootstrap.php';

// This run keeps going as long as there is genuinely pending work ANYWHERE — not just the batches
// that existed when it started (see CRON_BATCH_REFRESH_SEC below) — instead of stopping after a
// fixed window and leaving real work idle until the next scheduled tick. CRON_MAX_RUNTIME_SEC is a
// safety ceiling for the pathological case (something genuinely wedged), not a normal-operation
// cutoff; a multi-hour batch is expected to run for a multi-hour single invocation now.
const CRON_MAX_RUNTIME_SEC = 6 * 3600;
// How long a full round finding NO work in ANY known batch has to persist before a worker gives up
// and exits — the actual "done, nothing left" signal. Long enough that a normal lull between one
// domain claim finishing and the next becoming claimable never trips it; short enough that once
// every batch is genuinely finished, this run winds down and releases the lock within a couple of
// minutes instead of holding 30 idle processes until CRON_MAX_RUNTIME_SEC.
const CRON_IDLE_EXIT_SEC = 90;
// How often each worker re-polls csv_list for newly submitted (or newly re-queued) batches — a
// batch submitted mid-run is picked up by an already-running worker within this window instead of
// waiting for a fresh cron tick that, under the old fixed-budget design, might not even fire for a
// while if this run were still (correctly) holding the lock.
const CRON_BATCH_REFRESH_SEC = 20;
const CRON_LOCK_KEY = 'bulk:cron_lock';
// Only needs margin over the 0.5s heartbeat interval below, NOT over CRON_MAX_RUNTIME_SEC — the
// heartbeat keeps re-extending this for as long as the run is genuinely alive, so its absolute
// value only matters for how fast a truly-dead run's lock clears on its own.
const CRON_LOCK_TTL = 280;

// Shared by the parent (initial load) and every child (periodic refresh, see CRON_BATCH_REFRESH_SEC)
// — batchId => ['userId'=>int, 'keys'=>array]. Reconciles (and thus drops from the returned list)
// any batch whose domain queue is already empty AND genuinely done; self-heals (bulk_heal_orphaned_batch())
// one whose queue is empty but 'completed' hasn't caught up — see that function's comment for why
// this happens with long-running workers. Debounced: a batch is only healed once the empty-queue-
// but-incomplete state has persisted across two checks ~25s+ apart, so a worker that's still
// synchronously mid-claim (already popped its emails, not yet finished validating them) has time to
// finish and land its results before anything requeues the same emails out from under it.
function bulk_fetch_pending_batch_infos($conn, $redis): array
{
    $res = $conn->query("SELECT id, user_id FROM csv_list WHERE status IN ('pending','submitting','running') ORDER BY id ASC");
    $infos = [];
    while ($row = $res->fetch_assoc()) {
        $batchId = (string) $row['id'];
        $keys = bulk_redis_keys($batchId);
        $suspectKey = "bulk:heal_suspect:$batchId";
        if ((int) $redis->llen($keys['domains']) === 0) {
            $completed = (int) ($redis->get($keys['completed']) ?? 0);
            $total = (int) ($redis->get($keys['total']) ?? 0);
            if ($total > 0 && $completed < $total) {
                $firstSeenAt = $redis->get($suspectKey);
                if ($firstSeenAt === null) {
                    $redis->set($suspectKey, (string) time(), 'EX', 300);
                } elseif ((time() - (int) $firstSeenAt) >= 25) {
                    // NX lock — several workers can reach this same conclusion within the same
                    // refresh window; only one of them actually performs the (re-)queue.
                    if ($redis->set("bulk:heal_lock:$batchId", '1', 'EX', 60, 'NX') !== null) {
                        bulk_heal_orphaned_batch($conn, $redis, $keys, $batchId);
                    }
                    $redis->del([$suspectKey]);
                    $infos[$batchId] = ['userId' => (int) $row['user_id'], 'keys' => $keys];
                }
                continue;
            }
            bulk_reconcile_batch($conn, $redis, $keys, $batchId);
            continue;
        }
        // Not empty right now — clear any suspect flag from a prior (now stale) empty reading, so a
        // batch that's genuinely progressing normally never accidentally accumulates toward a heal.
        $redis->del([$suspectKey]);
        $infos[$batchId] = ['userId' => (int) $row['user_id'], 'keys' => $keys];
    }
    return $infos;
}

// Real parallelism from a SINGLE cron-invoked process, without shell_exec/proc_open (both disabled
// on this host — see bootstrap.php's comment). pcntl_fork() IS available here even though those are
// not: disable_functions blocks a script from spawning a NEW php-cli process, but forking duplicates
// the CURRENT one, which is a different syscall (fork(2), not exec) and isn't in that blocklist.
// Confirmed empirically on relyonmails2.com: pcntl_fork/pcntl_waitpid both callable.
//
// Originally set to 10 specifically to stay under Yahoo/Zoho's connection cap
// (SMTP_PROVIDER_CONCURRENCY_LIMITS in redis_cache.php) — redundant caution: smtp_provider_lock_acquire()
// already enforces that cap directly as a Redis semaphore regardless of how many workers are forked
// here, so a worker whose domain happens to be Yahoo/Zoho just waits for a slot instead of actually
// exceeding 10 live connections to it. Raised to 30 to match MAX_WORKERS_PER_REQUEST in
// api_submit.php (the shell_exec-launched path's own worker cap) now that both paths are available
// on this host — verified headroom first: Postgres max_connections=100, ~13 in use at the time,
// comfortably covers 30 concurrent non-persistent connections (one per forked child — see
// db_connect() calls below) with room to spare for normal web/API traffic.
const CRON_PARALLEL_WORKERS = 30;

$redis = get_redis();

// A random token per run (not just getmypid()) — needed for the compare-and-delete release below,
// which a bare PID couldn't safely do (PIDs get reused by the OS across unrelated processes).
$lockToken = getmypid() . ':' . bin2hex(random_bytes(6));

// Prevents two cron ticks from overlapping if one run takes longer than the schedule interval
// (a genuinely huge batch, a slow mail server, etc.) — NX+EX is atomic, so only one process ever
// holds this at a time regardless of how many cron ticks fire concurrently.
//
// CRON_LOCK_TTL is a CEILING, not a guarantee this run only takes that long — a single domain claim
// (up to 50 accounts for a non-strict provider, smtp_race_ports()'s 8s connect timeout x 3 ports x 3
// mxTiers x smtp_verify_batch()'s own retry rounds) can legitimately take several minutes against a
// slow/unresponsive real mail server. Confirmed live: two ticks against a 13,711-email batch ran 6
// and 11 minutes, well past this 280s TTL, while genuinely still alive and working — the TTL expired
// out from under them and let a THIRD tick start on top, piling 24-30 more forked workers onto the
// 48-54 already running. 81 processes, 88/100 Postgres connections, heading straight for connection
// exhaustion before this was caught. The wait loop below refreshes (EXPIRE) this lock periodically
// for as long as this run is genuinely still alive, so the TTL only ever expires a run that's
// actually dead (crashed, SIGKILLed) — never one still working a slow domain.
$lockAcquired = $redis->set(CRON_LOCK_KEY, $lockToken, 'EX', CRON_LOCK_TTL, 'NX');
if ($lockAcquired === null) {
    echo "[cron] another run is already in progress, skipping this tick.\n";
    exit(0);
}

try {
    $runStart = microtime(true);
    $workerName = 'cron-' . getmypid();

    // batchId => ['userId'=>int, 'keys'=>array] — one shared list every forked worker cycles
    // through, instead of the previous one-batch-at-a-time design (fork up to 30 workers for batch
    // A, block until literally ALL of them finish or time out, THEN move to batch B). That meant a
    // single slow domain claim in batch A — one worker still grinding — blocked the other 29,
    // already-idle workers from ever touching batch B until the whole batch-A wave finished.
    // Confirmed live: 29 workers sitting "FINISHED" while batch B (13,711 emails, actively pending)
    // waited untouched for an entire tick because one straggler on batch A hadn't returned yet.
    $batchInfos = bulk_fetch_pending_batch_infos($conn, $redis);
    $completedBefore = [];
    foreach ($batchInfos as $batchId => $info) {
        $completedBefore[$batchId] = (int) ($redis->get($info['keys']['completed']) ?? 0);
    }
    if (empty($batchInfos)) {
        echo "[cron] no pending batches.\n";
    }

    $safetyDeadline = $runStart + CRON_MAX_RUNTIME_SEC;
    $pids = [];
    if (!empty($batchInfos)) {
        echo "[cron] processing " . count($batchInfos) . " batch(es) with up to " . CRON_PARALLEL_WORKERS
            . " shared parallel workers — running until genuinely idle for " . CRON_IDLE_EXIT_SEC . "s, not a fixed window...\n";
        for ($w = 0; $w < CRON_PARALLEL_WORKERS; $w++) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                echo "[cron] fork failed (worker $w) — continuing with " . count($pids) . " worker(s).\n";
                break;
            }
            if ($pid === 0) {
                // CHILD: never share the parent's live DB/Redis sockets across processes — open
                // fresh ones before doing any work. persistent=false is required, not optional —
                // see PgCompatConnection's constructor: a persistent PDO connection resolves
                // through a process-global registry that fork() duplicates, so "true" here would
                // silently hand every child the SAME already-open (now shared, unsafe) connection
                // instead of a real new one.
                $conn = db_connect($dbDriver, $dbConfig, false);
                $redis = get_redis(true);
                $childWorkerName = $workerName . '-w' . $w;
                worker_activity_log($childWorkerName, 'started', []);
                $domainsHandled = 0;
                $emailsHandled = 0;
                $childBatchInfos = $batchInfos; // own copy — refreshed independently below
                $lastRefresh = microtime(true);
                $lastProgressAt = microtime(true);
                while (microtime(true) < $safetyDeadline) {
                    $now = microtime(true);
                    if ($now - $lastRefresh > CRON_BATCH_REFRESH_SEC) {
                        // Picks up batches submitted (or re-queued) after this run started, and drops
                        // ones that finished — without waiting for a fresh cron tick, which might not
                        // fire for a long time if this run is (correctly) still holding the lock.
                        $childBatchInfos = bulk_fetch_pending_batch_infos($conn, $redis);
                        $lastRefresh = $now;
                    }
                    $madeProgress = false;
                    foreach ($childBatchInfos as $batchId => $info) {
                        if ((int) $redis->llen($info['keys']['domains']) === 0) continue; // cheap skip — no blocking BLPOP wasted on an empty batch
                        $stats = bulk_process_one_domain_group($conn, $redis, $info['keys'], $batchId, $info['userId'], $childWorkerName, 1);
                        if ($stats === null) continue; // lost the race for this batch's last domain to another worker — try the next batch
                        $madeProgress = true;
                        $domainsHandled++;
                        $emailsHandled += $stats['emails'];
                    }
                    if ($madeProgress) {
                        $lastProgressAt = $now;
                    } else {
                        // A full round through every known batch found nothing anywhere. Genuinely
                        // idle for CRON_IDLE_EXIT_SEC (not just "this one round was empty," which can
                        // happen normally between one claim finishing and the next becoming
                        // claimable) means there's nothing left for this run to do — exit rather than
                        // hold the lock and 30 processes alive indefinitely waiting for work that
                        // isn't coming until a genuinely new submission arrives (the next scheduled
                        // cron tick will pick that up fine once this run has released the lock).
                        if ($now - $lastProgressAt > CRON_IDLE_EXIT_SEC) break;
                        usleep(500000);
                    }
                }
                worker_activity_log($childWorkerName, 'finished', ['domains' => $domainsHandled, 'emails' => $emailsHandled]);
                // exit(), not return — deliberately skips the parent's try/finally below (verified
                // empirically) so only the PARENT, after every child has actually finished, ever
                // releases CRON_LOCK_KEY. A child running that finally too would free the lock while
                // siblings are still working, letting the next cron tick start concurrently.
                exit(0);
            }
            $pids[] = $pid;
        }
    }

    // WNOHANG polling instead of a blocking wait per child — lets this loop refresh the lock's TTL
    // every 0.5s for as long as ANY child is still genuinely alive, however long that takes (see the
    // lock-acquisition comment above for why a static TTL alone isn't safe here).
    $remainingPids = $pids;
    while (!empty($remainingPids)) {
        foreach ($remainingPids as $i => $pid) {
            $res = pcntl_waitpid($pid, $status, WNOHANG);
            if ($res !== 0) unset($remainingPids[$i]); // exited (== $pid) or no such child (-1)
        }
        if (empty($remainingPids)) break;
        $redis->expire(CRON_LOCK_KEY, CRON_LOCK_TTL);
        usleep(500000);
    }

    // The parent's own $conn was opened persistent — once any child in this process's lifetime
    // touched that shared persistent-registry entry, the parent's reference to it is no longer
    // trustworthy either (confirmed live: "server closed the connection unexpectedly" / "no
    // connection to the server" on the PARENT's connection too, immediately after concurrent
    // children hit it). Reconnect non-persistent, same reasoning as the child side.
    if (!empty($pids)) {
        $conn = db_connect($dbDriver, $dbConfig, false);
    }

    // Re-fetch rather than trust the initial $batchInfos snapshot — children each independently
    // refreshed their own copy every CRON_BATCH_REFRESH_SEC and may have picked up (and fully
    // finished) batches that didn't exist when this run started. This call's own internal
    // reconcile-if-empty (see bulk_fetch_pending_batch_infos()) also catches anything that finished
    // right at the tail end.
    $finalBatchInfos = bulk_fetch_pending_batch_infos($conn, $redis);
    $totalEmails = 0;
    $everSeenBatchIds = array_unique(array_merge(array_keys($batchInfos), array_keys($finalBatchInfos)));
    foreach ($everSeenBatchIds as $batchId) {
        $keys = $finalBatchInfos[$batchId]['keys'] ?? $batchInfos[$batchId]['keys'] ?? bulk_redis_keys($batchId);
        $completedAfter = (int) ($redis->get($keys['completed']) ?? 0);
        $batchEmails = max(0, $completedAfter - ($completedBefore[$batchId] ?? 0));
        $totalEmails += $batchEmails;
        $isDone = bulk_reconcile_batch($conn, $redis, $keys, $batchId);
        echo "[cron] batch $batchId: $batchEmails email(s) processed this run"
            . ($isDone ? " — batch complete.\n" : " — more remaining, will continue next tick.\n");
    }

    echo "[cron] run finished: $totalEmails email(s) across " . count($everSeenBatchIds) . " batch(es) touched, "
        . count($finalBatchInfos) . " batch(es) still pending, " . count($pids) . " worker(s), "
        . round(microtime(true) - $runStart, 1) . "s elapsed.\n";
} finally {
    // Compare-and-delete (Lua, atomic — GET+DEL as two separate calls would race against another
    // process's legitimate SET in between) instead of a bare DEL: this run must only ever clear
    // ITS OWN lock, never one that's since been legitimately re-acquired by someone else. Matters
    // because a run that's already past its own logic (e.g. an uncaught Throwable right here in the
    // finally, or — before the heartbeat fix above — simply running long) must not be able to wipe
    // out a lock a NEWER, still-alive run is actively depending on to stay exclusive.
    static $releaseLockScript = <<<'LUA'
        if redis.call("GET", KEYS[1]) == ARGV[1] then
            return redis.call("DEL", KEYS[1])
        end
        return 0
    LUA;
    $redis->eval($releaseLockScript, 1, CRON_LOCK_KEY, $lockToken);
}
