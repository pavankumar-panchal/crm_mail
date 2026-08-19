<?php
// All DB-backed caching and throttling: domain-level SMTP verdict cache, per-email 24h result
// cache, domain rate limiting, spam-trap list, greylist retry queue, and their supporting
// self-healing ensure_*_table() schema functions.

// ─── Domain Rate Limiting ─────────────────────────────────────────────────────────────────────
// Prevents hammering same domain and triggering 421/450 bulk blocks.
// Limits: known large providers → 3 req/min; others → 10 req/min
function ensure_domain_throttle_table($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;

    // MariaDB 5.5 limits index key length to 767 bytes.
    // utf8mb4 = 4 bytes/char → VARCHAR(191) = 764 bytes (safe).
    @$conn->query("CREATE TABLE IF NOT EXISTS domain_smtp_throttle (
        domain        VARCHAR(191) NOT NULL,
        window_start  INT(11)      NOT NULL DEFAULT 0,
        request_count SMALLINT     NOT NULL DEFAULT 0,
        PRIMARY KEY (domain)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Fix existing tables with oversized domain column.
    $colRes = $conn->query(
        "SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME   = 'domain_smtp_throttle'
           AND COLUMN_NAME  = 'domain'
         LIMIT 1"
    );
    if ($colRes && ($colRow = $colRes->fetch_assoc()) && (int)$colRow['CHARACTER_MAXIMUM_LENGTH'] > 191) {
        $pkRes = $conn->query(
            "SELECT COUNT(*) AS has_pk FROM information_schema.TABLE_CONSTRAINTS
             WHERE TABLE_SCHEMA    = DATABASE()
               AND TABLE_NAME      = 'domain_smtp_throttle'
               AND CONSTRAINT_TYPE = 'PRIMARY KEY'
             LIMIT 1"
        );
        if ($pkRes && ($pkRow = $pkRes->fetch_assoc()) && (int)$pkRow['has_pk'] > 0) {
            @$conn->query("ALTER TABLE domain_smtp_throttle DROP PRIMARY KEY");
        }
        @$conn->query("ALTER TABLE domain_smtp_throttle MODIFY domain VARCHAR(191) NOT NULL");
        @$conn->query("ALTER TABLE domain_smtp_throttle ADD PRIMARY KEY (domain)");
    }
}

function domain_rate_limit_check($conn, $domain)
{
    ensure_domain_throttle_table($conn);
    $now    = time();
    $window = 60; // 1-minute sliding window

    // Stricter limit for major shared providers (increased to allow manual rapid testing)
    $bigProviders = ['gmail.com','yahoo.com','hotmail.com','outlook.com','icloud.com',
                     'aol.com','protonmail.com','zoho.com','yandex.com','mail.ru'];
    $limit = in_array(strtolower($domain), $bigProviders, true) ? 300 : 1000;

    $cutoff = $now - $window;
    $sql = db_is_pg($conn)
        ? "INSERT INTO domain_smtp_throttle (domain, window_start, request_count)
                  VALUES (?, ?, 1)
                  ON CONFLICT (domain) DO UPDATE SET
                    request_count = CASE WHEN domain_smtp_throttle.window_start < ? THEN 1 ELSE domain_smtp_throttle.request_count + 1 END,
                    window_start  = CASE WHEN domain_smtp_throttle.window_start < ? THEN ? ELSE domain_smtp_throttle.window_start END"
        : "INSERT INTO domain_smtp_throttle (domain, window_start, request_count)
                  VALUES (?, ?, 1)
                  ON DUPLICATE KEY UPDATE
                    request_count = IF(window_start < ?, 1, request_count + 1),
                    window_start  = IF(window_start < ?, ?, window_start)";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('siiii', $domain, $now, $cutoff, $cutoff, $now);
    $stmt->execute();
    $stmt->close();

    $stmt2 = $conn->prepare("SELECT request_count FROM domain_smtp_throttle WHERE domain = ?");
    $stmt2->bind_param('s', $domain);
    $stmt2->execute();
    $row = $stmt2->get_result()->fetch_assoc();
    $stmt2->close();
    return intval($row['request_count'] ?? 1) <= $limit; // true = allowed, false = throttled
}

// ─── Spam Trap Detection ──────────────────────────────────────────────────────────────────────
function ensure_spamtrap_table($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;

    // MariaDB 5.5 limits index key length to 767 bytes.
    // utf8mb4 = 4 bytes/char → VARCHAR(191) = 764 bytes (safe), VARCHAR(320) = 1280 bytes (error).
    // Strategy: create fresh with VARCHAR(191). If table already exists, inspect and fix it.

    @$conn->query("CREATE TABLE IF NOT EXISTS spamtrap_emails (
        email      VARCHAR(191) NOT NULL,
        source     VARCHAR(100) DEFAULT NULL,
        added_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Check the actual column size on the existing table.
    $colRes = $conn->query(
        "SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME   = 'spamtrap_emails'
           AND COLUMN_NAME  = 'email'
         LIMIT 1"
    );
    if (!$colRes) return;
    $colRow = $colRes->fetch_assoc();
    if (!$colRow || (int)$colRow['CHARACTER_MAXIMUM_LENGTH'] <= 191) return; // already correct

    // Column is oversized. Check whether a PRIMARY KEY already exists before trying to drop it.
    $pkRes = $conn->query(
        "SELECT COUNT(*) AS has_pk FROM information_schema.TABLE_CONSTRAINTS
         WHERE TABLE_SCHEMA    = DATABASE()
           AND TABLE_NAME      = 'spamtrap_emails'
           AND CONSTRAINT_TYPE = 'PRIMARY KEY'
         LIMIT 1"
    );
    $hasPk = ($pkRes && ($pkRow = $pkRes->fetch_assoc()) && (int)$pkRow['has_pk'] > 0);

    if ($hasPk) {
        @$conn->query("ALTER TABLE spamtrap_emails DROP PRIMARY KEY");
    }
    @$conn->query("ALTER TABLE spamtrap_emails MODIFY email VARCHAR(191) NOT NULL");
    @$conn->query("ALTER TABLE spamtrap_emails ADD PRIMARY KEY (email)");
}

function is_spamtrap($conn, $email)
{
    ensure_spamtrap_table($conn);
    $e = strtolower(trim($email));
    $stmt = $conn->prepare("SELECT 1 FROM spamtrap_emails WHERE email = ? LIMIT 1");
    $stmt->bind_param('s', $e);
    $stmt->execute();
    $r = $stmt->get_result();
    $found = ($r && $r->num_rows > 0);
    $stmt->close();
    return $found;
}

// ─── SMTP Retry Queue ─────────────────────────────────────────────────────────────────────────
// When a result is greylisted, insert into retry queue so a cron job can re-verify later.
// On next validation of the same email, return the cached final result if already resolved.
function ensure_retry_table($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    @$conn->query("CREATE TABLE IF NOT EXISTS smtp_retry_queue (
        id             INT(11)      NOT NULL AUTO_INCREMENT,
        email_id       INT(11)      NOT NULL,
        email          VARCHAR(191) NOT NULL,
        domain         VARCHAR(255) NOT NULL,
        attempts       TINYINT      NOT NULL DEFAULT 0,
        next_retry_at  INT(11)      NOT NULL DEFAULT 0,
        final_status   VARCHAR(30)  DEFAULT NULL,
        final_response TEXT         DEFAULT NULL,
        created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at     DATETIME     DEFAULT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_email (email),
        KEY idx_next_retry (next_retry_at, final_status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// Queue a greylisted email for retry (called after first greylisted result)
function queue_for_retry($conn, $email_id, $email, $domain)
{
    ensure_retry_table($conn);
    $nextRetry = time() + 600; // retry after 10 minutes
    $eid = (int)$email_id;
    $sql = db_is_pg($conn)
        ? "INSERT INTO smtp_retry_queue (email_id, email, domain, attempts, next_retry_at)
                  VALUES (?, ?, ?, 1, ?)
                  ON CONFLICT (email) DO UPDATE SET
                    attempts      = smtp_retry_queue.attempts + 1,
                    next_retry_at = ?,
                    final_status  = NULL,
                    final_response = NULL"
        : "INSERT INTO smtp_retry_queue (email_id, email, domain, attempts, next_retry_at)
                  VALUES (?, ?, ?, 1, ?)
                  ON DUPLICATE KEY UPDATE
                    attempts      = attempts + 1,
                    next_retry_at = ?,
                    final_status  = NULL,
                    final_response = NULL";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('issii', $eid, $email, $domain, $nextRetry, $nextRetry);
    $stmt->execute();
    $stmt->close();
}

// Check if a previously queued email now has a final result
// Returns array with final_status/final_response, or null if still pending/not queued
function get_retry_result($conn, $email)
{
    ensure_retry_table($conn);
    $e = strtolower(trim($email));
    $stmt = $conn->prepare("SELECT final_status, final_response FROM smtp_retry_queue
                       WHERE email = ? AND final_status IS NOT NULL LIMIT 1");
    $stmt->bind_param('s', $e);
    $stmt->execute();
    $r = $stmt->get_result();
    $row = $r ? $r->fetch_assoc() : null;
    $stmt->close();
    if ($row) {
        return $row; // ['final_status'=>..., 'final_response'=>...]
    }
    return null;
}

// ─── Domain-level SMTP Result Cache ──────────────────────────────────────────────────────────
// Caches domain-level SMTP behaviour (catch-all, port-blocked, etc.) to avoid
// repeating expensive multi-port SMTP probes for every address at the same domain.
function ensure_domain_cache_table($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;

    // MariaDB 5.5 limits index key length to 767 bytes.
    // utf8mb4 = 4 bytes/char → VARCHAR(191) = 764 bytes (safe).
    @$conn->query("CREATE TABLE IF NOT EXISTS smtp_domain_cache (
        domain      VARCHAR(191) NOT NULL,
        verdict     VARCHAR(30)  NOT NULL,
        reason      TEXT         DEFAULT NULL,
        mx_host     VARCHAR(255) DEFAULT NULL,
        port_used   SMALLINT     DEFAULT NULL,
        cached_at   INT(11)      NOT NULL DEFAULT 0,
        ttl         INT(11)      NOT NULL DEFAULT 600,
        PRIMARY KEY (domain)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Fix existing tables with oversized domain column.
    $colRes = $conn->query(
        "SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME   = 'smtp_domain_cache'
           AND COLUMN_NAME  = 'domain'
         LIMIT 1"
    );
    if ($colRes && ($colRow = $colRes->fetch_assoc()) && (int)$colRow['CHARACTER_MAXIMUM_LENGTH'] > 191) {
        $pkRes = $conn->query(
            "SELECT COUNT(*) AS has_pk FROM information_schema.TABLE_CONSTRAINTS
             WHERE TABLE_SCHEMA    = DATABASE()
               AND TABLE_NAME      = 'smtp_domain_cache'
               AND CONSTRAINT_TYPE = 'PRIMARY KEY'
             LIMIT 1"
        );
        if ($pkRes && ($pkRow = $pkRes->fetch_assoc()) && (int)$pkRow['has_pk'] > 0) {
            @$conn->query("ALTER TABLE smtp_domain_cache DROP PRIMARY KEY");
        }
        @$conn->query("ALTER TABLE smtp_domain_cache MODIFY domain VARCHAR(191) NOT NULL");
        @$conn->query("ALTER TABLE smtp_domain_cache ADD PRIMARY KEY (domain)");
    }
}

// ─── Generic per-email full-result cache (validation_cache table) ────────────────────────────
// validation_cache already existed in the schema (cache_key/cache_type/result/expires_at/
// hit_count) but was never wired up. Used here with cache_type='email' and a 24-hour TTL: if the
// exact same email address is checked again within 24h, the identical compact response is
// returned immediately, skipping DNS resolution AND the live SMTP handshake entirely — not just
// the SMTP step. hit_count lets us prove this is actually being hit (see below).
// Adds an audit trail of what MX/IP data was actually checked for each logged request — separate
// from the domain_dns_cache/validation_cache performance caches above, this is purely for
// visibility (so you can look at email_client_logs and see exactly what was resolved for a given
// request), not used for any lookup/skip logic itself.
function ensure_email_client_logs_dns_columns($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    // information_schema.columns is the ANSI-standard view both MySQL and PostgreSQL expose
    // identically — one query works on either backend, unlike MySQL-only SHOW COLUMNS.
    $colRes = $conn->query("SELECT column_name FROM information_schema.columns WHERE table_name = 'email_client_logs' AND column_name = 'mx_hosts_checked'");
    if ($colRes && $colRes->num_rows === 0) {
        @$conn->query("ALTER TABLE email_client_logs ADD COLUMN mx_hosts_checked TEXT DEFAULT NULL");
    }
    $colRes2 = $conn->query("SELECT column_name FROM information_schema.columns WHERE table_name = 'email_client_logs' AND column_name = 'resolved_ip_used'");
    if ($colRes2 && $colRes2->num_rows === 0) {
        @$conn->query("ALTER TABLE email_client_logs ADD COLUMN resolved_ip_used VARCHAR(45) DEFAULT NULL");
    }
}

function ensure_validation_cache_table($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    @$conn->query("CREATE TABLE IF NOT EXISTS validation_cache (
        id         INT(11)      NOT NULL AUTO_INCREMENT,
        cache_key  VARCHAR(128) NOT NULL,
        cache_type ENUM('email','dns','disposable','domain','ratelimit') NOT NULL DEFAULT 'email',
        result     TEXT         NOT NULL,
        cached_at  DATETIME     NOT NULL,
        expires_at DATETIME     NOT NULL,
        hit_count  INT(10) UNSIGNED DEFAULT 0,
        PRIMARY KEY (id),
        UNIQUE KEY idx_key_type (cache_key, cache_type),
        KEY idx_expires (expires_at),
        KEY idx_type_expires (cache_type, expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function validation_cache_get($conn, $cacheKey, $cacheType)
{
    ensure_validation_cache_table($conn);
    $stmt = $conn->prepare("SELECT id, result FROM validation_cache
                             WHERE cache_key = ? AND cache_type = ? AND expires_at > NOW() LIMIT 1");
    $stmt->bind_param('ss', $cacheKey, $cacheType);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) return null;

    $upd = $conn->prepare("UPDATE validation_cache SET hit_count = hit_count + 1 WHERE id = ?");
    $upd->bind_param('i', $row['id']);
    $upd->execute();
    $upd->close();

    $decoded = json_decode($row['result'], true);
    return is_array($decoded) ? $decoded : null;
}

function validation_cache_set($conn, $cacheKey, $cacheType, array $result, $ttlSeconds)
{
    ensure_validation_cache_table($conn);
    $resultJson = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $sql = db_is_pg($conn)
        ? "INSERT INTO validation_cache (cache_key, cache_type, result, cached_at, expires_at, hit_count)
                  VALUES (?, ?, ?, NOW(), NOW() + (?::int * INTERVAL '1 second'), 0)
                  ON CONFLICT (cache_key, cache_type) DO UPDATE SET result = ?, cached_at = NOW(),
                    expires_at = NOW() + (?::int * INTERVAL '1 second'), hit_count = 0"
        : "INSERT INTO validation_cache (cache_key, cache_type, result, cached_at, expires_at, hit_count)
                  VALUES (?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? SECOND), 0)
                  ON DUPLICATE KEY UPDATE result = ?, cached_at = NOW(),
                    expires_at = DATE_ADD(NOW(), INTERVAL ? SECOND), hit_count = 0";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('sssisi', $cacheKey, $cacheType, $resultJson, $ttlSeconds, $resultJson, $ttlSeconds);
    $stmt->execute();
    $stmt->close();
}

function domain_cache_get($conn, $domain)
{
    $d = strtolower($domain);

    // Redis front-cache (bulk workers only — see redis_cache.php). Same reasoning as
    // resolve_mx_pairs(): sub-millisecond hit instead of a DB round trip, only matters at bulk
    // volume where the same domain gets checked by many different emails in one run.
    $fromRedis = redis_catchall_get($d);
    if ($fromRedis !== null) return $fromRedis;

    ensure_domain_cache_table($conn);
    $now = time();
    $stmt = $conn->prepare("SELECT verdict, reason, mx_host FROM smtp_domain_cache
                         WHERE domain = ? AND (cached_at + ttl) > ? LIMIT 1");
    $stmt->bind_param('si', $d, $now);
    $stmt->execute();
    $r = $stmt->get_result();
    $row = $r ? $r->fetch_assoc() : null;
    $stmt->close();
    if ($row) redis_catchall_set($d, $row);
    return $row ?: null;
}

// ─── Robust MX resolver ───────────────────────────────────────────────────────────────────────
// Returns sorted array of MX hostnames. Uses two methods so neither silently fails:
//   1. getmxrr()            — fastest, but fails on some DNS configs / LAMPP local setups
//   2. dns_get_record(MX)   — PHP's fallback via libresolv; works where getmxrr() doesn't
//   3. dns_get_record(A)    — last resort: use the domain's A record host as mail server
// ─── Persistent (cross-request) domain MX/DNS cache ───────────────────────────────────────────
// domain_dns_cache already existed in the schema but was never wired up. TTL is 3 months: MX
// infrastructure for a given domain changes rarely, so re-resolving on every single request is
// pure waste — this is the DNS-lookup-skipping cache path. Table had no PRIMARY KEY at all
// (couldn't be upserted safely), fixed here the same way the other *_cache tables in this file
// self-heal their schema on first use.
function ensure_domain_dns_cache_table($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;

    @$conn->query("CREATE TABLE IF NOT EXISTS domain_dns_cache (
        domain       VARCHAR(191) NOT NULL,
        mx_hosts     TEXT         NOT NULL,
        resolved_ip  VARCHAR(255) DEFAULT NULL,
        last_checked DATETIME     NOT NULL,
        expires_at   DATETIME     DEFAULT NULL,
        PRIMARY KEY (domain)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Fix a pre-existing table that has no PRIMARY KEY and/or an oversized domain column.
    $colRes = $conn->query(
        "SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'domain_dns_cache' AND COLUMN_NAME = 'domain' LIMIT 1"
    );
    $needsResize = $colRes && ($colRow = $colRes->fetch_assoc()) && (int)$colRow['CHARACTER_MAXIMUM_LENGTH'] > 191;

    $pkRes = $conn->query(
        "SELECT COUNT(*) AS has_pk FROM information_schema.TABLE_CONSTRAINTS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'domain_dns_cache' AND CONSTRAINT_TYPE = 'PRIMARY KEY' LIMIT 1"
    );
    $hasPk = ($pkRes && ($pkRow = $pkRes->fetch_assoc()) && (int)$pkRow['has_pk'] > 0);

    if ($needsResize) {
        if ($hasPk) @$conn->query("ALTER TABLE domain_dns_cache DROP PRIMARY KEY");
        @$conn->query("ALTER TABLE domain_dns_cache MODIFY domain VARCHAR(191) NOT NULL");
        $hasPk = false;
    }
    if (!$hasPk) {
        // Duplicate domains can exist from before this table had a key; keep the most recent row.
        @$conn->query("DELETE t1 FROM domain_dns_cache t1
                       INNER JOIN domain_dns_cache t2
                       WHERE t1.domain = t2.domain AND t1.last_checked < t2.last_checked");
        @$conn->query("ALTER TABLE domain_dns_cache ADD PRIMARY KEY (domain)");
    }
}

function domain_dns_cache_get($conn, $domain)
{
    ensure_domain_dns_cache_table($conn);
    $stmt = $conn->prepare("SELECT mx_hosts, resolved_ip FROM domain_dns_cache WHERE domain = ? AND expires_at > NOW() LIMIT 1");
    $stmt->bind_param('s', $domain);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) return null;
    $pairs = json_decode($row['mx_hosts'], true);
    if (!is_array($pairs)) return null;
    // resolved_ip rides along with the MX pairs so a cache hit can skip the IP lookup too, not
    // just the MX lookup — see mx_resolved_ip() in dns_resolution.php for the caller side of this.
    return ['pairs' => $pairs, 'resolved_ip' => $row['resolved_ip'] ?: null];
}

// Returns the primary IP it resolved (or null), so callers can reuse it immediately after a live
// lookup instead of only benefiting on the NEXT request's cache hit — see mx_resolved_ip().
function domain_dns_cache_set($conn, $domain, array $pairs)
{
    ensure_domain_dns_cache_table($conn);
    $mxHostsJson = json_encode($pairs);
    // Best-effort A-record IP for the top-priority host — not used for the actual SMTP
    // connection, which always resolves the hostname itself at connect time (a stale cached IP
    // here has no bearing on that); this is purely for display/logging (resolved_ip in the API
    // response), which is what previously forced a second live lookup even on an MX cache hit.
    $primaryIp = null;
    if (!empty($pairs)) {
        $ips = @gethostbynamel($pairs[0]['host']);
        if ($ips && is_array($ips) && count($ips) > 0) $primaryIp = $ips[0];
    }
    $sql = db_is_pg($conn)
        ? "INSERT INTO domain_dns_cache (domain, mx_hosts, resolved_ip, last_checked, expires_at)
                  VALUES (?, ?, ?, NOW(), NOW() + INTERVAL '3 months')
                  ON CONFLICT (domain) DO UPDATE SET mx_hosts = ?, resolved_ip = ?, last_checked = NOW(),
                    expires_at = NOW() + INTERVAL '3 months'"
        : "INSERT INTO domain_dns_cache (domain, mx_hosts, resolved_ip, last_checked, expires_at)
                  VALUES (?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL 3 MONTH))
                  ON DUPLICATE KEY UPDATE mx_hosts = ?, resolved_ip = ?, last_checked = NOW(),
                    expires_at = DATE_ADD(NOW(), INTERVAL 3 MONTH)";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('sssss', $domain, $mxHostsJson, $primaryIp, $mxHostsJson, $primaryIp);
    $stmt->execute();
    $stmt->close();
    return $primaryIp;
}

// ─── Per-domain SMTP behaviour stats ──────────────────────────────────────────────────────────
// From email_verification_idea.pdf's "Record Statistics" section: track avg response time and
// last-failure per domain so a domain's SMTP behaviour is a queryable fact, not something you'd
// have to reconstruct from storage/smtp_logs/*.log by hand. Lives on domain_dns_cache (not
// smtp_domain_cache) because that table already gets touched for EVERY domain on EVERY request —
// smtp_domain_cache only ever gets a row for catch_all domains by design (see domain_cache_set()).
function ensure_smtp_domain_stats_columns($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    $existing = [];
    $res = $conn->query("SELECT column_name FROM information_schema.columns WHERE table_name = 'domain_dns_cache'");
    if ($res) { while ($row = $res->fetch_assoc()) $existing[] = strtolower($row['column_name']); }
    if (!in_array('smtp_avg_ms', $existing, true)) {
        @$conn->query("ALTER TABLE domain_dns_cache ADD COLUMN smtp_avg_ms INT DEFAULT NULL");
    }
    if (!in_array('smtp_attempts', $existing, true)) {
        @$conn->query("ALTER TABLE domain_dns_cache ADD COLUMN smtp_attempts INT NOT NULL DEFAULT 0");
    }
    if (!in_array('smtp_failures', $existing, true)) {
        @$conn->query("ALTER TABLE domain_dns_cache ADD COLUMN smtp_failures INT NOT NULL DEFAULT 0");
    }
    if (!in_array('smtp_last_failure_at', $existing, true)) {
        // DATETIME is MySQL-only — Postgres has no such type (it's TIMESTAMP there). Branching
        // explicitly instead of relying on translate_mysql_sql_to_pg() (config/pg_compat.php),
        // which is currently a pass-through no-op — see the smtp_identity_counter table comment
        // in smtp_protocol.php for the same trap found earlier.
        $type = db_is_pg($conn) ? 'TIMESTAMP' : 'DATETIME';
        @$conn->query("ALTER TABLE domain_dns_cache ADD COLUMN smtp_last_failure_at $type DEFAULT NULL");
    }
}

// Exponential moving average (avg = avg*0.8 + new*0.2) instead of a true running mean — one
// UPDATE, no need to track a separate running-sum column, and it naturally weights recent
// behaviour higher, which matters more for "is this domain currently slow" than a lifetime average.
function record_smtp_domain_stats($conn, $domain, int $durationMs, bool $success): void
{
    ensure_smtp_domain_stats_columns($conn);
    $d = strtolower($domain);
    if ($success) {
        $sql = "UPDATE domain_dns_cache
                SET smtp_avg_ms = CASE WHEN smtp_avg_ms IS NULL THEN ? ELSE ROUND(smtp_avg_ms * 0.8 + ? * 0.2) END,
                    smtp_attempts = smtp_attempts + 1
                WHERE domain = ?";
        $stmt = $conn->prepare($sql);
        if ($stmt) { $stmt->bind_param('iis', $durationMs, $durationMs, $d); $stmt->execute(); $stmt->close(); }
    } else {
        $sql = db_is_pg($conn)
            ? "UPDATE domain_dns_cache
                SET smtp_avg_ms = CASE WHEN smtp_avg_ms IS NULL THEN ? ELSE ROUND(smtp_avg_ms * 0.8 + ? * 0.2) END,
                    smtp_attempts = smtp_attempts + 1, smtp_failures = smtp_failures + 1, smtp_last_failure_at = NOW()
                WHERE domain = ?"
            : "UPDATE domain_dns_cache
                SET smtp_avg_ms = CASE WHEN smtp_avg_ms IS NULL THEN ? ELSE ROUND(smtp_avg_ms * 0.8 + ? * 0.2) END,
                    smtp_attempts = smtp_attempts + 1, smtp_failures = smtp_failures + 1, smtp_last_failure_at = NOW()
                WHERE domain = ?";
        $stmt = $conn->prepare($sql);
        if ($stmt) { $stmt->bind_param('iis', $durationMs, $durationMs, $d); $stmt->execute(); $stmt->close(); }
    }
    // No matching domain_dns_cache row yet (e.g. the "no MX found" fallback path never inserted
    // one) — nothing to attach stats to; not worth an INSERT here since the row will exist after
    // the next resolve_mx_pairs() call for this domain anyway.
}

function domain_cache_set($conn, $domain, $verdict, $reason, $mxHost = '', $portUsed = null)
{
    ensure_domain_cache_table($conn);

    // ── CACHE POLICY: only cache catch_all domain behaviour ───────────────────────────────────
    // catch_all = every address at this domain is accepted by the SMTP server → permanent domain
    //             trait, no value in re-probing for each address at this domain.
    //
    // Do NOT cache:
    //   invalid  → re-check; the domain or mailbox may start working
    //   risky    → re-check; temporary port block / unreachable / spam policy may lift
    //   unknown  → inconclusive, always try again
    //   greylisted → transient, must retry after delay
    //   valid    → per-email result, stored in emails table, not a domain property
    if ($verdict !== 'catch_all') return;

    $ttl = 1800; // catch-all: 30 min TTL
    $d   = strtolower($domain);
    $v   = $verdict;
    $rs  = substr($reason ?? '', 0, 500);
    $mx  = $mxHost ?? '';
    $p   = intval($portUsed ?? 0);
    $now = time();
    // Both branches keep exactly 13 placeholders (7 in VALUES + 6 in the update clause) so the
    // single bind_param() call below — passing 13 values — works unchanged against either SQL
    // string; only the update-clause syntax itself differs between the two dialects.
    $sql = db_is_pg($conn)
        ? "INSERT INTO smtp_domain_cache (domain, verdict, reason, mx_host, port_used, cached_at, ttl)
                  VALUES (?,?,?,?,?,?,?)
                  ON CONFLICT (domain) DO UPDATE SET verdict=?, reason=?, mx_host=?,
                  port_used=?, cached_at=?, ttl=?"
        : "INSERT INTO smtp_domain_cache (domain, verdict, reason, mx_host, port_used, cached_at, ttl)
                  VALUES (?,?,?,?,?,?,?)
                  ON DUPLICATE KEY UPDATE verdict=?, reason=?, mx_host=?,
                  port_used=?, cached_at=?, ttl=?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('ssssiiisssiii', $d, $v, $rs, $mx, $p, $now, $ttl, $v, $rs, $mx, $p, $now, $ttl);
    $stmt->execute();
    $stmt->close();
    redis_catchall_set($d, ['verdict' => $v, 'reason' => $rs, 'mx_host' => $mx]);
}

// ─── Bulk-propagate a domain cache verdict to all other pending emails ────────────────────────
// After one email at a domain is definitively resolved, update all OTHER unprocessed emails at
// the same domain so they inherit the domain verdict without a redundant SMTP probe.
function propagate_domain_cache_to_peers($conn, $domain, $verdict, $reason, $excludeEmailId = 0)
{
    // Only propagate domain-level verdicts (not per-email ones)
    if ($verdict === 'greylisted' || $verdict === 'unknown') return;

    $ds = in_array($verdict, ['valid', 'risky', 'unknown', 'catch_all'], true) ? 1 : 0;
    $cachedReason = $reason . ' [domain cache]';

    $d   = strtolower($domain);
    $rs  = substr($cachedReason, 0, 500);
    $v   = $verdict;
    $exc = intval($excludeEmailId);

    // Only update emails that haven't been processed yet (domain_processed = 0)
    // This avoids overwriting emails that were individually verified with a better result.
    // MySQL's UPDATE...LIMIT is a proprietary extension Postgres doesn't support at all (not a
    // syntax variant — Postgres UPDATE has no LIMIT clause, period). Postgres needs the same cap
    // expressed as a subquery selecting which rows to touch. Found live on relyonmails2.com: this
    // only fires for catch-all-type verdicts (propagating one email's domain verdict to unprocessed
    // peers at the same domain), which is exactly why it only surfaced for Yahoo/catch-all domains
    // and not the far more common valid/invalid single-email path.
    $sql = db_is_pg($conn)
        ? "UPDATE emails
              SET domain_status = ?,
                  domain_processed = 1,
                  validation_status = ?,
                  validation_response = ?
            WHERE id IN (
                SELECT id FROM emails
                 WHERE LOWER(sp_domain) = ? AND domain_processed = 0 AND id != ?
                 LIMIT 2000
            )"
        : "UPDATE emails
              SET domain_status = ?,
                  domain_processed = 1,
                  validation_status = ?,
                  validation_response = ?
            WHERE LOWER(sp_domain) = ?
              AND domain_processed = 0
              AND id != ?
              LIMIT 2000";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('isssi', $ds, $v, $rs, $d, $exc);
    $stmt->execute();
    $stmt->close();
}
