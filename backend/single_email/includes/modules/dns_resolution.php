<?php
// MX/domain DNS resolution, including the 3-month domain_dns_cache-backed lookup that avoids
// re-resolving the same domain's MX records on every request.

// One-line log summary of a priority-sorted MX pair list, calling out the highest-priority
// (lowest pri number) tier explicitly, since that's the tier smtp_probe_mx_tiers() tries first
// and is what "which MX host did this actually use" questions usually mean.
function mx_pairs_summary(array $pairs): string
{
    if (empty($pairs)) return 'none';
    $topPri = $pairs[0]['pri'];
    $topHosts = array_column(array_filter($pairs, fn($p) => $p['pri'] === $topPri), 'host');
    return 'highest-priority tier (pri=' . $topPri . '): ' . implode(', ', $topHosts)
        . ' | all: ' . json_encode($pairs);
}

// Domain resolution and update
function resolve_domain($conn, $email_id)
{
    $stmt = $conn->prepare("SELECT sp_domain FROM emails WHERE id = ? LIMIT 1");
    if (!$stmt) return ['error' => 'db_prepare'];
    $stmt->bind_param('i', $email_id);
    $stmt->execute();
    $res = $stmt->get_result();
    if (!$row = $res->fetch_assoc()) {
        $stmt->close();
        return ['error' => 'not_found'];
    }
    $domain = $row['sp_domain'];
    $stmt->close();

    // Reuses the same domain_dns_cache-backed lookup as resolve_mx()/resolve_mx_tiers() below
    // (including its own no-MX -> domain-A-record fallback, method 3) instead of running an
    // independent live MX -> A/AAAA chain on every single call. That used to mean this function
    // paid a fresh live DNS round trip even when resolve_mx_pairs() had already answered for this
    // exact domain from cache moments earlier in the same request/process.
    $pairs = resolve_mx_pairs($conn, $domain);
    $primaryIp = mx_resolved_ip($domain);
    $ips = $primaryIp ? [$primaryIp] : [];

    // "Resolved" means the domain has a usable MX/A route (pairs non-empty) — not merely that we
    // captured a display IP for it, which mx_resolved_ip() may miss (e.g. an IPv6-only MX host,
    // since domain_dns_cache_set()'s gethostbynamel() is IPv4-only) even though the route exists.
    $status = empty($pairs) ? 0 : 1;
    $message = $primaryIp ? implode(',', $ips) : ($status ? 'MX/A record found; no A/AAAA IP resolved' : 'No MX/A records');
    $up = $conn->prepare("UPDATE emails SET domain_verified = 1, domain_status = ?, validation_response = ? WHERE id = ?");
    if ($up) {
        $up->bind_param('isi', $status, $message, $email_id);
        $up->execute();
        $up->close();
		
    }
    return ['domain' => $domain, 'resolved' => $status === 1, 'ips' => $ips, 'message' => $message, 'domain_status' => $status];
}

// Shared resolution core for resolve_mx() and resolve_mx_tiers() below — avoids duplicating the
// three-method DNS fallback chain in two places. Two cache layers:
//   1. In-process static cache — avoids re-resolving the same domain twice within one request
//      (it's otherwise looked up once for display, once again inside smtp_verify() for probing).
//   2. domain_dns_cache (DB, 3-month TTL) — avoids a live DNS round trip on the NEXT request for
//      the same domain entirely. This is the "skip DNS unless stale" behaviour: within the TTL,
//      DNS resolution for a domain never happens at all, cached MX tiers are used directly.
// Tracks, per domain, whether the last resolve_mx_pairs() call for it was served from
// domain_dns_cache ('cache') or required a live DNS lookup ('live') — validation_log() reports
// this per request so the domain-cache speedup is a checkable fact, not an assumed one.
function mx_resolution_source(string $domain, ?string $set = null): string
{
    static $registry = [];
    if ($set !== null) $registry[$domain] = $set;
    return $registry[$domain] ?? 'unresolved';
}

// Companion to mx_resolution_source(): the primary IP for the domain's top-priority MX host,
// captured whichever way resolve_mx_pairs() last resolved this domain (domain_dns_cache hit or a
// live lookup just now). resolve_domain() reads this instead of running its own separate live
// DNS chain, so a domain that already answered the MX cache doesn't pay a second live lookup
// just to report an IP.
function mx_resolved_ip(string $domain, ?string $set = null): ?string
{
    static $registry = [];
    if ($set !== null) $registry[$domain] = $set;
    return $registry[$domain] ?? null;
}

