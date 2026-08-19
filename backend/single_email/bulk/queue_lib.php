<?php
/**
 * Shared bulk-queuing logic — deliberately NOT CLI-guarded (unlike bootstrap.php), so both the
 * CLI submit_batch.php AND the HTTP bulk-submit API endpoint (bulk/api_submit.php) can require
 * this file directly and share one implementation instead of two copies drifting apart.
 */

require_once __DIR__ . '/vendor_predis/vendor/autoload.php';

// $forceNew bypasses the cached client — required in a pcntl_fork()-ed child (see
// cron_process_pending.php's parallel workers), which otherwise inherits the parent's already-open
// TCP socket and would corrupt the Redis protocol stream the moment both processes write to it.
function get_redis(bool $forceNew = false): Predis\Client
{
    static $client = null;
    if ($forceNew || $client === null) {
        $client = new Predis\Client([
            'scheme' => 'tcp',
            'host'   => '127.0.0.1',
            'port'   => 6379,
        ]);
        // Registers this same connection as the DNS/catch-all front-cache (redis_cache.php) —
        // every bulk worker gets the fast-path automatically, with no change needed at the call
        // sites in dns_resolution.php/cache.php, which check bulk_redis_client() and no-op if
        // nothing has registered (i.e. the single-email HTTP path, which never calls get_redis()).
        bulk_redis_client($client);
    }
    return $client;
}

// Redis key naming for one batch — centralized here so every script agrees on the scheme.
function bulk_redis_keys(string $batchId): array
{
    return [
        'pending'      => "bulk:pending:$batchId",      // LIST of emails still to validate (flat queue — original worker.php)
        'domains'      => "bulk:domains:$batchId",       // LIST of unique domains ready to claim (domain-grouped worker_batch.php)
        'domain_seen'  => "bulk:domain_seen:$batchId",   // SET: dedup so a domain is only pushed onto 'domains' once
        // SET: every (lowercased) email address queued for WORK so far this batch. A CSV with the
        // same address twice (common — re-exported lead lists, merged sources) would otherwise get
        // that address validated twice: two live SMTP round trips, and for a strict provider
        // forced to one-RCPT-per-connection (is_known_non_catchall_provider()) that's two full
        // connections for zero extra information. Only the FIRST occurrence of an address is ever
        // pushed onto a work queue (bulk_queue_lines() below); later occurrences are counted in
        // 'dup_count' instead and credited from the first occurrence's eventual result — see
        // bulk_process_one_domain_group() in bootstrap.php. Deleted once the batch completes (see
        // bulk_reconcile_batch()) — it's queueing bookkeeping, not part of the batch's permanent
        // result record.
        'email_seen'   => "bulk:email_seen:$batchId",
        // HASH: lowercased email -> count of EXTRA times it appeared after the first occurrence.
        // Only the first occurrence is actually validated; bulk_process_one_domain_group() reads
        // this to credit 'completed'/'valid'/'invalid' for the duplicates too once the first
        // occurrence's real result is known, so batch progress still adds up to every submitted
        // row, not just the unique ones. Deleted on batch completion, same as 'email_seen'.
        'dup_count'    => "bulk:dup_count:$batchId",
        // Permanent record of every email submitted to this batch, in order — unlike 'pending'/
        // 'domains' above, workers never drain this. Exists because emails.csv_list_id doesn't
        // reliably identify "which rows belong to this batch": validate_email_core() reuses an
        // existing row (by user_id+email) or short-circuits entirely on a 24h cache hit WITHOUT
        // ever touching csv_list_id, so a re-submitted address' row can silently belong to
        // whichever batch (or single-email call) first created it. api_results.php reads the
        // real submitted list from here and looks results up by (user_id, email) instead.
        'emails_list'  => "bulk:emails_list:$batchId",
        // HASH: lowercased email -> JSON compact result (same shape /api/single-email returns).
        // Populated directly by the worker right after validate_email_core() returns, regardless
        // of whether that call hit the DB or short-circuited on the 24h whole-result cache — a
        // cache hit never touches the `emails` table at all, so this is the only reliable place a
        // batch's actual per-email output lives when that happens. See api_results.php.
        'results_hash' => "bulk:results:$batchId",
        'total'        => "bulk:total:$batchId",       // STRING: total submitted
        'completed'    => "bulk:completed:$batchId",   // STRING: INCR'd per finished email (success or failure)
        'valid'        => "bulk:valid:$batchId",        // STRING: INCR'd when result is 'valid'/'catch_all'
        'invalid'      => "bulk:invalid:$batchId",      // STRING: INCR'd when result is 'invalid'/'do_not_mail'
        'errors'       => "bulk:errors:$batchId",       // STRING: INCR'd on an uncaught exception per email
        'status'       => "bulk:status:$batchId",       // STRING: submitting|running|done
        'started_at'   => "bulk:started_at:$batchId",   // STRING: unix timestamp
    ];
}

