<?php
/**
 * Full index audit — checks every index across every table this codebase depends on, not just
 * the ones touched by this session's migration (client_rate_limit, request_metrics, etc). Ground
 * truth is a fully-tested local database — every index listed below was pulled directly from
 * `SELECT * FROM information_schema.STATISTICS` against it, not written from memory.
 *
 * This is read-only — it reports missing indexes, it does not create them. If something's
 * missing, re-run migrate_production_schema.php first (it self-heals the tables that script
 * owns), then re-run this. A handful of tables below (emails, users, oauth_*, csv_list,
 * exclude_*) predate this session's work and aren't self-healing — a genuine gap there means
 * the original single_email.sql schema import was incomplete, not a migration issue.
 *
 * Run:
 *   php verify_all_indexes.php                    (CLI)
 *   https://your-domain/path/verify_all_indexes.php?key=SEE_BELOW   (HTTP, key-gated)
 */

define('AUDIT_SECRET', 'ee130a239471713acfc93abdefebbe0673cec58500786d3d'); // same key convention as the migration script — change before uploading if you want a different one

$isCli = (PHP_SAPI === 'cli');
if (!$isCli && !hash_equals(AUDIT_SECRET, (string)($_GET['key'] ?? ''))) {
    http_response_code(403);
    header('Content-Type: text/plain');
    exit("Forbidden. Run via CLI, or pass ?key=<the secret defined in this file>.\n");
}
if (!$isCli) header('Content-Type: text/plain');

require_once __DIR__ . '/config/db.php';

// [table => [ [index_name, [columns...], is_unique], ... ] ]
$expected = [
    'client_rate_limit'   => [['PRIMARY', ['client_key'], true]],
    'request_metrics'     => [
        ['PRIMARY', ['id'], true],
        ['idx_created', ['created_at'], false],
        ['idx_endpoint', ['endpoint'], false],
    ],
    'domain_dns_cache'    => [['PRIMARY', ['domain'], true]],
    'domain_smtp_throttle'=> [['PRIMARY', ['domain'], true]],
    'smtp_domain_cache'   => [['PRIMARY', ['domain'], true]],
    'spamtrap_emails'     => [['PRIMARY', ['email'], true]],
    'smtp_retry_queue'    => [
        ['PRIMARY', ['id'], true],
        ['uq_email', ['email'], true],
        ['idx_next_retry', ['next_retry_at', 'final_status'], false],
    ],
    'validation_cache'    => [
        ['PRIMARY', ['id'], true],
        ['idx_key_type', ['cache_key', 'cache_type'], true],
        ['idx_expires', ['expires_at'], false],
        ['idx_type_expires', ['cache_type', 'expires_at'], false],
    ],
    'email_client_logs'   => [
        ['PRIMARY', ['id'], true],
        ['idx_email', ['email_id'], false],
        ['idx_ip', ['client_ip'], false],
    ],
    'emails'              => [
        ['PRIMARY', ['id'], true],
        ['idx_email', ['raw_emailid'], false],
        ['idx_domain', ['sp_domain'], false],
        ['idx_status', ['validation_status'], false],
        ['idx_retry', ['next_retry_at'], false],
        ['idx_worker_id', ['worker_id'], false],
        ['idx_csvlist_worker', ['csv_list_id', 'worker_id'], false],
        ['fk_emails_csvlist', ['csv_list_id'], false],
    ],
    'users'               => [
        ['PRIMARY', ['id'], true],
        ['uniq_email', ['email'], true],
    ],
    'oauth_access_tokens' => [
        ['PRIMARY', ['id'], true],
        ['access_token_hash', ['access_token_hash'], true],
        ['client_id', ['client_id'], false],
    ],
    'oauth_clients'       => [
        ['PRIMARY', ['id'], true],
        ['client_id', ['client_id'], true],
    ],
    'csv_list'            => [['PRIMARY', ['id'], true]],
    'exclude_accounts'    => [['PRIMARY', ['id'], true]],
    'exclude_domains'     => [['PRIMARY', ['id'], true]],
];

function tableExists($conn, $name)
{
    $r = $conn->query("SHOW TABLES LIKE '" . $conn->real_escape_string($name) . "'");
    return $r && $r->num_rows > 0;
}

function getIndexes($conn, $table)
{
    // group STATISTICS rows by index name, preserving column order via SEQ_IN_INDEX
    $r = $conn->query(
        "SELECT INDEX_NAME, COLUMN_NAME, NON_UNIQUE, SEQ_IN_INDEX
         FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $conn->real_escape_string($table) . "'
         ORDER BY INDEX_NAME, SEQ_IN_INDEX"
    );
    $out = [];
    while ($row = $r->fetch_assoc()) {
        $out[$row['INDEX_NAME']]['unique'] = ((int)$row['NON_UNIQUE'] === 0);
        $out[$row['INDEX_NAME']]['columns'][] = $row['COLUMN_NAME'];
    }
    return $out;
}

echo "=== Full index audit ===\n";
echo "Database: " . ($conn->query("SELECT DATABASE()")->fetch_row()[0] ?? '?') . "\n\n";

$missingCount = 0;
$checkedCount = 0;

foreach ($expected as $table => $indexes) {
    if (!tableExists($conn, $table)) {
        echo "[TABLE MISSING] $table — cannot check its indexes, table doesn't exist at all\n";
        $missingCount += count($indexes);
        continue;
    }
    $actual = getIndexes($conn, $table);
    foreach ($indexes as [$idxName, $cols, $unique]) {
        $checkedCount++;
        $label = "$table.$idxName (" . implode(', ', $cols) . ")" . ($unique ? ' [UNIQUE]' : '');
        if (!isset($actual[$idxName])) {
            echo "[MISSING] $label\n";
            $missingCount++;
            continue;
        }
        $actualCols = $actual[$idxName]['columns'];
        $actualUnique = $actual[$idxName]['unique'];
        if ($actualCols !== $cols) {
            echo "[MISMATCH] $label — found columns (" . implode(', ', $actualCols) . ") instead\n";
            $missingCount++;
        } elseif ($actualUnique !== $unique) {
            echo "[MISMATCH] $label — found as " . ($actualUnique ? 'UNIQUE' : 'non-unique') . " instead\n";
            $missingCount++;
        } else {
            echo "[OK] $label\n";
        }
    }
}

echo "\n=== Result ===\n";
echo "$checkedCount indexes checked across " . count($expected) . " tables.\n";
if ($missingCount === 0) {
    echo "All expected indexes present and correct.\n";
    exit(0);
} else {
    echo "$missingCount issue(s) found — see [MISSING]/[MISMATCH]/[TABLE MISSING] lines above.\n";
    echo "For the self-healing tables (client_rate_limit, request_metrics, domain_dns_cache,\n";
    echo "domain_smtp_throttle, smtp_domain_cache, spamtrap_emails, smtp_retry_queue,\n";
    echo "validation_cache, email_client_logs): re-run migrate_production_schema.php.\n";
    echo "For the rest (emails, users, oauth_*, csv_list, exclude_*): these predate this\n";
    echo "session's work — a gap there means the original schema import was incomplete.\n";
    exit(1);
}
