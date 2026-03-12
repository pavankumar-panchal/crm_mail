<?php

// Detect which physical server we're on
$server1_ip = '174.141.233.174';
$server2_ip = '207.244.80.245';

// Check if we're running on Server 1 or Server 2
$currentServerIp = gethostbyname(gethostname());
$isServer1 = ($currentServerIp === $server1_ip || file_exists('/var/www/vhosts/payrollsoft.in'));
$isServer2 = ($currentServerIp === $server2_ip || file_exists('/var/www/vhosts/relyonmail.xyz'));

// Detect if running on a local machine (neither production server)
$isLocal = !$isServer1 && !$isServer2;

// Auto-detect: If running on Server 1 (not local, not Server 2), set flag
if (!$isLocal && !$isServer1 && !$isServer2) {
    $isServer1 = true;
}

// Campaign DB Configuration
if ($isServer2) {
    // Running ON Server 2 - use localhost for Server 2 DB
    $heavy_host     = '127.0.0.1';
    $heavy_username = 'CRM';
    $heavy_password = '55y60jgW*';
    $heavy_database = 'CRM';
    error_log("[DB_CAMPAIGN] SERVER 2 detected → Connecting to SERVER 2 locally at 127.0.0.1");
} elseif ($isLocal) {
    // LOCAL — 127.0.0.1 forces TCP; 'localhost' uses the wrong Unix socket
    $heavy_host     = '127.0.0.1';
    $heavy_username = 'root';
    $heavy_password = '';
    $heavy_database = 'CRM';
    error_log("[DB_CAMPAIGN] LOCAL detected → Connecting to local MySQL at 127.0.0.1");
} else {
    // Running ON Server 1 - connect remotely to Server 2 DB
    $heavy_host     = '207.244.80.245';
    $heavy_username = 'CRM';
    $heavy_password = '55y60jgW*';
    $heavy_database = 'CRM';
    error_log("[DB_CAMPAIGN] SERVER 1 detected → Connecting to SERVER 2 remotely at 207.244.80.245");
}

// Determine if this is a campaign background process
$phpSelf = isset($_SERVER['PHP_SELF']) ? $_SERVER['PHP_SELF'] : '';
$scriptFilename = isset($_SERVER['SCRIPT_FILENAME']) ? $_SERVER['SCRIPT_FILENAME'] : '';
$isCampaignProcessHeavy = php_sapi_name() === 'cli' && (
    strpos($phpSelf, 'campaign_cron.php') !== false ||
    strpos($phpSelf, 'email_blast') !== false ||
    strpos($phpSelf, 'worker') !== false ||
    basename($scriptFilename, '.php') === 'campaign_cron'
);

// Create connection with optimized settings
$conn_heavy = mysqli_init();
if (!$conn_heavy) {
    die('mysqli_init failed for campaign database');
}

// Set connection timeouts
if ($isCampaignProcessHeavy) {
    $conn_heavy->options(MYSQLI_OPT_CONNECT_TIMEOUT, 3); // Fast timeout for workers
    $conn_heavy->options(MYSQLI_OPT_READ_TIMEOUT, 120); // Increased to 120s for 1 lakh+ bulk inserts
} else {
    $conn_heavy->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
    $conn_heavy->options(MYSQLI_OPT_READ_TIMEOUT, 30);
}

// Enable compression for remote connections (Server 1 → Server 2)
if ($isServer1 && !$isServer2 && !$isLocal) {
    $conn_heavy->options(MYSQLI_CLIENT_COMPRESS, true);
}

// Connect to Server 2's campaign database
if (!$conn_heavy->real_connect($heavy_host, $heavy_username, $heavy_password, $heavy_database)) {
    error_log("CRITICAL: Campaign DB Connection to $heavy_host FAILED: " . mysqli_connect_error());
    die("Campaign database connection failed - CRM must be on Server 2!");
}

// Log successful connection for verification
error_log("✓ Campaign DB Connected - Host: $heavy_host, Database: $heavy_database");

$conn_heavy->set_charset("utf8mb4");

// Set optimal settings for high-traffic campaign database
try {
    $conn_heavy->query("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");
} catch (mysqli_sql_exception $e) {
    // Ignore if not supported
}

// Optimize lock timeouts based on process type
if ($isCampaignProcessHeavy) {
    // Campaign workers: Medium timeout, auto-cleanup idle connections
    try {
        $conn_heavy->query("SET SESSION innodb_lock_wait_timeout = 5"); // 5 second lock timeout
    } catch (mysqli_sql_exception $e) {
        // Ignore if not supported
    }
    
    try {
        $conn_heavy->query("SET SESSION wait_timeout = 7200"); // 2 hour idle timeout (workers run for hours)
    } catch (mysqli_sql_exception $e) {
        // Ignore if not supported
    }
    
    try {
        $conn_heavy->query("SET SESSION interactive_timeout = 7200");
    } catch (mysqli_sql_exception $e) {
        // Ignore if not supported
    }
    
    // Low priority writes (not supported in all MySQL/MariaDB versions)
    try {
        $conn_heavy->query("SET SESSION sql_low_priority_updates = 1");
    } catch (mysqli_sql_exception $e) {
        // Ignore if not supported
    }
    
    // Use READ-COMMITTED to reduce lock contention
    try {
        $conn_heavy->query("SET SESSION transaction_isolation = 'READ-COMMITTED'");
    } catch (mysqli_sql_exception $e) {
        try {
            $conn_heavy->query("SET SESSION tx_isolation = 'READ-COMMITTED'");
        } catch (mysqli_sql_exception $e2) {
            // Ignore
        }
    }
} else {
    // Web/API: Fast fail to prevent frontend blocking
    try {
        $conn_heavy->query("SET SESSION innodb_lock_wait_timeout = 1"); // 1 second for web
    } catch (mysqli_sql_exception $e) {
        // Ignore if not supported
    }
    
    try {
        $conn_heavy->query("SET SESSION wait_timeout = 600"); // 10 minutes for web
    } catch (mysqli_sql_exception $e) {
        // Ignore if not supported
    }
    
    try {
        $conn_heavy->query("SET SESSION interactive_timeout = 600");
    } catch (mysqli_sql_exception $e) {
        // Ignore if not supported
    }
}

// CRITICAL VERIFICATION: Confirm we're connected to the right database
$verify_db = $conn_heavy->query("SELECT DATABASE() as current_db");
if ($verify_db) {
    $db_info = $verify_db->fetch_assoc();
    $actual_db = $db_info['current_db'];
    error_log("✓ Verified connected to database: $actual_db");
    
    if ($actual_db !== $heavy_database) {
        error_log("CRITICAL ERROR: Connected to WRONG database! Expected: $heavy_database, Got: $actual_db");
        die("Database connection error - connected to wrong database!");
    }
} else {
    error_log("WARNING: Could not verify database connection");
}

// === CONNECTION CLEANUP: Prevent "too many connections" errors ===
// Automatically close connection when script ends (critical for campaign workers)
register_shutdown_function(function() use ($conn_heavy, $isCampaignProcessHeavy) {
    if ($conn_heavy && $conn_heavy instanceof mysqli) {
        try {
            @$conn_heavy->close();
            if ($isCampaignProcessHeavy) {
                error_log("[DB_CAMPAIGN] Campaign connection closed successfully");
            }
        } catch (Exception $e) {
            // Ignore errors during shutdown
        }
    }
});

?>