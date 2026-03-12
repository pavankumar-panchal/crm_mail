<?php
/**
 * High-Performance SMTP Validation Cron Script
 * Optimized for processing crores (tens of millions) of emails
 * Features: Chunked processing, connection pooling, error recovery, progress tracking
 */

date_default_timezone_set('Asia/Kolkata');

if (php_sapi_name() !== 'cli') {
    die("CLI only\n");
}

// Set memory and execution limits for large-scale processing
ini_set('memory_limit', '512M');
ini_set('max_execution_time', '0');
set_time_limit(0);

// Enable garbage collection for memory efficiency
gc_enable();

require_once __DIR__ . '/../config/db.php';

// Verify database connection was established
if (!isset($conn) || !($conn instanceof mysqli)) {
    die("CRITICAL ERROR: Database connection failed. \$conn is not initialized.\n");
}
if ($conn->connect_error) {
    die("CRITICAL ERROR: Database connection failed: " . $conn->connect_error . "\n");
}

// ============================================================
// WORKER ID CONFIGURATION - EDIT THIS VALUE FOR EACH SERVER
// ============================================================
$CONFIGURED_WORKER_ID = 1; // ← EDIT THIS VALUE FOR EACH SERVER
// ============================================================

// Worker ID Configuration
if (!defined('WORKER_ID')) {
    if (isset($CONFIGURED_WORKER_ID) && is_numeric($CONFIGURED_WORKER_ID)) {
        define('WORKER_ID', intval($CONFIGURED_WORKER_ID));
    }
    elseif (isset($argv[1]) && is_numeric($argv[1])) {
        define('WORKER_ID', intval($argv[1]));
    } 
    elseif (getenv('WORKER_ID') !== false) {
        define('WORKER_ID', intval(getenv('WORKER_ID')));
    } 
    else {
        define('WORKER_ID', 1);
    }
}

// ============================================================
// ENHANCED CONFIGURATION FOR HIGH-SCALE PROCESSING
// ============================================================
if (!defined('MAX_CONCURRENT_USERS')) define('MAX_CONCURRENT_USERS', 3);
if (!defined('TOTAL_WORKERS_POOL')) define('TOTAL_WORKERS_POOL', 30);   // 30 parallel workers — stable for heavy SMTP loads
if (!defined('MIN_WORKERS_PER_USER')) define('MIN_WORKERS_PER_USER', 2);
// 30 min hard-kill: with large batches (100–2000 emails/worker) and per-email
// SMTP timeouts up to 45s, legitimate workers can run well beyond 10 min.
// Killing at 600s was the primary cause of "stuck" lists that never completed.
if (!defined('MAX_WORKER_RUNTIME')) define('MAX_WORKER_RUNTIME', 1800);

// Chunked processing configuration
if (!defined('CHUNK_SIZE')) define('CHUNK_SIZE', 100000); // 100K per DB chunk — fewer round-trips
if (!defined('MAX_MEMORY_THRESHOLD')) define('MAX_MEMORY_THRESHOLD', 400 * 1024 * 1024); // 400MB

// Logging configuration
if (!defined('LOG_DIR')) define('LOG_DIR', __DIR__ . '/../logs/');
if (!defined('ENABLE_DETAILED_LOGGING')) define('ENABLE_DETAILED_LOGGING', false);
if (!defined('PROGRESS_LOG_INTERVAL')) define('PROGRESS_LOG_INTERVAL', 1000); // Log every 1000 emails

// Worker batch sizing — larger batches per worker so 30 workers cover big lists
// efficiently. Each worker processes its slice sequentially; SMTP I/O is the
// bottleneck so fewer, bigger workers outperform many tiny workers that all
// fight for the same MX server connections simultaneously.
if (!defined('MIN_EMAILS_PER_WORKER')) define('MIN_EMAILS_PER_WORKER', 100);
if (!defined('OPTIMAL_EMAILS_PER_WORKER')) define('OPTIMAL_EMAILS_PER_WORKER', 500);
if (!defined('MAX_EMAILS_PER_WORKER')) define('MAX_EMAILS_PER_WORKER', 3000);

// Auto-detect PHP binary with fallbacks for different server environments
if (!defined('PHP_BINARY')) {
    $php_candidates = [
        '/usr/bin/php8.1',               // Standard PHP 8.1 (Server 1 primary)
        '/usr/local/bin/php8.1',         // Custom PHP 8.1
        '/opt/plesk/php/8.1/bin/php',    // Plesk PHP 8.1
        '/usr/bin/php8.2',               // Standard PHP 8.2
        '/usr/bin/php8.3',               // Standard PHP 8.3
        '/opt/plesk/php/8.3/bin/php',    // Plesk PHP 8.3
        '/usr/bin/php',                  // System default
        '/usr/local/bin/php',            // Custom install
        '/opt/lampp/bin/php'             // XAMPP/LAMPP
    ];
    
    $detected_php = null;
    foreach ($php_candidates as $candidate) {
        if (file_exists($candidate) && is_executable($candidate)) {
            $detected_php = $candidate;
            break;
        }
    }
    
    // Fallback to PHP_BINARY constant or system path
    if (!$detected_php) {
        if (defined('PHP_BINARY') && PHP_BINARY && file_exists(PHP_BINARY)) {
            $detected_php = PHP_BINARY;
        } else {
            $detected_php = 'php'; // Last resort - assume in PATH
        }
    }
    
    define('PHP_BINARY', $detected_php);
    echo "🔧 Detected PHP binary: " . PHP_BINARY . "\n";
    
    // Verify the PHP binary works
    if (PHP_BINARY !== 'php' && file_exists(PHP_BINARY)) {
        $test_output = @shell_exec(escapeshellarg(PHP_BINARY) . ' -v 2>&1');
        if ($test_output && strpos($test_output, 'PHP') !== false) {
            echo "✓ PHP binary verified and working\n";
        } else {
            echo "⚠️ WARNING: PHP binary may not be working correctly\n";
        }
    }
}

// Verify worker script exists
if (!defined('WORKER_SCRIPT')) define('WORKER_SCRIPT', __DIR__ . '/../worker/smtp_worker_parallel.php');
if (!file_exists(WORKER_SCRIPT)) {
    echo "❌ CRITICAL ERROR: Worker script not found at: " . WORKER_SCRIPT . "\n";
    echo "Please check the file path and permissions.\n";
    exit(1);
} else {
    echo "✓ Worker script found: " . WORKER_SCRIPT . "\n";
}

// Database configuration for high concurrency
if (!defined('DB_QUERY_TIMEOUT')) define('DB_QUERY_TIMEOUT', 30);
if (!defined('DB_MAX_RETRIES')) define('DB_MAX_RETRIES', 3);
if (!defined('DB_RETRY_DELAY_MS')) define('DB_RETRY_DELAY_MS', 100);

