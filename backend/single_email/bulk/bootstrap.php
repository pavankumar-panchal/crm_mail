<?php
/**
 * Shared bootstrap for every bulk-validation CLI script (submit_batch.php, worker.php,
 * worker_batch.php, status.php). Loads the exact same validation engine the single-email HTTP
 * endpoint uses — SMTP_INCLUDE_ONLY skips the HTTP-only bootstrapping (headers, bearer auth) and
 * the MAIN HTTP block, leaving just the function definitions, including validate_email_core()
 * which does all the real work.
 *
 * CLI-only. Bulk jobs process potentially millions of live SMTP connections — this has no
 * business being reachable over HTTP directly under any circumstances. The HTTP bulk API
 * (bulk/api_submit.php etc.) does NOT go through this file — it requires queue_lib.php directly
 * (the queuing logic, with no CLI guard) and launches worker_batch.php as a background OS
 * process instead of including it in-request.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

// A CLI process (SSH shell, or — critically — a cron/Scheduled Tasks invocation, which is what
// makes this matter for cron_process_pending.php) does NOT inherit Apache's SetEnv (.htaccess)
// directives; those only apply within an actual Apache request. Confirmed directly on
// relyonmails2.com: every CLI script here failed with "Database connection failed" because
// DB_HOST/DB_USERNAME/etc were simply unset outside of a web request. Fills in only whatever the
// process environment doesn't already have (so it's a no-op wherever SetEnv-equivalent config
// already reached the process some other way) from a local, per-deployment file that is NOT part
// of the app's own file set — create config/.env.cli yourself on each server that needs this
// (KEY=VALUE per line, one per DB_*/SMTP_*/etc var), matching whatever that server's .htaccess
// already sets. Never trust this file's presence/absence as a security boundary — it's a
// plain-text credentials file, so keep its permissions as tight as the .htaccess it mirrors.
$cliEnvFile = __DIR__ . '/../config/.env.cli';
if (is_readable($cliEnvFile)) {
    foreach (file($cliEnvFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        if ($k !== '' && getenv($k) === false) putenv($k . '=' . trim($v));
    }
}

define('SMTP_INCLUDE_ONLY', true);
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/single_email_processor.php';
require_once __DIR__ . '/queue_lib.php';

// ─── Shared domain-group processing unit ───────────────────────────────────────────────────────
// The core of worker_batch.php's loop body, extracted so cron_process_pending.php (for hosts
// where auto-launching worker_batch.php via shell_exec isn't possible — see bulk/api_submit.php's
// disable_functions handling) can reuse the exact same logic instead of a second copy that could
// drift. Lives here (not queue_lib.php) because it needs validate_email_core()/smtp_verify_batch()
// etc. from single_email_processor.php, which queue_lib.php deliberately does NOT depend on (the
// HTTP bulk-submit endpoint requires queue_lib.php alone, with no validation-engine dependency).
//
// Claiming a domain WHOLE (one BLPOP marker, one worker takes every email at that domain) means a
// batch dominated by one big domain — the normal case: real lists are mostly Gmail/Yahoo/Outlook —
// only ever keeps ONE launched worker busy while every other one finds nothing to claim and exits.
// Confirmed directly: 30 workers launched against 30 gmail.com addresses, 29 of them logged
// "processed 0 domains / 0 emails" and idle-exited, one worker ground through all 30 sequentially.
//
// Fix: claim a bounded CHUNK of a domain's emails at a time, and re-push the domain marker if more
// remain — so many workers can each grab a different slice of the SAME big domain concurrently,
// up to the per-provider connection cap (SMTP_PROVIDER_CONCURRENCY_LIMITS in redis_cache.php:
// Google/Microsoft 20, Yahoo/Zoho 10). For providers already forced to one-connection-per-email
// anyway (Gmail/Microsoft/iCloud — is_known_non_catchall_provider(), no connection-reuse benefit
// exists for them regardless of chunk size) the chunk is just 1, so every worker gets its own
// email and the whole group runs in genuine parallel — verified: 30 gmail.com addresses across 30
// workers all completed within ~1-2s of submit, not one worker taking 30x as long. Non-strict
// domains (where reusing one connection for many RCPTs genuinely helps) keep a larger chunk so
// that optimization isn't thrown away.
const DOMAIN_CLAIM_CHUNK_SIZE = 50;

function bulk_domain_claim_chunk_size(string $domain): int
{
    return is_known_non_catchall_provider($domain) ? 1 : DOMAIN_CLAIM_CHUNK_SIZE;
}

// Claims and processes a chunk of queued emails for one domain of $batchId (chunk size depends on
// the domain — see bulk_domain_claim_chunk_size()). Blocks up to $blockSeconds waiting for a
// domain to claim; returns null if none was available in that window.
function bulk_process_one_domain_group($conn, $redis, array $keys, string $batchId, int $batchUserId, string $workerName, int $blockSeconds = 5): ?array
{
    $popped = $redis->blpop([$keys['domains']], $blockSeconds);
    if ($popped === null || !isset($popped[1])) return null;

    $domain = $popped[1];
    $domainEmailsKey = bulk_domain_emails_key($batchId, $domain);
    $chunkSize = bulk_domain_claim_chunk_size($domain);
    // LPOP with a count is atomic (Redis >=6.2) — safe even though this domain marker can now be
    // in the queue multiple times (one big domain worth of emails needs several chunk claims), so
    // several workers can be popping this same list concurrently without ever taking the same
    // email twice.
    $emails = $redis->lpop($domainEmailsKey, $chunkSize);
    if ($emails === null) $emails = [];
    elseif (!is_array($emails)) $emails = [$emails];
    // More left for this domain — requeue the marker so another (or this same) worker claims the
    // next chunk instead of the domain going unclaimed once this worker moves on.
    if ($redis->llen($domainEmailsKey) > 0) {
        $redis->rpush($keys['domains'], [$domain]);
    }

    $accounts = [];
    $emailByAccount = [];
    foreach ($emails as $email) {
        $atPos = strrpos($email, '@');
        if ($atPos === false) continue;
        $acct = substr($email, 0, $atPos);
        $accounts[] = $acct;
        $emailByAccount[$acct] = $email; // preserves original casing/formatting for validate_email_core()
    }
    if (empty($accounts)) return ['domain' => $domain, 'emails' => 0, 'valid' => 0, 'invalid' => 0, 'errors' => 0];

    worker_activity_log($workerName, 'claimed_domain', ['domain' => $domain, 'accounts' => count($accounts)]);

    try {
        // ONE shared connection (or a small handful, if the batch exceeds smtp_verify_batch()'s
        // per-connection RCPT cap) verifies every account at this domain.
        $workerIp = smtp_worker_ip_for_domain($domain);
        $identity = smtp_identity($conn);
        $batchResults = smtp_verify_batch($conn, $domain, $accounts, $identity['mail_froms'], $workerIp, 100, $workerName, $batchId);
        foreach ($batchResults as $acct => $r) {
            $email = $emailByAccount[$acct] ?? "$acct@$domain";
            smtp_batch_result_stash($email, $r);
        }
    } catch (Throwable $e) {
        sip_log("[$workerName] exception in smtp_verify_batch for domain $domain: " . $e->getMessage());
        // Fall through — validate_email_core() below will find no stashed result for these emails
        // and do its own normal per-email live check.
    }

    // Same per-email pipeline the original flat worker.php uses (classification, DB row, caching)
    // — completely unmodified; only the live SMTP step underneath it was already done above.
    //
    // Counters are committed PER EMAIL (pipelined: hset + completed + valid/invalid/errors all in
    // one round trip), not accumulated and flushed once at the end of this foreach — confirmed live
    // this matters: killing a worker mid-loop (SIGTERM, OOM, a Plesk resource limit) left results
    // for most of a chunk safely in 'results_hash' (each email's own hset already ran) while the
    // batch-level 'completed' counter, previously only incremented ONCE after the whole loop
    // finished, stayed exactly where it was before this chunk started — real work done, batch stuck
    // reporting itself incomplete forever, no way to tell without manually diffing 'results_hash'
    // against 'emails_list'. Per-email commits mean a mid-loop kill can only ever leave the counter
    // trailing the true state by "whatever this one email in flight was," never a whole chunk.
    //
    // $creditMultiplier accounts for this domain group's contribution to the batch's 'completed'
    // total including duplicates — NOT just 1 per unique address validated here. Every duplicate
    // bulk_queue_lines() found for an address (bulk:dup_count) is credited the SAME verdict as its
    // one real validation the moment that validation finishes, so a batch with repeated addresses
    // still reaches completed==total using its real submitted row count, without ever re-running
    // SMTP for a repeat. See queue_lib.php's 'email_seen'/'dup_count' keys.
    $validCount = 0; $invalidCount = 0; $errorCount = 0; $creditedCompleted = 0;
    $claimSize = count($emailByAccount);
    $processedInClaim = 0;
    // Progress heartbeat — a non-strict-provider claim can hold up to 50 accounts over one shared
    // SMTP connection (bulk_domain_claim_chunk_size()), and against a slow real mail server that can
    // legitimately run several minutes with NOTHING else logged between 'claimed_domain' and
    // 'finished'. Confirmed live: workers correctly still processing large claims against real
    // domains (vsnl.com, rediffmail.com — up to 366 emails accumulated) were showing as "stale" in
    // the live dashboard because nothing updated their last-seen time for 7+ minutes. Every 5
    // accounts within a claim is frequent enough that a worker genuinely still working never crosses
    // the dashboard's staleness window, while a worker that actually died still stops logging.
    $progressEvery = 5;
    foreach ($emailByAccount as $email) {
        $dupCredit = (int) ($redis->hget($keys['dup_count'], strtolower($email)) ?? 0);
        $creditMultiplier = 1 + $dupCredit; // this one live validation stands in for itself + N repeats
        try {
            $result = validate_email_core($conn, $email, $batchUserId, null, 'bulk-worker-batch', $workerName, $batchId);
            $status = $result['compact']['status'] ?? 'unknown';
            $isValid = in_array($status, ['valid', 'catch_all'], true);
            $isInvalid = in_array($status, ['invalid', 'do_not_mail'], true);
            if ($isValid) $validCount += $creditMultiplier;
            elseif ($isInvalid) $invalidCount += $creditMultiplier;
            $creditedCompleted += $creditMultiplier;
            $compactJson = json_encode($result['compact'] ?? []);
            $redis->pipeline(function ($pipe) use ($keys, $email, $compactJson, $creditMultiplier, $isValid, $isInvalid) {
                // Captured regardless of whether validate_email_core() actually wrote/touched a DB
                // row — a 24h validation_cache hit returns a real compact result without ever
                // reaching the emails-table INSERT/UPDATE. One HSET covers every duplicate too:
                // api_results.php looks results up by this same lowercased email string, and every
                // repeat row in 'emails_list' shares that identical string.
                $pipe->hset($keys['results_hash'], strtolower($email), $compactJson);
                $pipe->incrby($keys['completed'], $creditMultiplier);
                if ($isValid)   $pipe->incrby($keys['valid'], $creditMultiplier);
                if ($isInvalid) $pipe->incrby($keys['invalid'], $creditMultiplier);
            });
        } catch (Throwable $e) {
            // A repeat's credited count still needs to land somewhere on failure too, otherwise
            // completed<total forever and the batch never reconciles as done — charged to errors
            // here rather than silently dropped.
            $errorCount += $creditMultiplier;
            $creditedCompleted += $creditMultiplier;
            $redis->pipeline(function ($pipe) use ($keys, $creditMultiplier) {
                $pipe->incrby($keys['completed'], $creditMultiplier);
                $pipe->incrby($keys['errors'], $creditMultiplier);
            });
            sip_log("[$workerName] exception validating $email: " . $e->getMessage());
        }
        $processedInClaim++;
        if ($processedInClaim % $progressEvery === 0 && $processedInClaim < $claimSize) {
            worker_activity_log($workerName, 'progress', [
                'batch_id' => $batchId, 'domain' => $domain,
                'processed' => $processedInClaim, 'of' => $claimSize,
            ]);
        }
    }

    return ['domain' => $domain, 'emails' => $creditedCompleted, 'valid' => $validCount, 'invalid' => $invalidCount, 'errors' => $errorCount];
}

// Recovers a batch stuck in the exact failure mode confirmed live on relyonmails2.com: its domain
// queue is empty (nothing left to claim) but 'completed' hasn't reached 'total' — meaning some
// emails were LPOP'd off a domain's list (removing them from the claimable queue) by a worker that
// then died before finishing them (a crash, an OOM kill, an OS resource limit — the long-running
// design means workers now live for hours, widening the window for this vs. the old short-lived
// ticks). Once this happens, NOTHING would otherwise ever reclaim those emails — every future call
// just sees an empty queue and walks away, and the batch sits at "almost done" forever, exactly
// like the live dashboard showed (99.9%, ETA "1s", zero live workers).
//
// Finds exactly which submitted emails have no result yet (comparing 'emails_list' against
// 'results_hash' — the same diff method used to manually recover batches 7 and 10 earlier), requeues
// only those, and also recomputes 'completed'/'valid'/'invalid' directly from what 'results_hash'
// actually contains — self-correcting any historical counter drift from the same failure, not just
// fixing the queue. Returns how many emails were requeued (0 = nothing to heal).
function bulk_heal_orphaned_batch($conn, $redis, array $keys, string $batchId): int
{
    $submitted = array_unique(array_map('strtolower', $redis->lrange($keys['emails_list'], 0, -1)));
    $results = $redis->hgetall($keys['results_hash']);
    $validatedSet = array_flip(array_keys($results));

    $missing = [];
    foreach ($submitted as $email) {
        if (!isset($validatedSet[$email])) $missing[] = $email;
    }

    if (!empty($missing)) {
        $byDomain = [];
        foreach ($missing as $email) {
            $atPos = strrpos($email, '@');
            if ($atPos === false) continue;
            $byDomain[substr($email, $atPos + 1)][] = $email;
        }
        if (!empty($byDomain)) {
            $redis->pipeline(function ($pipe) use ($byDomain, $batchId) {
                foreach ($byDomain as $domain => $emails) {
                    $pipe->rpush(bulk_domain_emails_key($batchId, $domain), $emails);
                }
            });
            foreach (array_keys($byDomain) as $domain) {
                $redis->sadd($keys['domain_seen'], [$domain]); // harmless if already a member
                $redis->rpush($keys['domains'], [$domain]);
            }
        }
        sip_log("[heal] batch $batchId: requeued " . count($missing) . " orphaned email(s) across " . count($byDomain) . " domain(s)");
    }

    // Ground truth for everything that DOES have a result, regardless of whether anything above
    // needed requeuing — cheap relative to the LRANGE/HGETALL already paid above, and catches the
    // "counter alone drifted, queue was already fine" variant of the same underlying failure.
    $validCount = 0; $invalidCount = 0;
    foreach ($results as $json) {
        $status = json_decode($json, true)['status'] ?? 'unknown';
        if (in_array($status, ['valid', 'catch_all'], true)) $validCount++;
        elseif (in_array($status, ['invalid', 'do_not_mail'], true)) $invalidCount++;
    }
    $redis->set($keys['completed'], count($results));
    $redis->set($keys['valid'], $validCount);
    $redis->set($keys['invalid'], $invalidCount);

    return count($missing);
}

// Reconciles csv_list's DB row with Redis's live counters and marks the batch 'completed' when
// nothing is left — shared final step for worker.php/worker_batch.php/cron_process_pending.php.
function bulk_reconcile_batch($conn, $redis, array $keys, string $batchId): bool
{
    $remainingDomains = (int) $redis->llen($keys['domains']);
    $completed = (int)($redis->get($keys['completed']) ?? 0);
    $total = (int)($redis->get($keys['total']) ?? 0);
    $validCountTotal = (int)($redis->get($keys['valid']) ?? 0);
    $invalidCountTotal = (int)($redis->get($keys['invalid']) ?? 0);

    // total_emails is deliberately re-asserted here (not just left alone) — see worker.php's own
    // comment on this: validate_email_core()'s csv_list stats-refresh query undercounts whenever
    // an email was a duplicate of a pre-existing row from outside this batch. Redis's counter saw
    // every submitted email regardless of DB-row deduplication, so it's the authoritative source.
    $updStmt = $conn->prepare("UPDATE csv_list SET total_emails = ?, processed_count = ?, valid_count = ?, invalid_count = ? WHERE id = ?");
    $updStmt->bind_param('iiiii', $total, $completed, $validCountTotal, $invalidCountTotal, $batchId);
    $updStmt->execute();
    $updStmt->close();

    // Deliberately does NOT also check llen($keys['pending']) (the flat worker.php queue) — this
    // function is only ever called from the DOMAIN-GROUPED path (worker_batch.php,
    // cron_process_pending.php via bootstrap.php), which never touches 'pending' at all (both
    // queues get populated at submit time — see bulk_queue_lines() — but only one is ever drained,
    // by design; worker.php has its own separate, self-contained completion check that only looks
    // at 'pending'). Confirmed live: a batch that finished 100% via worker_batch.php alone stayed
    // stuck reporting status "running" forever, because 'pending' — never drained by that path —
    // never hit 0. $completed >= $total is already the authoritative signal (see the comment on
    // total_emails above); $remainingDomains === 0 just adds "and this worker type's own queue
    // specifically has nothing left to claim either."
    $isDone = ($remainingDomains === 0 && $completed >= $total && $total > 0);
    if ($isDone) {
        $redis->set($keys['status'], 'done');
        $doneStmt = $conn->prepare("UPDATE csv_list SET status = 'completed' WHERE id = ?");
        $doneStmt->bind_param('i', $batchId);
        $doneStmt->execute();
        $doneStmt->close();
        // 'email_seen'/'dup_count' are queue-time dedup bookkeeping only (see queue_lib.php) — once
        // every result is in 'results_hash' there's nothing left that needs them, so they vanish
        // with the rest of this batch's transient state rather than lingering in Redis forever.
        // 'results_hash'/'emails_list' are deliberately NOT touched here — api_results.php still
        // needs those to serve this batch's results after it's done.
        $redis->del([$keys['email_seen'], $keys['dup_count']]);
    }
    return $isDone;
}