// Per-domain email list key — dynamic (one per unique domain in a batch), so not part of the
// fixed bulk_redis_keys() map above. Domain-grouped worker_batch.php LPOPs this list after
// claiming the domain from the 'domains' queue.
function bulk_domain_emails_key(string $batchId, string $domain): string
{
    return "bulk:domain_emails:$batchId:" . strtolower($domain);
}

// csv_list row is the queryable batch record (status.php, the results API, and the worker
// reconciliation step at the end of a run all read/write it).
function bulk_create_batch_row($conn, int $userId, string $listName, string $fileName): int
{
    // list_name is VARCHAR(100), file_name is VARCHAR(150) in the schema.
    $listName = substr($listName, 0, 100);
    $fileName = substr($fileName, 0, 150);
    $stmt = $conn->prepare("INSERT INTO csv_list (user_id, list_name, file_name, status) VALUES (?, ?, ?, 'pending')");
    $stmt->bind_param('iss', $userId, $listName, $fileName);
    $stmt->execute();
    $batchId = (int)$conn->insert_id;
    $stmt->close();
    return $batchId;
}

// Detects a CSV header row and returns the index of its "email" column, or null if this line
// doesn't look like a header — either it's a plain bare email (no comma) or a data row (contains
// '@', so it's a value, not a column name).
function bulk_detect_email_header_column(string $line): ?int
{
    if (strpos($line, '@') !== false) return null;
    if (strpos($line, ',') === false) {
        // Single-column file — no comma to split on, so the ONLY sane header shape is a bare
        // "email"/"e-mail"/"email address" token by itself (anything else with no '@' and no
        // comma is ambiguous, and safer to treat as plain data than risk misdetecting a header).
        // Column index 0 either way (there's only one column) — the point of a non-null return
        // here is purely "skip this line, it's a header", not which index to extract from.
        return preg_match('/^e-?mail(\s*address)?$/i', trim($line)) ? 0 : null;
    }
    $fields = str_getcsv($line);
    foreach ($fields as $i => $f) {
        if (stripos(trim($f), 'email') !== false) return $i;
    }
    return null;
}

// Extracts the email address from one line. No comma -> plain "one email per line" format
// (unchanged from the original submit_batch.php behavior). Comma present -> real CSV: uses
// $emailColIndex if a header identified one, otherwise scans fields for the first one
// containing '@' (robust against a headerless CSV with columns in an unexpected order).
function bulk_extract_email(string $line, ?int $emailColIndex): ?string
{
    $line = trim($line);
    if ($line === '') return null;
    if (strpos($line, ',') === false) return $line;

    $fields = str_getcsv($line);
    if ($emailColIndex !== null && isset($fields[$emailColIndex])) {
        $candidate = trim($fields[$emailColIndex]);
        if ($candidate !== '') return $candidate;
    }
    foreach ($fields as $f) {
        $f = trim($f);
        if (strpos($f, '@') !== false) return $f;
    }
    return null;
}