// SMTP tuning constants - optimized for faster processing
if (!defined('SIP_SMTP_SOCKET_TIMEOUT')) define('SIP_SMTP_SOCKET_TIMEOUT', 20);  // Increased for slow/private MX hosts
if (!defined('SIP_SMTP_MAX_MX')) define('SIP_SMTP_MAX_MX', 3);
if (!defined('SIP_SMTP_MAX_IPS_PER_MX')) define('SIP_SMTP_MAX_IPS_PER_MX', 2);
if (!defined('SIP_SMTP_CATCHALL_PROBES')) define('SIP_SMTP_CATCHALL_PROBES', 2);
if (!defined('SIP_SMTP_BACKOFF_CONNECT_MS')) define('SIP_SMTP_BACKOFF_CONNECT_MS', 80);
if (!defined('SIP_SMTP_RETRYABLE_CODES')) define('SIP_SMTP_RETRYABLE_CODES', serialize(['421','450','451','452','447','449'])); 
if (!defined('SIP_SMTP_DEFERRAL_DELAY_MIN')) define('SIP_SMTP_DEFERRAL_DELAY_MIN', 5);
if (!defined('SIP_MAX_TOTAL_SMTP_TIME')) define('SIP_MAX_TOTAL_SMTP_TIME', 45);   // Increased for private/corporate MX hosts needing more time
if (!defined('SIP_DISABLE_CATCHALL_DETECTION')) define('SIP_DISABLE_CATCHALL_DETECTION', true); // Disable catchall for speed

// ============================================================
// ENHANCED LOGGING SYSTEM - Buffered writes for performance
// ============================================================
$GLOBAL_LOG_FILE = null;
$USER_LOG_FILES = [];
$LOG_BUFFER = [];
$LOG_BUFFER_SIZE = 100;

function init_logging() {
    global $GLOBAL_LOG_FILE;
    
    if (!is_dir(LOG_DIR)) {
        mkdir(LOG_DIR, 0755, true);
    }
    
    $logFileName = 'smtp_validation_cron_' . date('Y-m-d') . '.log';
    $GLOBAL_LOG_FILE = LOG_DIR . $logFileName;
}

function flush_log_buffer() {
    global $LOG_BUFFER, $GLOBAL_LOG_FILE;
    // Always flush — log file is written regardless of ENABLE_DETAILED_LOGGING
    if (!empty($LOG_BUFFER) && $GLOBAL_LOG_FILE) {
        file_put_contents($GLOBAL_LOG_FILE, implode('', $LOG_BUFFER), FILE_APPEND | LOCK_EX);
        $LOG_BUFFER = [];
    }
}

function log_msg($msg, $userId = null) {
    global $GLOBAL_LOG_FILE, $USER_LOG_FILES, $LOG_BUFFER, $LOG_BUFFER_SIZE;

    $timestamp = date('Y-m-d H:i:s');
    $memUsage  = round(memory_get_usage() / 1024 / 1024, 2);
    $formattedMsg = "[$timestamp][MEM:{$memUsage}MB] $msg\n";

    echo $formattedMsg;

    // Always buffer to main log file
    if ($GLOBAL_LOG_FILE) {
        $LOG_BUFFER[] = $formattedMsg;
        if (count($LOG_BUFFER) >= $LOG_BUFFER_SIZE) {
            flush_log_buffer();
        }
    }

    // Always write to per-user log file
    if ($userId !== null) {
        if (!isset($USER_LOG_FILES[$userId])) {
            $userLogFile = LOG_DIR . 'user_' . $userId . '_' . date('Y-m-d') . '.log';
            $USER_LOG_FILES[$userId] = $userLogFile;
        }
        file_put_contents($USER_LOG_FILES[$userId], $formattedMsg, FILE_APPEND | LOCK_EX);
    }
}

function log_user($userId, $msg) {
    log_msg("[User $userId] $msg", $userId);
}

function log_worker_spawn($userId, $workerId, $msg) {
    log_msg("[User $userId | Worker $workerId] $msg", $userId);
}

function log_progress($current, $total, $label = 'Progress') {
    global $GLOBAL_LOG_FILE, $LOG_BUFFER, $LOG_BUFFER_SIZE;

    $percentage = $total > 0 ? round(($current / $total) * 100, 1) : 0;
    $width  = 40;
    $filled = (int) round($width * $percentage / 100);
    $empty  = $width - $filled;
    $bar    = str_repeat("\xe2\x96\x88", $filled) . str_repeat("\xe2\x96\x91", $empty);
    $line   = "\r  [{$bar}] {$percentage}% ({$current}/{$total}) {$label}     ";
    echo $line;
    if (ob_get_level() > 0) { @ob_flush(); }
    @flush();
    if ($current >= $total) { echo "\n"; }

    // Write plain-text version to log file (no \r)
    if ($GLOBAL_LOG_FILE) {
        $timestamp = date('Y-m-d H:i:s');
        $LOG_BUFFER[] = "[$timestamp] $label: $current/$total ({$percentage}%)\n";
        if (count($LOG_BUFFER) >= $LOG_BUFFER_SIZE) { flush_log_buffer(); }
    }
}

// ============================================================
// DATABASE HELPER FUNCTIONS - Enhanced with retry logic
// ============================================================
function db_query_with_retry($conn, $query, $maxRetries = DB_MAX_RETRIES) {
    $attempt = 0;
    while ($attempt < $maxRetries) {
        $result = $conn->query($query);
        
        if ($result !== false) {
            return $result;
        }
        
        // Check for recoverable errors
        $errno = $conn->errno;
        if ($errno == 1213 || $errno == 1205 || $errno == 2006 || $errno == 2013) {
            $attempt++;
            log_msg("DB query failed (attempt $attempt/$maxRetries): " . $conn->error);
            
            if ($attempt < $maxRetries) {
                usleep(DB_RETRY_DELAY_MS * 1000 * $attempt); // Exponential backoff
                
                // Reconnect if connection lost
                if ($errno == 2006 || $errno == 2013) {
                    @$conn->close();
                    global $servername, $username, $password, $dbname;
                    $conn = new mysqli($servername, $username, $password, $dbname);
                    if ($conn->connect_error) {
                        log_msg("DB reconnection failed: " . $conn->connect_error);
                        return false;
                    }
                }
            }
        } else {
            log_msg("DB query failed (non-recoverable): " . $conn->error);
            return false;
        }
    }
    
    return false;
}

function db_execute_stmt($stmt, $maxRetries = DB_MAX_RETRIES) {
    $attempt = 0;
    while ($attempt < $maxRetries) {
        if ($stmt->execute()) {
            return true;
        }
        
        $errno = $stmt->errno;
        if ($errno == 1213 || $errno == 1205) {
            $attempt++;
            usleep(DB_RETRY_DELAY_MS * 1000 * $attempt);
        } else {
            return false;
        }
    }
    return false;
}