function resolve_mx_pairs($conn, string $domain): array
{
    static $cache = [];
    if (array_key_exists($domain, $cache)) {
        // In-process reuse within THIS request (resolve_mx() is called once early for display,
        // then resolve_mx_tiers() calls it again for the actual SMTP probe) — the real dns_source
        // (cache vs live) was already recorded on the first call below; don't overwrite it here.
        return $cache[$domain];
    }

    // Redis front-cache (bulk workers only — see redis_cache.php). Checked before the DB cache
    // since it's the same round trip either way when it misses, but sub-millisecond and skips a
    // DB query entirely when it hits.
    $fromRedis = redis_dns_get($domain);
    if ($fromRedis !== null) {
        $cache[$domain] = $fromRedis;
        mx_resolution_source($domain, 'cache');
        smtp_log($domain, 'DNS_REDIS_HIT', 'redis dns:' . $domain . ': ' . mx_pairs_summary($fromRedis) . ' (no DB query, no live DNS lookup)');
        return $fromRedis;
    }

    $cached = domain_dns_cache_get($conn, $domain);
    if ($cached !== null) {
        $cache[$domain] = $cached['pairs'];
        mx_resolution_source($domain, 'cache');
        if ($cached['resolved_ip']) mx_resolved_ip($domain, $cached['resolved_ip']);
        smtp_log($domain, 'DNS_CACHE_HIT', 'domain_dns_cache: ' . mx_pairs_summary($cached['pairs']) . ' (no live DNS lookup this request)');
        redis_dns_set($domain, $cached['pairs']);
        return $cached['pairs'];
    }

    $pairs = [];
    $method = null;

    // Method 1: getmxrr
    $hosts = []; $prios = [];
    if (@getmxrr($domain, $hosts, $prios) && !empty($hosts)) {
        for ($i = 0; $i < count($hosts); $i++) {
            $pairs[] = ['host' => rtrim($hosts[$i], '.'), 'pri' => $prios[$i] ?? 0];
        }
        $method = 'getmxrr';
    }

    // Method 2: dns_get_record(DNS_MX) — fallback when getmxrr returns nothing
    if (empty($pairs)) {
        $recs = @dns_get_record($domain, DNS_MX);
        if (!empty($recs)) {
            foreach ($recs as $rec) {
                if (!empty($rec['target'])) {
                    $pairs[] = ['host' => rtrim($rec['target'], '.'), 'pri' => $rec['pri'] ?? 0];
                }
            }
            $method = 'dns_get_record(MX)';
        }
    }

    // Method 3: no MX at all — check if the domain itself has an A record and accepts mail directly
    if (empty($pairs)) {
        $aRecs = @dns_get_record($domain, DNS_A);
        if (!empty($aRecs)) {
            // Use the domain name as the mail server (RFC 5321 §5 allows this)
            $pairs[] = ['host' => $domain, 'pri' => 0];
            $method = 'A-record fallback (no MX)';
        }
    }

    if (empty($pairs)) {
        $cache[$domain] = [];
        mx_resolution_source($domain, 'live');
        domain_dns_cache_set($conn, $domain, []); // cache the "no MX" result too — same 3-month TTL
        redis_dns_set($domain, []);
        smtp_log($domain, 'DNS_RESOLVED', 'Live lookup: no MX or A records found for this domain', false);
        return [];
    }
    usort($pairs, fn($a, $b) => $a['pri'] - $b['pri']);
    $cache[$domain] = $pairs;
    mx_resolution_source($domain, 'live');
    $primaryIp = domain_dns_cache_set($conn, $domain, $pairs);
    if ($primaryIp) mx_resolved_ip($domain, $primaryIp);
    redis_dns_set($domain, $pairs);
    smtp_log($domain, 'DNS_RESOLVED', "Live lookup via $method, cached 3mo: " . mx_pairs_summary($pairs));
    return $pairs;
}

function resolve_mx($conn, string $domain): array
{
    $pairs = resolve_mx_pairs($conn, $domain);
    if (empty($pairs)) return [];
    return array_values(array_unique(array_map(fn($p) => $p['host'], $pairs)));
}

// ─── MX priority tiers ────────────────────────────────────────────────────────────────────────
// Groups MX hosts by priority value: [[host,host,...] tier0, [host,...] tier1, ...], ascending.
// Per RFC 5321 §5.1, hosts sharing the same priority are explicitly interchangeable — a client
// may try them in any order/combination. Different priorities must still be tried in order
// (lower first), since a distinct backup priority can mean genuinely different infrastructure
// (e.g. a third-party spam-filtering failover) with different verification behaviour.
// This lets the caller safely race same-priority hosts concurrently while still respecting
// priority ordering between tiers.
function resolve_mx_tiers($conn, string $domain): array
{
    $pairs = resolve_mx_pairs($conn, $domain);
    if (empty($pairs)) return [];
    $tiers = [];
    foreach ($pairs as $p) {
        $tiers[$p['pri']][] = $p['host'];
    }
    ksort($tiers, SORT_NUMERIC);
    return array_values(array_map('array_unique', $tiers));
}
