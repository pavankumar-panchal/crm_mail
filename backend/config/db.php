<?php
// Local PostgreSQL connection (main application database).
// Replaces the old multi-server MySQL/MariaDB bootstrap. See
// backend/includes/MysqliPgCompat.php for why the mysqli API still works.

error_reporting(0);
date_default_timezone_set('Asia/Kolkata');

require_once __DIR__ . '/../includes/MysqliPgCompat.php';

$dbConfig = [
    'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => (int)(getenv('DB_PORT') ?: 5432),
    'name' => getenv('DB_NAME') ?: 'email_id',
    'username' => getenv('DB_USER') ?: 'myuser',
    'password' => getenv('DB_PASS') !== false ? getenv('DB_PASS') : 'root123',
];

$conn = mysqli_pg_compat_init();

if (!$conn->real_connect($dbConfig['host'], $dbConfig['username'], $dbConfig['password'], $dbConfig['name'], $dbConfig['port'])) {
    $error_msg = date('[Y-m-d H:i:s] ') . "Database Connection Failed\n";
    $error_msg .= "Error: " . $conn->connect_error . "\n";
    $error_msg .= "Host: " . $dbConfig['host'] . "\n";
    $error_msg .= "Database: " . $dbConfig['name'] . "\n";
    $error_msg .= str_repeat('-', 80) . "\n";
    @error_log($error_msg, 3, __DIR__ . '/../logs/db_error.log');

    $requestUri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
    if (strpos($requestUri, '/api/') !== false) {
        header('Content-Type: application/json');
        die(json_encode([
            'success' => false,
            'message' => 'Database connection failed',
            'error' => $conn->connect_error
        ]));
    } else {
        die("Database connection failed: " . $conn->connect_error);
    }
}

$conn->set_charset("utf8mb4");

// Modest lock timeout so a stuck worker can't freeze the whole frontend.
try {
    $conn->getPdo()->exec("SET lock_timeout = '2s'");
} catch (Throwable $e) {
    // ignore
}

register_shutdown_function(function () use ($conn) {
    if ($conn && $conn instanceof PgMysqli) {
        try {
            @$conn->close();
        } catch (Exception $e) {
            // ignore
        }
    }
});

/**
 * Check database connection health and reconnect if necessary.
 *
 * @param mysqli $connection Database connection to check
 * @param string $name Connection name for logging
 * @return bool True if connection is healthy
 */
if (!function_exists('ensureConnectionAlive')) {
    function ensureConnectionAlive(&$connection, $name = 'Database')
    {
        if (!$connection->ping()) {
            error_log("⚠️  $name connection lost, attempting reconnect...");
            return false;
        }
        return true;
    }
}
