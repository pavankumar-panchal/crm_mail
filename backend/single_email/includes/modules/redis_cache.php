<?php
// Optional Redis front-cache for DNS/MX and catch-all lookups, sitting in front of the existing
// MySQL/Postgres-backed caches (domain_dns_cache, smtp_domain_cache) — not replacing them.
//
// Only active when something registers a Predis client via bulk_redis_client($client), which
// bulk/bootstrap.php does for every bulk worker. The single-email HTTP endpoint never registers
// one, so this stays a no-op there — that path already measured sub-millisecond DB cache lookups
// (see the MySQL vs Postgres benchmarking earlier), so Redis has no proven benefit for a single
// request. It matters for bulk: a batch of 100k+ emails hitting the same handful of domains
// (gmail.com, yahoo.com, corporate domains) turns thousands of DB round trips into thousands of
// sub-millisecond Redis GETs instead, and avoids re-paying a fresh DB connection's overhead
// per lookup when workers are churning through a queue as fast as possible.
function bulk_redis_client($set = null)
{
    static $client = null;
    if ($set !== null) $client = $set;
    return $client;
}

// TTLs deliberately shorter than the DB-backed caches behind them (domain_dns_cache: 3 months,
// smtp_domain_cache: 30 min) — Redis here is a fast, disposable front-cache for the lifetime of a
// bulk run, not a new source of truth. If Redis is flushed or a key expires, the DB cache behind
// it still has the answer, just one round trip slower.
const REDIS_DNS_TTL = 86400;   // 24h — matches the PDF's own suggested DNS cache lifetime
const REDIS_CATCHALL_TTL = 1800; // 30 min — matches smtp_domain_cache's existing TTL, so the two
                                  // layers can't disagree about whether a domain is still "fresh"

function redis_dns_get($domain)
{
    $r = bulk_redis_client();
    if (!$r) return null;
    $v = $r->get("dns:$domain");
    if ($v === null) return null;
    $decoded = json_decode($v, true);
    return is_array($decoded) ? $decoded : null;
}

function redis_dns_set($domain, array $pairs)
{
    $r = bulk_redis_client();
    if (!$r) return;
    $r->setex("dns:$domain", REDIS_DNS_TTL, json_encode($pairs));
}

function redis_catchall_get($domain)
{
    $r = bulk_redis_client();
    if (!$r) return null;
    $v = $r->get("catchall:$domain");
    if ($v === null) return null;
    return json_decode($v, true);
}

function redis_catchall_set($domain, array $result)
{
    $r = bulk_redis_client();
    if (!$r) return;
    $r->setex("catchall:$domain", REDIS_CATCHALL_TTL, json_encode($result));
}

// ─── Provider-level connection-storm lock (bulk workers only) ────────────────────────────────
// From email_verification_idea.pdf's "Rate Limiting" + "SMTP Connection Locks" sections: cap how
// many bulk workers can hold a live connection to the SAME provider's mail servers at once, so
// e.g. 50 workers racing through a mixed batch don't all open Gmail connections simultaneously
// and trip Google's abuse detection. A counting semaphore (several connections are fine, just not
// unlimited), not a single mutex. No-op (always "acquires") when no Redis client is registered —
// same convention as every other function in this file, so the single-email HTTP path (which
// never calls bulk_redis_client()) is unaffected; connection storms are a many-concurrent-workers
// problem bulk has and single-request HTTP doesn't.
const SMTP_PROVIDER_CONCURRENCY_LIMITS = [
    'google'    => 20,
    'microsoft' => 20,
    'yahoo'     => 10,
    'zoho'      => 10,
];
const SMTP_PROVIDER_CONCURRENCY_DEFAULT = 15;

function smtp_provider_lock_acquire(string $provider, float $waitTimeoutSec = 5.0): bool
{
    $r = bulk_redis_client();
    if (!$r) return true; // nothing to coordinate — let the caller proceed

    $limit = SMTP_PROVIDER_CONCURRENCY_LIMITS[$provider] ?? SMTP_PROVIDER_CONCURRENCY_DEFAULT;
    $key = "lock:count:$provider";
    $deadline = microtime(true) + $waitTimeoutSec;
    while (true) {
        // INCR-then-check (not check-then-INCR) so two workers can't both read "under the limit"
        // and both proceed — INCR is atomic, an overshoot is closed by immediately decrementing
        // back out rather than by any check beforehand.
        $count = $r->incr($key);
        if ($count === 1) $r->expire($key, 30); // safety TTL — a crashed worker can't wedge this open forever
        if ($count <= $limit) return true;
        $r->decr($key);
        if (microtime(true) > $deadline) return true; // waited long enough — proceed rather than stall the batch
        usleep(100000);
    }
}

function smtp_provider_lock_release(string $provider): void
{
    $r = bulk_redis_client();
    if (!$r) return;
    $r->decr("lock:count:$provider");
}
