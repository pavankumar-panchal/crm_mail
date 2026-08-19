<?php
// Local PostgreSQL connection (campaign/high-traffic tables).
//
// The original app split load across two physical MySQL servers/databases
// (main "email_id" DB here, heavy-traffic "CRM" DB in db_campaign.php,
// cross-referenced in application SQL as "CRM.tablename"). Locally both
// already pointed at the same MySQL instance; this migration consolidates
// them into one Postgres database and one schema (postgresql/schema.sql).
// $conn_heavy is kept as a separate connection object (not just an alias
// of $conn) so files that only include this bootstrap still get a working,
// independently-transactable connection — the "CRM." table prefix is
// stripped automatically by the compat shim's query translator.

require_once __DIR__ . '/../includes/MysqliPgCompat.php';

$dbConfig = [
    'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => (int)(getenv('DB_PORT') ?: 5432),
    'name' => getenv('DB_NAME') ?: 'email_id',
    'username' => getenv('DB_USER') ?: 'myuser',
    'password' => getenv('DB_PASS') !== false ? getenv('DB_PASS') : 'root123',
];

$conn_heavy = mysqli_pg_compat_init();

if (!$conn_heavy->real_connect($dbConfig['host'], $dbConfig['username'], $dbConfig['password'], $dbConfig['name'], $dbConfig['port'])) {
    error_log("CRITICAL: Campaign DB connection failed: " . $conn_heavy->connect_error);
    die("Campaign database connection failed: " . $conn_heavy->connect_error);
}

$conn_heavy->set_charset("utf8mb4");

try {
    $conn_heavy->getPdo()->exec("SET lock_timeout = '2s'");
} catch (Throwable $e) {
    // ignore
}

register_shutdown_function(function () use ($conn_heavy) {
    if ($conn_heavy && $conn_heavy instanceof PgMysqli) {
        try {
            @$conn_heavy->close();
        } catch (Exception $e) {
            // ignore
        }
    }
});