// Memory management helper
function check_memory_usage() {
    $memUsage = memory_get_usage();
    if ($memUsage > MAX_MEMORY_THRESHOLD) {
        gc_collect_cycles();
        log_msg("Memory threshold reached. Garbage collection executed.");
    }
    return $memUsage;
}

// Signal handling for graceful shutdown (pcntl may not be loaded on all servers)
$SHUTDOWN_REQUESTED = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, function() use (&$SHUTDOWN_REQUESTED) {
        global $SHUTDOWN_REQUESTED;
        $SHUTDOWN_REQUESTED = true;
        log_msg("SIGTERM received. Graceful shutdown initiated...");
    });
    pcntl_signal(SIGINT, function() use (&$SHUTDOWN_REQUESTED) {
        global $SHUTDOWN_REQUESTED;
        $SHUTDOWN_REQUESTED = true;
        log_msg("SIGINT received. Graceful shutdown initiated...");
    });
} else {
    log_msg("INFO: pcntl extension not loaded - signal handling disabled (cron will run to completion).");
}

// Initialize logging system
init_logging();

// Lock to prevent concurrent runs
$lockFile = __DIR__ . '/../storage/cron.lock';
if (!is_dir(dirname($lockFile))) {
    mkdir(dirname($lockFile), 0755, true);
}
$lock = fopen($lockFile, 'c');
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    log_msg("Already running. Exit.");
    exit(0);
}

// Enhanced shutdown function with cleanup
register_shutdown_function(function() use (&$conn, $lock) {
    flush_log_buffer();
    
    if (isset($conn) && $conn instanceof mysqli) {
        @$conn->close();
    }
    if (is_resource($lock)) {
        @flock($lock, LOCK_UN);
        @fclose($lock);
    }
    
    // Final memory report
    $peakMemory = round(memory_get_peak_usage() / 1024 / 1024, 2);
    log_msg("Peak memory usage: {$peakMemory}MB");
});

log_msg("╔══════════════════════════════════════════════════════════╗");
log_msg("║      HIGH-PERFORMANCE SMTP VALIDATION CRON - START      ║");
log_msg("╚══════════════════════════════════════════════════════════╝");
log_msg("  Server WORKER_ID : " . WORKER_ID);
log_msg("  PHP Binary        : " . PHP_BINARY);
log_msg("  Log Directory     : " . LOG_DIR);
log_msg("  Max Users         : " . MAX_CONCURRENT_USERS . "  |  Workers Pool: " . TOTAL_WORKERS_POOL);
log_msg("  Chunk Size        : " . number_format(CHUNK_SIZE) . "  |  Memory Limit: 512MB");
log_msg("  Started at        : " . date('Y-m-d H:i:s'));

// ============================================================
// STEP 1: DETECT ACTIVE USERS (Optimized query)
// ============================================================
log_msg("Detecting active users with pending emails...");