// Queues every email from $lines (any iterable of raw lines — an fgets() generator for a file on
// disk, or a plain array from an uploaded file already in memory) into Redis: BOTH the flat queue
// (worker.php) and the domain-grouped queue (worker_batch.php) — pick one worker type, running
// both against the same batch double-validates every email. Chunked (5000 lines) so a
// multi-million-line file stays bounded in memory regardless of how many unique domains it has.
//
// Emails are deduplicated (case-insensitive) against 'email_seen' BEFORE hitting a work queue —
// only the first occurrence of an address in this batch is ever pushed to bulk_domain_emails_key()
// for actual SMTP validation; repeats are tallied in 'dup_count' and credited from the first
// occurrence's result once it's known (bulk_process_one_domain_group() in bootstrap.php). Every
// occurrence still lands in 'emails_list' (the permanent per-row record api_results.php reads) and
// counts toward the returned total — dedup only skips redundant SMTP work, never a row from the
// user's own count of what they submitted.
//
// Returns the total number of emails queued (including duplicates — see above).
function bulk_queue_lines($redis, array $keys, string $batchId, iterable $lines): int
{
    $total = 0;
    $chunk = [];
    $chunkSize = 5000;
    $emailColIndex = null;
    $headerChecked = false;

    $flushChunk = function () use ($redis, &$chunk, $keys, $batchId) {
        if (empty($chunk)) return;
        $flat = [];
        $lowerList = [];
        foreach ($chunk as [$domain, $email]) {
            $flat[] = $email;
            $lowerList[] = strtolower($email);
        }
        $redis->rpush($keys['pending'], $flat);
        $redis->rpush($keys['emails_list'], $flat); // permanent record — see bulk_redis_keys()

        // One pipelined round trip classifies every email in this chunk as first-seen (SADD
        // returns 1) or a repeat (returns 0) — against the SAME persistent set for the whole
        // batch, so this catches repeats across chunks too, not just within one chunk.
        $seenResults = $redis->pipeline(function ($pipe) use ($lowerList, $keys) {
            foreach ($lowerList as $lower) $pipe->sadd($keys['email_seen'], [$lower]);
        });

        $byDomain = [];
        $dupLowers = [];
        foreach ($chunk as $i => [$domain, $email]) {
            if (($seenResults[$i] ?? 0) === 1) {
                if ($domain !== '') $byDomain[$domain][] = $email;
            } else {
                $dupLowers[] = $lowerList[$i];
            }
        }

        if (!empty($dupLowers)) {
            $redis->pipeline(function ($pipe) use ($dupLowers, $keys) {
                foreach ($dupLowers as $lower) $pipe->hincrby($keys['dup_count'], $lower, 1);
            });
        }

        if (!empty($byDomain)) {
            $redis->pipeline(function ($pipe) use ($byDomain, $batchId) {
                foreach ($byDomain as $domain => $emails) {
                    $pipe->rpush(bulk_domain_emails_key($batchId, $domain), $emails);
                }
            });
            // Checked individually (not pipelined) — each domain's SADD return value (1 = newly
            // added to the batch) decides whether it also needs pushing onto the claimable domain
            // queue; still one round trip per UNIQUE domain in this chunk, not per email.
            foreach (array_keys($byDomain) as $domain) {
                if ($redis->sadd($keys['domain_seen'], [$domain]) === 1) {
                    $redis->rpush($keys['domains'], [$domain]);
                }
            }
        }
        $chunk = [];
    };

    foreach ($lines as $rawLine) {
        $line = rtrim((string)$rawLine, "\r\n");
        $trimmed = trim($line);
        if ($trimmed === '' || $trimmed[0] === '#') continue;

        if (!$headerChecked) {
            $headerChecked = true;
            $hdrCol = bulk_detect_email_header_column($trimmed);
            if ($hdrCol !== null) {
                $emailColIndex = $hdrCol;
                continue; // header row consumed, not data
            }
        }

        $email = bulk_extract_email($trimmed, $emailColIndex);
        if ($email === null) continue;

        $atPos = strrpos($email, '@');
        $domain = $atPos !== false ? strtolower(substr($email, $atPos + 1)) : '';
        $chunk[] = [$domain, $email];
        $total++;
        if (count($chunk) >= $chunkSize) $flushChunk();
    }
    $flushChunk();
    return $total;
}

// Generator wrapper so a file on disk can be passed to bulk_queue_lines() without loading it
// entirely into memory — mirrors the fgets() loop the original CLI script used directly.
function bulk_lines_from_file(string $path): Generator
{
    $handle = fopen($path, 'r');
    if (!$handle) return;
    while (($line = fgets($handle)) !== false) {
        yield $line;
    }
    fclose($handle);
}
