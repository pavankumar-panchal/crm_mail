<?php
/**
 * One-time schema migration: brings a production DB up to date with everything the local
 * development work added — 2 new tables (client_rate_limit, request_metrics) and index/column
 * fixes on existing tables (domain_dns_cache PRIMARY KEY, email_client_logs audit columns, etc).
 *
 * Deliberately calls the SAME ensure_*_table() functions the live code already calls lazily on
 * first use — not a separately hand-written SQL script. That's the point: there's only one place
 * these table definitions live, so this migration can never drift out of sync with what the code
 * actually expects. Every ensure_*() function is idempotent (CREATE TABLE IF NOT EXISTS + guarded
 * ALTER TABLE checks) — safe to run against a fresh DB, a partially-migrated one, or one that
 * already has everything (it'll just report "already up to date" for those).
 *
 * Run once, from the command line, on the server:
 *   php migrate_production_schema.php
 *
 * If you don't have shell/SSH access (shared hosting, FTP-only), it also runs over HTTP — but
 * ONLY with the correct secret key below, so the URL alone isn't enough for anyone else to
 * trigger it:
 *   https://your-domain/path/migrate_production_schema.php?key=THE_SECRET_BELOW
 *
 * Either way: this touches schema, so DELETE THIS FILE from the server immediately after it
 * reports success. Don't leave a schema-migration script sitting on a live server indefinitely,
 * gated or not.
 */

// Change this before uploading, or at minimum treat it as a one-time-use secret you discard by
// deleting this file right after running it. Not an env var — on shared hosting you often can't
// set one, and this script only needs to exist for the few minutes it takes to run once.
define('MIGRATION_SECRET', 'ee130a239471713acfc93abdefebbe0673cec58500786d3d');

$isCli = (PHP_SAPI === 'cli');
$providedKey = $_GET['key'] ?? '';
if (!$isCli && !hash_equals(MIGRATION_SECRET, (string)$providedKey)) {
    http_response_code(403);
    header('Content-Type: text/plain');
    exit("Forbidden. Run via CLI, or pass ?key=<the secret defined in this file>.\n");
}
if (!$isCli) header('Content-Type: text/plain');

define('SMTP_INCLUDE_ONLY', true);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/single_email_processor.php';

echo "=== Schema migration starting ===\n";
echo "Connected to database: " . ($conn->query("SELECT DATABASE()")->fetch_row()[0] ?? '?') . "\n\n";

function tableExists($conn, $name)
{
    $r = $conn->query("SHOW TABLES LIKE '" . $conn->real_escape_string($name) . "'");
    return $r && $r->num_rows > 0;
}

function hasPrimaryKey($conn, $table)
{
    $r = $conn->query(
        "SELECT COUNT(*) AS c FROM information_schema.TABLE_CONSTRAINTS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $conn->real_escape_string($table) . "'
           AND CONSTRAINT_TYPE = 'PRIMARY KEY'"
    );
    return $r && (int)$r->fetch_assoc()['c'] > 0;
}

function columnExists($conn, $table, $column)
{
    $r = $conn->query("SHOW COLUMNS FROM `$table` LIKE '" . $conn->real_escape_string($column) . "'");
    return $r && $r->num_rows > 0;
}

$steps = [
    // [label, table this step targets, callable]
    ['client_rate_limit table (per-caller rate limiting)', 'client_rate_limit', fn() => ensure_client_rate_limit_table($conn)],
    ['request_metrics table (latency/cache-hit/error tracking)', 'request_metrics', fn() => ensure_request_metrics_table($conn)],
    ['domain_smtp_throttle table (per-destination-domain throttle)', 'domain_smtp_throttle', fn() => ensure_domain_throttle_table($conn)],
    ['spamtrap_emails table', 'spamtrap_emails', fn() => ensure_spamtrap_table($conn)],
    ['smtp_retry_queue table (greylist retry)', 'smtp_retry_queue', fn() => ensure_retry_table($conn)],
    ['smtp_domain_cache table (domain-level catch-all cache)', 'smtp_domain_cache', fn() => ensure_domain_cache_table($conn)],
    ['email_client_logs audit columns (mx_hosts_checked, resolved_ip_used)', 'email_client_logs', fn() => ensure_email_client_logs_dns_columns($conn)],
    ['validation_cache table (24h per-email result cache)', 'validation_cache', fn() => ensure_validation_cache_table($conn)],
    ['domain_dns_cache table (3-month MX/DNS cache)', 'domain_dns_cache', fn() => ensure_domain_dns_cache_table($conn)],
];

$failures = 0;
foreach ($steps as [$label, $table, $fn]) {
    $existedBefore = tableExists($conn, $table);
    try {
        $fn();
        $existsNow = tableExists($conn, $table);
        if (!$existsNow) {
            echo "[FAIL] $label — table still missing after running, check DB error log\n";
            $failures++;
        } elseif (!$existedBefore) {
            echo "[CREATED] $label\n";
        } else {
            echo "[OK] $label (already existed, checked/fixed indexes)\n";
        }
    } catch (Throwable $e) {
        echo "[ERROR] $label — " . $e->getMessage() . "\n";
        $failures++;
    }
}

echo "\n=== Verifying indexes ===\n";
$indexChecks = [
    ['domain_dns_cache', 'domain', 'PRIMARY KEY on domain_dns_cache'],
    ['client_rate_limit', 'client_key', 'PRIMARY KEY on client_rate_limit'],
    ['smtp_domain_cache', 'domain', 'PRIMARY KEY on smtp_domain_cache'],
];
foreach ($indexChecks as [$table, $col, $desc]) {
    if (!tableExists($conn, $table)) {
        echo "[SKIP] $desc — table doesn't exist\n";
        continue;
    }
    echo (hasPrimaryKey($conn, $table) ? "[OK] " : "[MISSING] ") . "$desc\n";
    if (!hasPrimaryKey($conn, $table)) $failures++;
}

foreach (['mx_hosts_checked', 'resolved_ip_used'] as $col) {
    if (tableExists($conn, 'email_client_logs')) {
        $ok = columnExists($conn, 'email_client_logs', $col);
        echo ($ok ? "[OK] " : "[MISSING] ") . "email_client_logs.$col column\n";
        if (!$ok) $failures++;
    }
}

$uniqueKeyRes = $conn->query(
    "SELECT COUNT(*) AS c FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'validation_cache' AND INDEX_NAME = 'idx_key_type'"
);
$hasUniqueKey = $uniqueKeyRes && (int)$uniqueKeyRes->fetch_assoc()['c'] > 0;
echo ($hasUniqueKey ? "[OK] " : "[MISSING] ") . "UNIQUE KEY idx_key_type on validation_cache (cache_key, cache_type)\n";
if (!$hasUniqueKey) $failures++;

echo "\n=== Result ===\n";
if ($failures === 0) {
    echo "All schema checks passed. Database is up to date.\n";
    exit(0);
} else {
    echo "$failures check(s) failed — review the output above before considering this done.\n";
    exit(1);
}