// ============================================================
// PRE-STEP: CLAIM UNASSIGNED EMAILS (worker_id IS NULL or 0)
// Emails imported without a worker_id are never picked up by
// any cron instance → they stay pending forever.
// Each server claims its share using modulo on the email row ID
// so cron1 and cron2 don't race over the same rows.
// cron1 (WORKER_ID=1) claims IDs where id%2 = 0
// cron2 (WORKER_ID=2) claims IDs where id%2 = 1
// ============================================================
$claimResult = db_query_with_retry($conn, "
    UPDATE emails
    SET worker_id = " . WORKER_ID . "
    WHERE (worker_id IS NULL OR worker_id = 0)
      AND domain_processed = 0
      AND (id % 2) = " . (WORKER_ID - 1) . "
    LIMIT 200000
");
if ($claimResult) {
    $claimedCount = $conn->affected_rows;
    if ($claimedCount > 0) {
        log_msg("⚡ CLAIM: Assigned $claimedCount unassigned email(s) (worker_id NULL/0) → worker_id=" . WORKER_ID);
    } else {
        log_msg("✓ No unassigned emails to claim");
    }
} else {
    log_msg("WARNING: Failed to claim unassigned emails: " . $conn->error);
}

$activeUsersQuery = db_query_with_retry($conn, "
    SELECT 
        COALESCE(e.user_id, cl.user_id) as user_id,
        COUNT(*) as pending_count,
        MIN(e.id) as first_email_id
    FROM emails e
    LEFT JOIN csv_list cl ON e.csv_list_id = cl.id
    WHERE e.domain_processed = 0
      AND (e.csv_list_id IS NULL OR cl.status != 'completed')
      AND e.worker_id = " . WORKER_ID . "
    GROUP BY COALESCE(e.user_id, cl.user_id)
    HAVING user_id IS NOT NULL
    ORDER BY first_email_id ASC
    LIMIT " . MAX_CONCURRENT_USERS . "
");

if (!$activeUsersQuery) {
    log_msg("ERROR: Failed to detect active users: " . $conn->error);
    $conn->close();
    flock($lock, LOCK_UN);
    exit(1);
}

$activeUsers = [];
while ($row = $activeUsersQuery->fetch_assoc()) {
    $activeUsers[] = [
        'user_id' => intval($row['user_id']),
        'pending_count' => intval($row['pending_count'])
    ];
}
$activeUsersQuery->close();

$activeUserCount = count($activeUsers);

if ($activeUserCount === 0) {
    log_msg("No active users with pending emails. Exiting.");
    $conn->close();
    flock($lock, LOCK_UN);
    exit(0);
}

log_msg("Found $activeUserCount active user(s) with pending emails:");
foreach ($activeUsers as $user) {
    log_msg("  - User ID {$user['user_id']}: {$user['pending_count']} pending emails");
}

// ============================================================
// STEP 2: ALLOCATE WORKERS FAIRLY - Improved algorithm
// ============================================================
log_msg("Allocating workers among $activeUserCount active user(s)...");

$workersPerUser = [];
if ($activeUserCount === 1) {
    $workersPerUser[$activeUsers[0]['user_id']] = TOTAL_WORKERS_POOL;
    log_msg("Single user: allocating ALL " . TOTAL_WORKERS_POOL . " workers to User {$activeUsers[0]['user_id']}");
} else {
    // Weighted allocation based on pending count
    $totalPending = array_sum(array_column($activeUsers, 'pending_count'));
    $remainingWorkers = TOTAL_WORKERS_POOL;
    
    foreach ($activeUsers as $index => $user) {
        if ($index === count($activeUsers) - 1) {
            $workersPerUser[$user['user_id']] = max(MIN_WORKERS_PER_USER, $remainingWorkers);
        } else {
            $weight = $user['pending_count'] / $totalPending;
            $proportionalWorkers = max(
                MIN_WORKERS_PER_USER, 
                min($remainingWorkers - MIN_WORKERS_PER_USER, floor(TOTAL_WORKERS_POOL * $weight))
            );
            $workersPerUser[$user['user_id']] = $proportionalWorkers;
            $remainingWorkers -= $proportionalWorkers;
        }
        
        log_msg("User {$user['user_id']}: {$workersPerUser[$user['user_id']]} workers | {$user['pending_count']} emails");
    }
}

// ============================================================
// STEP 2.5: EFFICIENT BATCH RESULT AGGREGATION
// ============================================================
log_msg("Checking for previous batch results...");
$batchDirs = glob('/tmp/bulk_workers_*/');

if (!empty($batchDirs)) {
    log_msg("Found " . count($batchDirs) . " batch directories to process");
    
    foreach ($batchDirs as $workerDir) {
        if ($SHUTDOWN_REQUESTED) break;
        
        $batchId = basename($workerDir);
        $userIdFile = $workerDir . 'user_id.txt';
        $workerIdFile = $workerDir . 'worker_id.txt';
        
        $batchUserId = file_exists($userIdFile) ? intval(file_get_contents($userIdFile)) : 0;
        $batchWorkerId = file_exists($workerIdFile) ? intval(file_get_contents($workerIdFile)) : 0;
        
        // Clean up invalid batches
        if ($batchUserId === 0 && $batchWorkerId === 0) {
            cleanup_batch_dir($workerDir, $batchId, "invalid tracking data");
            continue;
        }
        
        // Skip batches from other workers
        if ($batchWorkerId > 0 && $batchWorkerId !== WORKER_ID) {
            continue;
        }

        // Clean up batches that are too old (abandoned workers from crashed/timed-out runs).
        // These will never complete, so re-examining them on every cron run wastes time.
        $batchMtime = @filemtime($workerDir);
        $batchAgeSec = time() - ($batchMtime ?: 0);
        $maxBatchAgeSec = 7200; // 2 hours
        if ($batchAgeSec > $maxBatchAgeSec) {
            // Apply any partial results that DO exist before deleting
            $partialFiles = glob($workerDir . 'worker_*.json');
            if (!empty($partialFiles)) {
                $partialValid = [];
                $partialInvalid = [];
                foreach ($partialFiles as $pf) {
                    $pd = json_decode(@file_get_contents($pf), true);
                    if ($pd) {
                        $partialValid   = array_merge($partialValid,   $pd['valid']   ?? []);
                        $partialInvalid = array_merge($partialInvalid, $pd['invalid'] ?? []);
                    }
                }
                update_csv_list_counts($conn, array_merge($partialValid, $partialInvalid));
            }
            cleanup_batch_dir($workerDir, $batchId, 'stale/abandoned (' . round($batchAgeSec / 60) . ' min old)');
            continue;
        }
        
        log_msg("Processing batch: $batchId (User: $batchUserId)");
        
        $resultFiles = glob($workerDir . 'worker_*.json');
        $expectedFile = $workerDir . 'worker_count.txt';
        $expectedWorkers = file_exists($expectedFile) ? intval(file_get_contents($expectedFile)) : 1;
        
        if (count($resultFiles) >= $expectedWorkers && count($resultFiles) > 0) {
            log_msg("Aggregating $batchId: " . count($resultFiles) . " worker results");
            
            $validEmails = [];
            $invalidEmails = [];
            $retryableEmails = [];
            
            // Process results in chunks to manage memory
            foreach ($resultFiles as $file) {
                $data = json_decode(file_get_contents($file), true);
                if ($data) {
                    $validEmails = array_merge($validEmails, $data['valid'] ?? []);
                    $invalidEmails = array_merge($invalidEmails, $data['invalid'] ?? []);
                    $retryableEmails = array_merge($retryableEmails, $data['retryable'] ?? []);
                }
                
                // Free memory periodically
                if (count($validEmails) % 10000 == 0) {
                    check_memory_usage();
                }
            }
            
            log_msg("Totals: " . count($validEmails) . " valid | " . 
                    count($invalidEmails) . " invalid | " . 
                    count($retryableEmails) . " retryable");
            
            // Batch update csv_list counts efficiently
            update_csv_list_counts($conn, array_merge($validEmails, $invalidEmails, $retryableEmails));
            
            // Cleanup batch directory
            cleanup_batch_dir($workerDir, $batchId);
        } else {
            log_msg("Batch $batchId incomplete: " . count($resultFiles) . "/$expectedWorkers workers");
        }
    }
}

function cleanup_batch_dir($workerDir, $batchId, $reason = "processed") {
    foreach (glob($workerDir . '*') as $file) {
        @unlink($file);
    }
    @rmdir($workerDir);
    log_msg("Cleaned up batch $batchId ($reason)");
}

function update_csv_list_counts($conn, $allEmails) {
    if (empty($allEmails)) return;
    
    log_msg("Updating csv_list counts for " . count($allEmails) . " emails...");
    
    // Group emails by csv_list_id in chunks
    $chunkSize = 1000;
    $chunks = array_chunk($allEmails, $chunkSize);
    $csvListIds = [];
    
    foreach ($chunks as $chunk) {
        $emailsPlaceholder = implode(',', array_fill(0, count($chunk), '?'));
        $stmt = $conn->prepare("
            SELECT DISTINCT csv_list_id 
            FROM emails 
            WHERE raw_emailid IN ($emailsPlaceholder)
            AND csv_list_id IS NOT NULL
        ");
        
        if ($stmt) {
            $types = str_repeat('s', count($chunk));
            $stmt->bind_param($types, ...$chunk);
            
            if (db_execute_stmt($stmt)) {
                $result = $stmt->get_result();
                while ($row = $result->fetch_assoc()) {
                    $csvListIds[] = intval($row['csv_list_id']);
                }
            }
            $stmt->close();
        }
    }
    
    $csvListIds = array_unique($csvListIds);
    
    // Recalculate counts for affected lists
    foreach ($csvListIds as $listId) {
        $stmt = $conn->prepare("
            SELECT 
                COUNT(*) as total_in_list,
                SUM(CASE WHEN domain_processed = 1 THEN 1 ELSE 0 END) as processed,
                SUM(CASE WHEN domain_status = 1 AND domain_processed = 1 THEN 1 ELSE 0 END) as valid,
                SUM(CASE WHEN domain_status = 0 AND domain_processed = 1 THEN 1 ELSE 0 END) as invalid
            FROM emails 
            WHERE csv_list_id = ?
        ");
        
        $stmt->bind_param('i', $listId);
        
        if (db_execute_stmt($stmt)) {
            $result = $stmt->get_result();
            $counts = $result->fetch_assoc();
            $stmt->close();
            
            // Update with calculated values
            // invalid_count = directly counted invalid rows (not a derived formula)
            $updateStmt = $conn->prepare("
                UPDATE csv_list 
                SET valid_count = ?, 
                    invalid_count = ?,
                    status = CASE WHEN ? >= ? AND ? > 0 THEN 'completed' ELSE status END
                WHERE id = ?
            ");
            
            $updateStmt->bind_param('iiiiii', 
                $counts['valid'],
                $counts['invalid'],
                $counts['processed'],
                $counts['total_in_list'],
                $counts['total_in_list'],
                $listId
            );
            
            db_execute_stmt($updateStmt);
            $updateStmt->close();
        }
    }
    
    log_msg("Updated " . count($csvListIds) . " csv_list records");
}

// ============================================================
// STEP 3: CHUNKED PROCESSING FOR EACH USER - Memory-efficient
// ============================================================
$allUserProcesses = [];

foreach ($activeUsers as $user) {
    if ($SHUTDOWN_REQUESTED) {
        log_msg("Shutdown requested. Stopping user processing.");
        break;
    }
    
    $userId = $user['user_id'];
    $allocatedWorkers = $workersPerUser[$userId];
    
    log_user($userId, "======= PROCESSING USER $userId (WORKER_ID=" . WORKER_ID . ") =======");
    log_user($userId, "Allocated workers: $allocatedWorkers | Pending emails: {$user['pending_count']}");
    
    // Get total count first (no data loading)
    $countQuery = db_query_with_retry($conn, "
        SELECT COUNT(*) as total
        FROM emails e
        LEFT JOIN csv_list cl ON e.csv_list_id = cl.id
        WHERE e.domain_processed = 0 
          AND (e.csv_list_id IS NULL OR cl.status != 'completed')
          AND e.worker_id = " . WORKER_ID . "
          AND COALESCE(e.user_id, cl.user_id) = $userId
    ");
    
    if (!$countQuery) {
        log_user($userId, "ERROR: Failed to count emails: " . $conn->error);
        continue;
    }
    
    $totalRow = $countQuery->fetch_assoc();
    $totalEmails = intval($totalRow['total']);
    $countQuery->close();
    
    if ($totalEmails === 0) {
        log_user($userId, "No emails to process. Skipping.");
        continue;
    }
    
    log_user($userId, "Total emails: $totalEmails (will process in chunks of " . CHUNK_SIZE . ")");
    
    // Mark csv_lists as 'running'
    $listIdsQuery = db_query_with_retry($conn, "
        SELECT DISTINCT e.csv_list_id 
        FROM emails e
        LEFT JOIN csv_list cl ON e.csv_list_id = cl.id
        WHERE e.worker_id = " . WORKER_ID . "
          AND e.domain_processed = 0 
          AND cl.status != 'completed'
          AND COALESCE(e.user_id, cl.user_id) = $userId
          AND e.csv_list_id IS NOT NULL
    ");
    
    $listIds = [];
    if ($listIdsQuery) {
        while ($row = $listIdsQuery->fetch_assoc()) {
            if ($row['csv_list_id']) {
                $listIds[] = intval($row['csv_list_id']);
            }
        }
        $listIdsQuery->close();
    }
    
    if (!empty($listIds)) {
        $listIdsStr = implode(',', $listIds);
        db_query_with_retry($conn, "
            UPDATE csv_list 
            SET status = 'running'
            WHERE id IN ($listIdsStr) AND status != 'completed'
        ");
        log_user($userId, "Marked " . count($listIds) . " csv_list(s) as 'running'");
    }
    
    // Generate unique batch ID
    $batchProcessId = md5(uniqid("user_{$userId}_batch_", true));
    $workerDir = '/tmp/bulk_workers_' . $batchProcessId . '/';
    
    if (!is_dir($workerDir)) {
        mkdir($workerDir, 0755, true);
    }
    
    file_put_contents($workerDir . 'user_id.txt', $userId);
    file_put_contents($workerDir . 'worker_id.txt', WORKER_ID);
    
    // CHUNKED PROCESSING: Stream emails in chunks instead of loading all at once
    $emailFile = $workerDir . 'emails.txt';
    $emailFileHandle = fopen($emailFile, 'w');
    
    $offset = 0;
    $processedCount = 0;
    $chunkNumber = 1;
    
    log_user($userId, "Starting chunked email retrieval...");
    
    while ($offset < $totalEmails) {
        if ($SHUTDOWN_REQUESTED) {
            log_msg("Shutdown requested during chunk processing.");
            break;
        }
        
        $chunkSize = min(CHUNK_SIZE, $totalEmails - $offset);
        
        // Fetch chunk with LIMIT/OFFSET
        $stmt = $conn->prepare("
            SELECT e.raw_emailid 
            FROM emails e
            LEFT JOIN csv_list cl ON e.csv_list_id = cl.id
            WHERE e.domain_processed = 0 
              AND (e.csv_list_id IS NULL OR cl.status != 'completed')
              AND e.worker_id = ?
              AND COALESCE(e.user_id, cl.user_id) = ?
            ORDER BY e.id ASC
            LIMIT ? OFFSET ?
        ");
        
        $workerId = WORKER_ID;
        $stmt->bind_param('iiii', $workerId, $userId, $chunkSize, $offset);
        
        if (!db_execute_stmt($stmt)) {
            log_user($userId, "ERROR: Failed to fetch chunk at offset $offset");
            $stmt->close();
            break;
        }
        
        $result = $stmt->get_result();
        $chunkCount = 0;
        
        while ($row = $result->fetch_assoc()) {
            fwrite($emailFileHandle, $row['raw_emailid'] . "\n");
            $chunkCount++;
        }
        
        $stmt->close();
        $processedCount += $chunkCount;
        
        if ($chunkCount % PROGRESS_LOG_INTERVAL == 0 || $offset + $chunkSize >= $totalEmails) {
            log_progress($processedCount, $totalEmails, "User $userId email retrieval");
            check_memory_usage();
        }
        
        $offset += $chunkSize;
        $chunkNumber++;
        
        // Force garbage collection periodically
        if ($chunkNumber % 10 == 0) {
            gc_collect_cycles();
        }
    }
    
    fclose($emailFileHandle);
    
    if ($SHUTDOWN_REQUESTED) {
        continue;
    }
    
    log_user($userId, "Retrieved all $processedCount emails using chunked approach");
    
    // Calculate optimal workers for this user's workload
    $numWorkers = calculate_optimal_workers($totalEmails, $allocatedWorkers);
    $emailsPerWorker = ceil($totalEmails / $numWorkers);
    
    log_user($userId, "Spawning $numWorkers workers (~$emailsPerWorker emails/worker)");
    
    $userProcesses   = spawn_workers($userId, $numWorkers, $batchProcessId, $totalEmails);
    $actualWorkers   = count($userProcesses); // may be less than $numWorkers after empty-slice trim

    // worker_count.txt MUST match the number of JSON result files the workers will write;
    // using $actualWorkers prevents the aggregation loop from waiting for files that never arrive.
    file_put_contents($workerDir . 'worker_count.txt', $actualWorkers);
    
    $allUserProcesses[$userId] = [
        'processes'  => $userProcesses,
        'batch_id'   => $batchProcessId,
        'worker_dir' => $workerDir,
        'num_workers' => $actualWorkers,
        'email_count' => $totalEmails
    ];
    
    log_user($userId, "All $actualWorkers workers spawned (requested $numWorkers, trimmed empty-slice workers)");
}

// ============================================================
// HELPER FUNCTIONS FOR WORKER MANAGEMENT
// ============================================================
function calculate_optimal_workers($totalEmails, $maxWorkers) {
    // With 30 workers and large batches we want bigger slices per worker so
    // workers stay busy for their full runtime instead of finishing in seconds
    // and then sitting idle.  SMTP is I/O bound so 30 steady workers beat
    // 50 workers that each finish in <1 min and leave tail stragglers.
    if ($totalEmails <= 60) {
        // Tiny tail — 1 email per worker so every email runs concurrently
        $minPerWorker = 1;
    } elseif ($totalEmails <= 1500) {
        // Medium batch — 30 per worker keeps all 30 workers occupied  
        $minPerWorker = 30;
    } else {
        // Large batch — use configured MIN_EMAILS_PER_WORKER (default 100)
        $minPerWorker = max(MIN_EMAILS_PER_WORKER, 1);
    }
    $ideal = (int) ceil($totalEmails / $minPerWorker);
    // Never exceed the pool size or the email count itself
    return max(1, min($ideal, $maxWorkers, $totalEmails));
}

function spawn_workers($userId, $numWorkers, $batchProcessId, $totalEmails) {
    $userProcesses = [];

    // Recalculate actual workers to avoid spawning empty-slice workers.
    // e.g. 87 emails / 50 max workers → emailsPerWorker=2 → actualWorkers=44,
    // so we never spawn workers 45-50 whose startIndex would exceed totalEmails.
    $emailsPerWorker = max(1, (int)ceil($totalEmails / $numWorkers));
    $numWorkers      = (int)ceil($totalEmails / $emailsPerWorker); // trim to non-empty workers
    
    for ($i = 1; $i <= $numWorkers; $i++) {
        $startIndex = ($i - 1) * $emailsPerWorker;
        $endIndex   = min($i * $emailsPerWorker, $totalEmails);

        // Safety: skip workers whose slice is already empty (shouldn't happen after the
        // trim above, but guards against off-by-one edge cases).
        if ($startIndex >= $totalEmails) {
            break;
        }
        
        // NOTE: Do NOT append '> /dev/null 2>&1 &' to the command.
        // Using shell '&' makes proc_open monitor the shell wrapper (which exits
        // immediately) instead of the actual PHP worker process, causing the
        // monitoring loop to declare workers "completed" in ~2 seconds before
        // any emails have been validated.  proc_open already starts the process
        // asynchronously — let it track the real PHP child process.
        $cmd = sprintf(
            '%s %s %d %s %d %d %d %d',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(WORKER_SCRIPT),
            $i,
            escapeshellarg($batchProcessId),
            $startIndex,
            $endIndex,
            $userId,
            WORKER_ID
        );
        
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w']
        ];
        
        $process = @proc_open($cmd, $descriptors, $pipes);
        
        if (is_resource($process)) {
            fclose($pipes[0]);
            
            $userProcesses[] = [
                'process' => $process,
                'pipes' => $pipes,
                'worker_id' => $i,
                'start_index' => $startIndex,
                'end_index' => $endIndex,
                'user_id' => $userId,
                'start_time' => time()
            ];
            
            log_worker_spawn($userId, $i, "✓ Spawned (emails $startIndex-$endIndex)");
        } else {
            log_worker_spawn($userId, $i, "❌ ERROR: Failed to spawn worker - proc_open failed");
            log_worker_spawn($userId, $i, "Command attempted: $cmd");
            log_worker_spawn($userId, $i, "PHP Binary: " . PHP_BINARY . " (exists: " . (file_exists(PHP_BINARY) ? 'YES' : 'NO') . ")");
            log_worker_spawn($userId, $i, "Worker Script: " . WORKER_SCRIPT . " (exists: " . (file_exists(WORKER_SCRIPT) ? 'YES' : 'NO') . ")");
        }
    }
    
    return $userProcesses;
}

// ============================================================
// STEP 4: ADVANCED WORKER MONITORING WITH HEALTH CHECKS
// ============================================================
log_msg("Monitoring all user workers with health checks...");
$maxWaitTime = 7200; // 2 hours — large batches can take a long time; the
                      // rescue query at the end resets any still-running lists
                      // back to 'pending' for the next cron cycle if needed.
$startTime = time();
$allCompleted = false;
$lastProgressLog = time();
$progressLogInterval = 30; // Log progress every 30 seconds

// ---- Progress-bar helpers for the monitoring loop ----

/**
 * Sum the progress numbers written by each worker into its progress file.
 * Also reads completed worker JSON files for valid/invalid counts.
 */
function read_worker_progress_total(array &$allUserProcesses): array {
    $done    = 0;
    $total   = 0;
    $valid   = 0;
    $invalid = 0;
    foreach ($allUserProcesses as $userInfo) {
        $total += (int) $userInfo['email_count'];
        for ($w = 1; $w <= $userInfo['num_workers']; $w++) {
            // Progress file (updated every 10 emails by worker)
            $pFile = $userInfo['worker_dir'] . "worker_{$w}_progress.txt";
            if (file_exists($pFile)) {
                $parts = explode('/', trim(@file_get_contents($pFile)));
                $done += (int) ($parts[0] ?? 0);
            }
            // JSON result file (written when worker finishes)
            $jFile = $userInfo['worker_dir'] . "worker_{$w}.json";
            if (file_exists($jFile)) {
                $jData = @json_decode(@file_get_contents($jFile), true);
                if ($jData) {
                    $valid   += (int) ($jData['counts']['valid']   ?? 0);
                    $invalid += (int) ($jData['counts']['invalid'] ?? 0);
                }
            }
        }
    }
    return ['done' => $done, 'total' => $total, 'valid' => $valid, 'invalid' => $invalid];
}

/**
 * Render the master progress bar on the current terminal line (uses \r).
 */
function render_master_progress_bar(int $done, int $total, int $elapsed, int $valid = 0, int $invalid = 0): void {
    $width  = 45;
    $pct    = $total > 0 ? $done / $total : 0;
    $filled = (int) round($width * $pct);
    $empty  = $width - $filled;
    $bar    = str_repeat("\xe2\x96\x88", $filled) . str_repeat("\xe2\x96\x91", $empty);
    $pctStr = number_format($pct * 100, 1);
    $rate   = ($elapsed > 0 && $done > 0) ? number_format((int) round($done / $elapsed)) : '0';
    $etaStr = '';
    if ($pct > 0.001 && $pct < 0.999 && $elapsed > 0) {
        $etaSec = (int) round($elapsed / $pct * (1 - $pct));
        $etaStr = '  ETA ' . gmdate('H:i:s', $etaSec);
    } elseif ($pct >= 0.999) {
        $etaStr = '  Done';
    }
    $elapsed_str = gmdate('H:i:s', $elapsed);
    $line = "\r  [SRV-" . WORKER_ID . "] [{$bar}] {$pctStr}% ({$done}/{$total})  V:{$valid} I:{$invalid}  {$rate}/s  +{$elapsed_str}{$etaStr}  ";
    echo $line;
    if (ob_get_level() > 0) { @ob_flush(); }
    @flush();
}

$progressBarActive = false; // true when the last output is a \r progress bar line

while ((time() - $startTime) < $maxWaitTime) {
    if ($SHUTDOWN_REQUESTED) {
        log_msg("Shutdown requested. Terminating workers...");
        terminate_all_workers($allUserProcesses);
        break;
    }
    
    $totalCompleted = 0;
    $totalWorkers = 0;
    $statusSummary = [];
    
    foreach ($allUserProcesses as $userId => $userInfo) {
        $completed = 0;
        $running = 0;
        $failed = 0;
        
        foreach ($userInfo['processes'] as &$worker) {
            // Skip workers already hard-killed in a previous loop iteration.
            // proc_get_status() can still return running=true until the kernel
            // fully reaps the child, so without this flag the loop would
            // re-fire the "Running for Xs (may be stuck)" warning every second
            // and never advance $failed, keeping the cron stuck forever.
            if (!empty($worker['killed'])) {
                $failed++;
                continue;
            }

            $status = proc_get_status($worker['process']);
            
            if (!$status['running']) {
                $exitCode = $status['exitcode'];

                // PHP 8.1 strict mysqli mode can cause exit(255) even when the
                // worker completed its work and wrote results. Accept 255 as
                // successful if the worker result file exists.
                $resultFile = isset($userInfo['worker_dir'])
                    ? $userInfo['worker_dir'] . 'worker_' . $worker['worker_id'] . '.json'
                    : '';
                $workerWroteResults = $resultFile && file_exists($resultFile);

                if ($exitCode === 0 || $exitCode === -1 || ($exitCode === 255 && $workerWroteResults)) {
                    if ($exitCode === 255) {
                        log_worker_spawn($userId, $worker['worker_id'], "WARNING: Exited 255 but result file found — treating as completed");
                    }
                    $completed++;
                } else {
                    $failed++;
                    log_worker_spawn($userId, $worker['worker_id'], "FAILED with exit code $exitCode");
                }
            } else {
                $runTime = time() - $worker['start_time'];

                if ($runTime > MAX_WORKER_RUNTIME) {
                    // Hard kill: worker has exceeded the absolute runtime ceiling.
                    // Kill the OS process (and any children) so it cannot block
                    // the monitoring loop indefinitely.
                    $pid = $status['pid'] ?? 0;
                    log_worker_spawn($userId, $worker['worker_id'], "KILLING stuck worker (ran {$runTime}s > " . MAX_WORKER_RUNTIME . "s limit) PID={$pid}");
                    if ($pid > 0) {
                        @posix_kill($pid, 9); // SIGKILL the worker process
                        // Also kill the entire process group in case PHP spawned children
                        @shell_exec('kill -9 -' . intval($pid) . ' 2>/dev/null');
                    }
                    @proc_terminate($worker['process'], 9);
                    // Close the proc handle immediately so the OS can fully
                    // reap the child process.  Without this, proc_get_status()
                    // may keep returning running=true on the next iteration,
                    // causing infinite "stuck" warnings and blocking completion.
                    @proc_close($worker['process']);
                    $worker['killed'] = true;
                    $failed++;
                } else {
                    $running++;
                    if ($runTime > 900) { // 15 minutes — warning only (workers can legitimately run ~30 min with large batches)
                        log_worker_spawn($userId, $worker['worker_id'], "WARNING: Running for {$runTime}s (may be stuck)");
                    }
                }
            }
            $totalWorkers++;
        }
        
        $statusSummary[$userId] = [
            'completed' => $completed,
            'running' => $running,
            'failed' => $failed,
            'total' => count($userInfo['processes'])
        ];
        
        if ($completed + $failed >= count($userInfo['processes'])) {
            $totalCompleted++;
        }
    }
    
    // Log progress periodically (every 30 s)
    if (time() - $lastProgressLog >= $progressLogInterval) {
        if ($progressBarActive) { echo "\n"; $progressBarActive = false; }
        $pgr  = read_worker_progress_total($allUserProcesses);
        $pct  = $pgr['total'] > 0 ? round($pgr['done'] / $pgr['total'] * 100, 1) : 0;
        $rate = ((time() - $startTime) > 0 && $pgr['done'] > 0)
                ? number_format((int) round($pgr['done'] / (time() - $startTime))) : '0';
        log_msg("──── PROGRESS  {$pgr['done']}/{$pgr['total']} ({$pct}%)  V:{$pgr['valid']} I:{$pgr['invalid']}  {$rate}/s  ────");
        log_msg("     Workers: {$totalCompleted}/" . count($allUserProcesses) . " users completed");
        foreach ($statusSummary as $uid => $stats) {
            $icon = $stats['running'] > 0 ? '⏳' : ($stats['failed'] > 0 ? '❌' : '✓');
            log_msg("     {$icon} User {$uid}: {$stats['completed']}/{$stats['total']} workers done | {$stats['running']} running | {$stats['failed']} failed");
        }
        $lastProgressLog = time();
    }

    if ($totalCompleted >= count($allUserProcesses)) {
        $allCompleted = true;
        $elapsed = time() - $startTime;
        if ($progressBarActive) { echo "\n"; $progressBarActive = false; }
        $pgr = read_worker_progress_total($allUserProcesses);
        $rate = $elapsed > 0 && $pgr['done'] > 0 ? number_format((int) round($pgr['done'] / $elapsed)) : '0';
        log_msg("✅ All workers completed in {$elapsed}s  |  V:{$pgr['valid']} I:{$pgr['invalid']}  |  avg {$rate} emails/sec");
        break;
    }

    // Render master progress bar (overwrites current terminal line)
    $pgr = read_worker_progress_total($allUserProcesses);
    if ($pgr['total'] > 0) {
        render_master_progress_bar($pgr['done'], $pgr['total'], time() - $startTime, $pgr['valid'], $pgr['invalid']);
        $progressBarActive = true;
    }

    sleep(1); // Check every 1 second — tighter poll loop for faster completion detection
}

// End progress-bar line after the monitoring loop
if ($progressBarActive) { echo "\n"; $progressBarActive = false; }

if (!$allCompleted) {
    log_msg("WARNING: Timeout after " . (time() - $startTime) . "s. Some workers may still be running.");
    terminate_all_workers($allUserProcesses);
}

function terminate_all_workers(&$allUserProcesses) {
    log_msg("Terminating all running workers...");
    // Use integer 15 (SIGTERM) directly — SIGTERM constant requires pcntl extension
    $sigterm = defined('SIGTERM') ? SIGTERM : 15;
    foreach ($allUserProcesses as $userId => $userInfo) {
        foreach ($userInfo['processes'] as $worker) {
            $status = proc_get_status($worker['process']);
            if ($status['running']) {
                proc_terminate($worker['process'], $sigterm);
                log_worker_spawn($userId, $worker['worker_id'], "Terminated");
            }
        }
    }
}

// ============================================================
// STEP 5: EFFICIENT OUTPUT COLLECTION AND CLEANUP
// ============================================================
log_msg("Collecting worker output...");

foreach ($allUserProcesses as $userId => $userInfo) {
    log_user($userId, "--- Finalizing results for User $userId ---");
    
    $outputSummary = ['success' => 0, 'errors' => 0];
    
    foreach ($userInfo['processes'] as $worker) {
        // Read output with timeout protection
        stream_set_blocking($worker['pipes'][1], false);
        stream_set_blocking($worker['pipes'][2], false);
        
        $stdout = stream_get_contents($worker['pipes'][1]);
        $stderr = stream_get_contents($worker['pipes'][2]);
        
        if ($stdout && ENABLE_DETAILED_LOGGING) {
            log_user($userId, "Worker {$worker['worker_id']} output: " . substr($stdout, 0, 200));
            $outputSummary['success']++;
        }
        
        if ($stderr) {
            log_user($userId, "Worker {$worker['worker_id']} error: " . substr($stderr, 0, 200));
            $outputSummary['errors']++;
        }
        
        @fclose($worker['pipes'][1]);
        @fclose($worker['pipes'][2]);
        @proc_close($worker['process']);
    }
    
    log_user($userId, "Workers completed: {$outputSummary['success']} success, {$outputSummary['errors']} with errors");
}

// ============================================================
// STEP 6: OPTIMIZED CSV_LIST COMPLETION CHECK WITH BATCH UPDATES
// ============================================================
log_msg("Updating csv_list status and counts...");

// Single optimized query to update all completed lists.
// IMPORTANT: do NOT filter by worker_id here.  A csv_list has emails split
// between Server 1 (worker_id=1) and Server 2 (worker_id=2).  We must count
// ALL emails in the list (across both servers) to decide whether processing
// is truly complete.  Filtering by worker_id makes each server think its
// half is "the whole list" and prematurely marks lists as 'completed' while
// the other server still has thousands of unprocessed emails.
$updateQuery = "
    UPDATE csv_list cl
    INNER JOIN (
        SELECT 
            csv_list_id,
            COUNT(*) as total_db,
            SUM(CASE WHEN domain_status = 1 AND domain_processed = 1 THEN 1 ELSE 0 END) as valid_db,
            SUM(CASE WHEN domain_status = 0 AND domain_processed = 1 THEN 1 ELSE 0 END) as invalid_db,
            SUM(CASE WHEN domain_processed = 1 THEN 1 ELSE 0 END) as processed_db
        FROM emails
        WHERE csv_list_id IS NOT NULL
        GROUP BY csv_list_id
    ) e ON cl.id = e.csv_list_id
    SET 
        cl.status = CASE 
            WHEN e.processed_db >= e.total_db AND e.total_db > 0 THEN 'completed'
            ELSE cl.status
        END,
        cl.valid_count   = e.valid_db,
        cl.invalid_count = e.invalid_db
    WHERE cl.status IN ('running', 'pending')
";

$result = db_query_with_retry($conn, $updateQuery);

if ($result) {
    $affectedRows = $conn->affected_rows;
    if ($affectedRows > 0) {
        log_msg("✓ Updated $affectedRows csv_list record(s)");
    }
    
    // Count newly completed lists
    $completedQuery = db_query_with_retry($conn, "
        SELECT COUNT(*) as completed_count
        FROM csv_list
        WHERE status = 'completed'
    ");
    
    if ($completedQuery) {
        $row = $completedQuery->fetch_assoc();
        $newlyCompleted = $row['completed_count'];
        if ($newlyCompleted > 0) {
            log_msg("✓ $newlyCompleted csv_list(s) marked as COMPLETED");
        }
        $completedQuery->close();
    }
} else {
    log_msg("ERROR: Failed to update csv_list: " . $conn->error);
}

// ============================================================
// STEP 6b: RESCUE — reset any csv_list still 'running' that has
// unprocessed emails back to 'pending' so the NEXT cron cycle
// retries them.  This prevents lists from getting stuck in a
// permanent 'running' state when a worker exits before finishing.
// ============================================================
$rescueQuery = "
    UPDATE csv_list
    SET status = 'pending'
    WHERE status = 'running'
      AND id IN (
          SELECT DISTINCT csv_list_id
          FROM emails
          WHERE domain_processed = 0
            AND csv_list_id IS NOT NULL
            AND worker_id = " . WORKER_ID . "
      )
";
$rescueResult = db_query_with_retry($conn, $rescueQuery);
if ($rescueResult && $conn->affected_rows > 0) {
    log_msg("⚠ RESCUE: Reset " . $conn->affected_rows . " csv_list(s) from 'running' → 'pending' (still have unprocessed emails — will retry next cycle)");
} else {
    log_msg("✓ No csv_lists needed rescue reset");
}

// Final statistics
log_msg("╔══════════════════════════════════════════════════════════╗");
log_msg("║                PROCESSING COMPLETE                      ║");
log_msg("╚══════════════════════════════════════════════════════════╝");

$totalEmailsProcessed = 0;
$totalWorkersUsed = 0;

foreach ($allUserProcesses as $userId => $userInfo) {
    $totalEmailsProcessed += $userInfo['email_count'];
    $totalWorkersUsed += $userInfo['num_workers'];
    log_msg("  ✓ User $userId: " . number_format($userInfo['email_count']) . " emails  |  {$userInfo['num_workers']} workers");
}

$totalElapsed    = time() - $startTime;
$emailsPerSecond = $totalElapsed > 0 ? number_format((int) round($totalEmailsProcessed / $totalElapsed)) : '0';

log_msg("  Total emails : " . number_format($totalEmailsProcessed));
log_msg("  Total workers: $totalWorkersUsed");
log_msg("  Total time   : " . gmdate('H:i:s', $totalElapsed) . " ({$totalElapsed}s)");
log_msg("  Avg speed    : {$emailsPerSecond} emails/sec");
log_msg("  Log files    : " . LOG_DIR);

// Flush any remaining log buffer
flush_log_buffer();

// Close database connection
$conn->close();
flock($lock, LOCK_UN);

log_msg("╔══════════════════════════════════════════════════════════╗");
log_msg("║      HIGH-PERFORMANCE SMTP VALIDATION CRON - END        ║");
log_msg("╚══════════════════════════════════════════════════════════╝");
exit(0);                                        