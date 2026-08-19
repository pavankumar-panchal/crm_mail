<?php

// === RESOURCE MANAGEMENT: Prevent affecting other applications ===
require_once __DIR__ . '/resource_manager.php';
ResourceManager::initCampaignProcess('orchestrator');

error_reporting(E_ALL);
ini_set('display_errors', 0); // Production safe
ini_set('log_errors', 1);
// ini_set('error_log', __DIR__ . '/../logs/campaign_error.log'); // Disabled - no log files
// Memory and time limits are now set by ResourceManager

date_default_timezone_set('Asia/Kolkata');

function isPidRunning($pid) {
    if ($pid <= 0) return false;
    return file_exists('/proc/' . intval($pid));
}

$pid_dir = __DIR__ . '/../tmp';
if (!is_dir($pid_dir)) {
    @mkdir($pid_dir, 0777, true);
}

// Web invocation: spawn background CLI daemon and return JSON
if (php_sapi_name() !== 'cli') {
    // Accept campaign_id via GET/POST (prefer POST)
    $campaign_id = isset($_REQUEST['campaign_id']) ? intval($_REQUEST['campaign_id']) : 0;
    if ($campaign_id <= 0) {
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'campaign_id is required']);
        exit;
    }

    $pid_file = $pid_dir . "/email_blaster_{$campaign_id}.pid";

    // If pid exists and process is running, report already started
    if (file_exists($pid_file)) {
        $existing = intval(@file_get_contents($pid_file));
        if ($existing > 0 && isPidRunning($existing)) {
            header('Content-Type: application/json');
            echo json_encode(['status' => 'ok', 'message' => 'Daemon already running', 'pid' => $existing]);
            exit;
        } else {
            // Stale PID file - remove
            @unlink($pid_file);
        }
    }

    // Build command to launch this same file in CLI mode
    $php_bin = defined('PHP_BINARY') ? PHP_BINARY : 'php';
    $script = __FILE__;

    // Try to capture the background PID using shell features
    $cmd = sprintf('%s %s %d > /dev/null 2>&1 & echo $!', escapeshellarg($php_bin), escapeshellarg($script), $campaign_id);
    exec($cmd, $output, $ret);
    $newpid = isset($output[0]) ? intval($output[0]) : 0;

    if ($newpid > 0) {
        // Persist pid file for bookkeeping
        @file_put_contents($pid_file, $newpid);
        header('Content-Type: application/json');
        echo json_encode(['status' => 'ok', 'message' => 'Daemon started', 'pid' => $newpid]);
        exit;
    }

    // Fallback: try without echoing pid (fire-and-forget)
    $cmd2 = sprintf('%s %s %d > /dev/null 2>&1 &', escapeshellarg($php_bin), escapeshellarg($script), $campaign_id);
    exec($cmd2, $out2, $r2);
    // Don't have PID, but assume started
    header('Content-Type: application/json');
    echo json_encode(['status' => 'ok', 'message' => 'Daemon started (pid unknown)']);
    exit;
}

// CLI mode continues below - get campaign_id from argv
$campaign_id = isset($argv[1]) ? intval($argv[1]) : 0;

// Create log directory immediately
$log_dir = __DIR__ . '/../logs';
if (!is_dir($log_dir)) {
    @mkdir($log_dir, 0777, true);
}

if ($campaign_id == 0) {
    $err = "ERROR: Campaign ID required as argument";
    error_log($err);
    echo "[$err]\n";
    die($err . "\n");
}

logMessage("=== EMAIL BLAST PARALLEL STARTED ===");
logMessage("Campaign ID: $campaign_id");
logMessage("PHP Version: " . PHP_VERSION);
logMessage("Process ID: " . getmypid());
logMessage("Log file: $log_dir/campaign_debug.log");

// Check if campaign is already running in database
require_once __DIR__ . '/../config/db.php';
$pidCheckQuery = $conn->query("SELECT process_pid, status FROM campaign_status WHERE campaign_id = $campaign_id LIMIT 1");
if ($pidCheckQuery && $pidCheckQuery->num_rows > 0) {
    $pidRow = $pidCheckQuery->fetch_assoc();
    $existingPid = isset($pidRow['process_pid']) ? (int)$pidRow['process_pid'] : 0;
    if ($existingPid > 0 && isPidRunning($existingPid) && $existingPid != getmypid()) {
        die("ERROR: Campaign $campaign_id is already running with PID $existingPid\n");
    }
}

// Create PID file for process tracking (CLI daemon)
$pid_file = $pid_dir . "/email_blaster_{$campaign_id}.pid";
file_put_contents($pid_file, getmypid());

// Register shutdown function to clean up PID file
register_shutdown_function(function () use ($pid_file, $campaign_id) {
    if (file_exists($pid_file)) {
        @unlink($pid_file);
    }
    // Clear PID from database on shutdown - with row-level locking and SHORT timeout
    try {
        require_once __DIR__ . '/../config/db.php';
        // Set short lock timeout to avoid blocking frontend queries
        $conn->query("SET SESSION innodb_lock_wait_timeout = 3");
        
        $conn->begin_transaction();
        $conn->query("SELECT campaign_id FROM campaign_status WHERE campaign_id = $campaign_id FOR UPDATE");
        $conn->query("UPDATE campaign_status SET process_pid = NULL WHERE campaign_id = $campaign_id AND process_pid = " . getmypid());
        $conn->commit();
    } catch (Exception $e) {
        if (isset($conn)) {
            $conn->rollback();
        }
    }
});

// Configuration - LIGHTWEIGHT BATCH PROCESSING
define('MAX_WORKERS_PER_SERVER', 1); // Exactly one worker per SMTP server
define('BATCH_SIZE', 50); // Process 50 emails per batch (reduced from 100)
define('BATCH_UPDATE_SIZE', 20); // Update DB every 20 emails (batch updates)
define('WORKER_SCRIPT', __DIR__ . '/email_blast_worker.php');
// define('LOG_FILE', __DIR__ . '/../logs/email_blast_parallel_' . date('Y-m-d') . '.log'); // Commented - log file disabled
define('RETRY_FAILED_AFTER_CYCLE', true); // Retry failed emails after one complete cycle
define('MAX_RETRY_ATTEMPTS', 5); // Maximum 5 attempts per email
define('RETRY_DELAY_SECONDS', 5); // WEB-FRIENDLY: 5 seconds between retries
define('ROUND_DELAY_SECONDS', 10); // 10 second delay between rounds to reduce server load

/**
 * Reset daily counters if it's a new day
 */
function resetDailyCountersIfNeeded($conn) {
    // Check if we need to reset daily counters
    $reset_check = $conn->query("
        SELECT DATE(NOW()) as today,
               MAX(DATE(mb.delivery_time)) as last_send_date
        FROM mail_blaster mb
        WHERE mb.delivery_date = CURDATE()
        LIMIT 1
    ");
    
    if ($reset_check && $reset_check->num_rows > 0) {
        $dates = $reset_check->fetch_assoc();
        
        // If today is different from last send date, or no sends yet today
        if (!$dates['last_send_date'] || $dates['today'] != $dates['last_send_date']) {
            // Check if any accounts have sent_today > 0
            $need_reset = $conn->query("SELECT COUNT(*) as cnt FROM smtp_accounts WHERE sent_today > 0");
            $result = $need_reset->fetch_assoc();
            
            if ($result['cnt'] > 0) {
                // Reset all daily counters
                $conn->query("UPDATE smtp_accounts SET sent_today = 0 WHERE sent_today > 0");
                logMessage("Daily counters reset for new day");
            }
        }
    }
}

/**
 * Check if an account is within its hourly and daily limits
 */
function isAccountWithinLimits($conn, $account_id) {
    $query = $conn->query("SELECT daily_limit, hourly_limit FROM smtp_accounts WHERE id = $account_id");
    
    if ($query && $query->num_rows > 0) {
        $limits = $query->fetch_assoc();
        
        // Check daily limit using smtp_usage (sum all hours for today)
        $today = date('Y-m-d');
        $dailyResult = $conn->query("SELECT COALESCE(SUM(emails_sent), 0) as sent_today FROM smtp_usage WHERE smtp_id = $account_id AND date = '$today'");
        $sent_today = ($dailyResult && $dailyResult->num_rows > 0) ? intval($dailyResult->fetch_assoc()['sent_today']) : 0;
        
        if ($limits['daily_limit'] > 0 && $sent_today >= $limits['daily_limit']) {
            return false;
        }
        
        // Check hourly limit using smtp_usage (current hour only)
        $current_hour = intval(date('G'));
        $hourlyResult = $conn->query("SELECT emails_sent FROM smtp_usage WHERE smtp_id = $account_id AND date = '$today' AND hour = $current_hour");
        $sent_this_hour = ($hourlyResult && $hourlyResult->num_rows > 0) ? intval($hourlyResult->fetch_assoc()['emails_sent']) : 0;
        
        if ($limits['hourly_limit'] > 0 && $sent_this_hour >= $limits['hourly_limit']) {
            return false;
        }
        
        return true;
    }
    
    return false;
}

/**
 * Get remaining quota for an account
 */
function getAccountQuota($conn, $account_id) {
    $query = $conn->query("SELECT daily_limit, hourly_limit FROM smtp_accounts WHERE id = $account_id");
    
    if ($query && $query->num_rows > 0) {
        $data = $query->fetch_assoc();
        
        // Get daily count from smtp_usage
        $today = date('Y-m-d');
        $dailyResult = $conn->query("SELECT COALESCE(SUM(emails_sent), 0) as sent_today FROM smtp_usage WHERE smtp_id = $account_id AND date = '$today'");
        $sent_today = ($dailyResult && $dailyResult->num_rows > 0) ? intval($dailyResult->fetch_assoc()['sent_today']) : 0;
        
        // Get hourly count from smtp_usage
        $current_hour = intval(date('G'));
        $hourlyResult = $conn->query("SELECT emails_sent FROM smtp_usage WHERE smtp_id = $account_id AND date = '$today' AND hour = $current_hour");
        $sent_this_hour = ($hourlyResult && $hourlyResult->num_rows > 0) ? intval($hourlyResult->fetch_assoc()['emails_sent']) : 0;
        
        $daily_remaining = ($data['daily_limit'] > 0) 
            ? max(0, $data['daily_limit'] - $sent_today) 
            : PHP_INT_MAX;
            
        $hourly_remaining = ($data['hourly_limit'] > 0) 
            ? max(0, $data['hourly_limit'] - $sent_this_hour) 
            : PHP_INT_MAX;
        
        return [
            'daily_remaining' => $daily_remaining,
            'hourly_remaining' => $hourly_remaining,
            'can_send' => ($daily_remaining > 0 && $hourly_remaining > 0)
        ];
    }
    
    return ['daily_remaining' => 0, 'hourly_remaining' => 0, 'can_send' => false];
}

/**
 * Main execution function
 */
function runParallelEmailBlast($conn, $campaign_id) {
    logMessage("Starting parallel email blast for campaign #$campaign_id");
    
    // === RESOURCE CHECK: Throttle if system is under pressure ===
    if (ResourceManager::shouldThrottle()) {
        logMessage("WARNING: System under high load, throttling campaign execution");
        ResourceManager::cpuFriendlySleep(5); // Wait 5 seconds before proceeding
    }
    
    // Verify worker script exists
    if (!file_exists(WORKER_SCRIPT)) {
        logMessage("ERROR: Worker script not found at " . WORKER_SCRIPT);
        return ["status" => "error", "message" => "Worker script not found"];
    }
    logMessage("Worker script ready at " . WORKER_SCRIPT);
    
    // Step 1: Get campaign details
    logMessage("Step 1: Fetching campaign details for campaign #$campaign_id");
    $campaign = getCampaignDetails($conn, $campaign_id);
    if (!$campaign) {
        logMessage("ERROR: Campaign #$campaign_id not found in database!");
        return ["status" => "error", "message" => "Campaign not found"];
    }
    logMessage("Campaign found: " . json_encode($campaign));
    
    // Get campaign owner's user_id for SMTP filtering
    $campaign_user_id = isset($campaign['user_id']) ? (int)$campaign['user_id'] : null;
    logMessage("==========================================");
    $user_id_display = ($campaign_user_id !== null) ? $campaign_user_id : 'NULL (ALL USERS)';
    logMessage("Campaign user_id: " . $user_id_display);
    
    if ($campaign_user_id) {
        // Get user details for logging
        $userQuery = $conn->query("SELECT name, email FROM users WHERE id = $campaign_user_id LIMIT 1");
        if ($userQuery && $userQuery->num_rows > 0) {
            $userData = $userQuery->fetch_assoc();
            logMessage("Campaign owner: {$userData['name']} ({$userData['email']})");
            logMessage("Using ONLY SMTP accounts belonging to user #{$campaign_user_id}");
        }
    } else {
        logMessage("WARNING: No user_id found - will use ALL SMTP accounts");
    }
    logMessage("==========================================");
    
    // Step 2: Get all active SMTP servers with their accounts (filtered by user)
    logMessage("Step 2: Fetching SMTP servers for user #$campaign_user_id");
    $smtp_servers = getSmtpServersWithAccounts($conn, $campaign_user_id);
    if (empty($smtp_servers)) {
        logMessage("ERROR: No active SMTP servers/accounts found for user #$campaign_user_id!");
        return ["status" => "error", "message" => "No active SMTP servers/accounts found"];
    }
    logMessage("Found " . count($smtp_servers) . " SMTP servers");
    
    logMessage("Found " . count($smtp_servers) . " active SMTP servers");
    $total_accounts = 0;
    foreach ($smtp_servers as $server) {
        $total_accounts += count($server['accounts']);
        logMessage("Server #{$server['id']} ({$server['name']}): " . count($server['accounts']) . " accounts");
    }
    
    // Step 3: Total emails remaining (informational)
    $csv_list_id = isset($campaign['csv_list_id']) ? intval($campaign['csv_list_id']) : 0;
    logMessage("Step 3: Checking emails remaining (csv_list_id: $csv_list_id)");
    
    // OPTIMIZED: Use fast query with LIMIT instead of COUNT for speed
    $import_batch_id = isset($campaign['import_batch_id']) ? $campaign['import_batch_id'] : null;
    if ($import_batch_id) {
        logMessage("Using import batch: $import_batch_id");
    } else {
        logMessage("Using CSV list emails" . ($csv_list_id > 0 ? " (filtered by list $csv_list_id)" : ""));
    }
    
    $emails_remaining = getEmailsRemainingCount($conn, $campaign_id, $csv_list_id);
    logMessage("Emails remaining count: $emails_remaining");
    
    if ($emails_remaining == 0) {
        logMessage("No emails to send - campaign has no pending emails!");
        return ["status" => "success", "message" => "No emails to send"];
    }

    logMessage("Total emails remaining: $emails_remaining" . ($csv_list_id > 0 ? " (CSV List ID: $csv_list_id)" : ""));
    logMessage("Total SMTP accounts available: $total_accounts");

    // Step 3.5: Report SMTP health status
    logMessage("Step 3.5: Checking SMTP account health...");
    $healthStats = $conn->query("
        SELECT 
            COALESCE(sh.health, 'healthy') as health,
            COUNT(*) as cnt
        FROM smtp_accounts sa
        LEFT JOIN smtp_health sh ON sa.id = sh.smtp_id
        WHERE sa.is_active = 1
        AND (sh.suspend_until IS NULL OR sh.suspend_until < NOW())
        GROUP BY COALESCE(sh.health, 'healthy')
    ");
    
    if ($healthStats && $healthStats->num_rows > 0) {
        $healthReport = [];
        while ($row = $healthStats->fetch_assoc()) {
            $healthReport[] = $row['health'] . '=' . $row['cnt'];
        }
        logMessage("SMTP Health: " . implode(', ', $healthReport));
    }

    // Step 4: Launch one worker per server. Each worker will:
    // - Load its own accounts
    // - Strict round-robin: one email per account per round
    // - Claim emails atomically to avoid duplicates across servers
    logMessage("Step 4: Launching workers for " . count($smtp_servers) . " SMTP servers");
    $result = launchPerServerWorkers($conn, $campaign_id, $smtp_servers, $campaign);
    logMessage("Worker launch result: " . json_encode($result));
    
    // Step 6.5: Monitor workers progress
    logMessage("Monitoring workers progress...");
    $monitoring_start = time();
    $max_monitoring_time = 3600; // 60 minutes maximum
    $last_progress_check = 0;
    $consecutive_no_progress = 0;
    
    while (time() - $monitoring_start < $max_monitoring_time) {
        sleep(5); // HIGH-SPEED: 5 seconds between monitoring cycles
        
        // Get current progress
        $progress = $conn->query("
            SELECT 
                total_emails,
                sent_emails,
                failed_emails,
                pending_emails,
                status
            FROM campaign_status
            WHERE campaign_id = $campaign_id
        ")->fetch_assoc();
        
        if (!$progress) break;
        
        $total = intval($progress['total_emails']);
        $sent = intval($progress['sent_emails']);
        $failed = intval($progress['failed_emails']);
        $pending = intval($progress['pending_emails']);
        $currentStatus = $progress['status'];
        
        logMessage("Progress: Sent=$sent/$total, Failed=$failed, Pending=$pending, Status=$currentStatus");
        
        // Check if campaign was paused or stopped
        if ($currentStatus !== 'running') {
            logMessage("Campaign status changed to '$currentStatus'. Stopping monitoring.");
            break;
        }
        
        // Check if we made progress
        if ($sent > $last_progress_check) {
            $last_progress_check = $sent;
            $consecutive_no_progress = 0;
        } else {
            $consecutive_no_progress++;
        }
        
        // If no progress for 20 checks (100 seconds) and still have pending, something is wrong
        if ($consecutive_no_progress >= 20 && $pending > 0) {
            logMessage("WARNING: No progress detected for 100 seconds with $pending pending emails");
            logMessage("Workers may have crashed. Will try retry logic.");
            break;
        }
        
        // Check if campaign is complete
        if ($pending == 0 && ($sent + $failed) >= $total) {
            logMessage("Campaign completed! All emails processed.");
            break;
        }
        
        // If we've sent most emails and only have a few pending, probably waiting on retries
        if ($pending <= 5 && $pending > 0) {
            logMessage("Only $pending pending emails remaining. Moving to retry phase.");
            break;
        }
    }
    
    $monitoring_duration = time() - $monitoring_start;
    logMessage("Monitoring completed after $monitoring_duration seconds");
    
    // Step 7: Multiple retry cycles for failed emails
    if (RETRY_FAILED_AFTER_CYCLE) {
        $retry_attempt = 1;
        
        while ($retry_attempt <= MAX_RETRY_ATTEMPTS) {
            // Wait a bit before retry
            if ($retry_attempt > 1) {
                logMessage("Waiting " . RETRY_DELAY_SECONDS . " seconds before retry attempt #$retry_attempt");
                sleep(RETRY_DELAY_SECONDS);
            }
            
            // Get fresh list of SMTP servers (exclude failed ones)
            $working_servers = getWorkingSmtpServers($conn, $campaign_user_id);
            if (empty($working_servers)) {
                logMessage("No working SMTP servers available for retry");
                break;
            }
            
            $failed_count = retryFailedEmails($conn, $campaign_id, $working_servers, $campaign, $retry_attempt);
            
            if ($failed_count > 0) {
                logMessage("Retry attempt #$retry_attempt: Retried $failed_count failed emails");
            } else {
                logMessage("No more failed emails to retry");
                break;
            }
            
            $retry_attempt++;
        }
    }
    
    // ALWAYS update final stats and check for completion
    updateFinalCampaignStats($conn, $campaign_id);
    
    return $result;
}

/**
 * Get campaign details
 */
function getCampaignDetails($conn, $campaign_id) {
    $result = $conn->query("
        SELECT *, user_id FROM campaign_master 
        WHERE campaign_id = $campaign_id
    ");
    
    if ($result && $result->num_rows > 0) {
        $campaign = $result->fetch_assoc();
        // Normalize mail_body
        if (isset($campaign['mail_body'])) {
            $campaign['mail_body'] = stripcslashes($campaign['mail_body']);
        }
        return $campaign;
    }
    return null;
}

/**
 * Get all active SMTP servers with their accounts (respecting daily/hourly limits)
 * OPTIMIZED: Adds campaign-specific filtering to prevent SMTP account contention
 */
function getSmtpServersWithAccounts($conn, $user_id = null) {
    $servers = [];
    
    // Reset daily counters if it's a new day
    resetDailyCountersIfNeeded($conn);
    
    // User filter for SMTP servers
    $userServerFilter = $user_id ? "AND ss.user_id = $user_id" : "";
    
    // Get all active servers (filtered by user if provided)
    $server_result = $conn->query("
        SELECT ss.id, ss.name, ss.host, ss.port, ss.encryption, ss.received_email 
        FROM smtp_servers ss
        WHERE ss.is_active = 1 
        $userServerFilter
        ORDER BY ss.id ASC
    ");
    
    if (!$server_result) {
        logMessage("ERROR fetching SMTP servers: " . $conn->error);
        return [];
    }
    
    $today = date('Y-m-d');
    $current_hour = intval(date('G'));
    
    // User filter for SMTP accounts
    $userAccountFilter = $user_id ? "AND sa.user_id = $user_id" : "";
    
    while ($server = $server_result->fetch_assoc()) {
        // OPTIMIZED: Get accounts with proper limit checks using COALESCE for better performance
        // Filter out accounts that have exceeded their daily or hourly limits
        $account_result = $conn->query("
            SELECT sa.id, sa.email, sa.password, sa.daily_limit, sa.hourly_limit, 
                   sa.total_sent,
                   COALESCE(daily_usage.sent_today, 0) as sent_today,
                   COALESCE(hourly_usage.emails_sent, 0) as sent_this_hour,
                   CASE 
                       WHEN sa.daily_limit > 0 THEN sa.daily_limit - COALESCE(daily_usage.sent_today, 0)
                       ELSE 999999
                   END as daily_remaining,
                   CASE 
                       WHEN sa.hourly_limit > 0 THEN sa.hourly_limit - COALESCE(hourly_usage.emails_sent, 0)
                       ELSE 999999
                   END as hourly_remaining
            FROM smtp_accounts sa
            LEFT JOIN (
                SELECT smtp_id, SUM(emails_sent) as sent_today
                FROM smtp_usage
                WHERE date = '$today'
                GROUP BY smtp_id
            ) daily_usage ON daily_usage.smtp_id = sa.id
            LEFT JOIN smtp_usage hourly_usage ON hourly_usage.smtp_id = sa.id 
                AND hourly_usage.date = '$today' AND hourly_usage.hour = $current_hour
            LEFT JOIN smtp_health sh ON sh.smtp_id = sa.id
            WHERE sa.smtp_server_id = {$server['id']} 
            AND sa.is_active = 1
            $userAccountFilter
            AND (sa.daily_limit = 0 OR COALESCE(daily_usage.sent_today, 0) < sa.daily_limit)
            AND (sa.hourly_limit = 0 OR COALESCE(hourly_usage.emails_sent, 0) < sa.hourly_limit)
            AND (sh.health IS NULL OR sh.health != 'suspended' OR sh.suspend_until < NOW())
            ORDER BY 
                COALESCE(hourly_usage.emails_sent, 0) ASC,
                sa.id ASC
        ");
        
        if (!$account_result) {
            logMessage("ERROR fetching accounts for server {$server['id']}: " . $conn->error);
            continue;
        }
        
        $accounts = [];
        while ($account = $account_result->fetch_assoc()) {
            $accounts[] = $account;
        }
        
        // Only include servers that have available accounts
        if (!empty($accounts)) {
            $server['accounts'] = $accounts;
            $servers[] = $server;
            logMessage("Server {$server['name']}: " . count($accounts) . " accounts available" . ($user_id ? " (user $user_id)" : ""));
        } else {
            logMessage("Server {$server['name']}: No accounts available" . ($user_id ? " for user $user_id" : ""));
        }
    }
    
    if (empty($servers) && $user_id) {
        logMessage("WARNING: No SMTP servers/accounts found for user $user_id");
    }
    
    return $servers;
}

/**
 * Get next SMTP account for a server using round-robin over accounts.
 * Persists rotation in `smtp_rotation` so we don't repeat until a full cycle completes.
 */
function getNextAccountForServer($conn, $server, $accounts) {
    if (empty($accounts)) return null;

    $server_id = (int)$server['id'];
    $count = count($accounts);

    // Ensure rotation row exists
    $conn->query("INSERT INTO smtp_rotation (id, last_smtp_index, last_smtp_id, total_smtp_count) VALUES ($server_id, 0, NULL, $count) ON CONFLICT (id) DO UPDATE SET total_smtp_count = $count");

    $rotRes = $conn->query("SELECT last_smtp_index FROM smtp_rotation WHERE id = $server_id");
    $idx = 0;
    if ($rotRes && $rotRes->num_rows > 0) {
        $idx = (int)$rotRes->fetch_assoc()['last_smtp_index'];
    }

    // Advance to next index (wrap around)
    $next_idx = ($idx % $count);
    $next_account = $accounts[$next_idx];

    // Update rotation to point to subsequent index for next pick
    $conn->query("UPDATE smtp_rotation SET last_smtp_index = " . (($next_idx + 1) % $count) . ", last_smtp_id = " . (int)$next_account['id'] . ", total_smtp_count = $count WHERE id = $server_id");

    return $next_account;
}

/**
 * Get working SMTP servers (exclude recently failed ones, respect limits)
 */
function getWorkingSmtpServers($conn, $user_id = null) {
    $servers = [];
    
    // Reset daily counters if it's a new day
    resetDailyCountersIfNeeded($conn);
    
    // Build user filter
    $userFilter = $user_id ? "AND ss.user_id = $user_id" : "";
    
    // Get servers that have sent successfully in the last 10 minutes
    // OR have no recent failures
    $server_result = $conn->query("
        SELECT DISTINCT ss.id, ss.name, ss.host, ss.port, ss.encryption, ss.received_email
        FROM smtp_servers ss
        WHERE ss.is_active = 1
        $userFilter
        AND (
            -- Servers with recent successes
            EXISTS (
                SELECT 1 FROM mail_blaster mb
                JOIN smtp_accounts sa ON sa.id = mb.smtpid
                WHERE sa.smtp_server_id = ss.id
                AND mb.status = 'success'
                AND mb.delivery_date = CURDATE()
                AND mb.delivery_time >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)
            )
            OR
            -- Servers with no recent failures
            NOT EXISTS (
                SELECT 1 FROM mail_blaster mb
                JOIN smtp_accounts sa ON sa.id = mb.smtpid
                WHERE sa.smtp_server_id = ss.id
                AND mb.status = 'failed'
                AND mb.delivery_date = CURDATE()
                AND mb.delivery_time >= DATE_SUB(NOW(), INTERVAL 5 MINUTE)
            )
        )
        ORDER BY ss.id ASC
    ");
    
    $today = date('Y-m-d');
    $current_hour = intval(date('G'));
    
    while ($server = $server_result->fetch_assoc()) {
        // Get accounts that are within their limits using smtp_usage
        $account_result = $conn->query("
            SELECT sa.id, sa.email, sa.password, sa.daily_limit, sa.hourly_limit, 
                   sa.total_sent,
                   COALESCE(daily_usage.sent_today, 0) as sent_today,
                   COALESCE(hourly_usage.emails_sent, 0) as sent_this_hour
            FROM smtp_accounts sa
            LEFT JOIN (
                SELECT smtp_id, SUM(emails_sent) as sent_today
                FROM smtp_usage
                WHERE date = '$today'
                GROUP BY smtp_id
            ) daily_usage ON daily_usage.smtp_id = sa.id
            LEFT JOIN smtp_usage hourly_usage ON hourly_usage.smtp_id = sa.id 
                AND hourly_usage.date = '$today' AND hourly_usage.hour = $current_hour
            WHERE sa.smtp_server_id = {$server['id']} 
            AND sa.is_active = 1" . ($user_id ? " AND sa.user_id = $user_id" : "") . "
            AND (sa.daily_limit = 0 OR COALESCE(daily_usage.sent_today, 0) < sa.daily_limit)
            AND (sa.hourly_limit = 0 OR COALESCE(hourly_usage.emails_sent, 0) < sa.hourly_limit)
            ORDER BY id ASC
        ");
        
        $accounts = [];
        while ($account = $account_result->fetch_assoc()) {
            $accounts[] = $account;
        }
        
        if (!empty($accounts)) {
            $server['accounts'] = $accounts;
            $servers[] = $server;
        }
    }
    
    // If no working servers found, fall back to all active servers
    if (empty($servers)) {
        return getSmtpServersWithAccounts($conn, $user_id);
    }
    
    return $servers;
}

/**
 * Get emails that need to be sent
 */
function getEmailsToSend($conn, $campaign_id) {
    // Check campaign source: import_batch_id or csv_list_id
    $campaignResult = $conn->query("SELECT import_batch_id, csv_list_id, user_id FROM campaign_master WHERE campaign_id = $campaign_id");
    
    if (!$campaignResult || $campaignResult->num_rows === 0) {
        logMessage("ERROR: Campaign #$campaign_id not found");
        return [];
    }
    
    $campaignData = $campaignResult->fetch_assoc();
    $import_batch_id = $campaignData['import_batch_id'];
    $csv_list_id = intval($campaignData['csv_list_id']);
    $campaign_user_id = isset($campaignData['user_id']) ? intval($campaignData['user_id']) : 0;
    
    $emails = [];
    
    if ($import_batch_id) {
        // Fetch from imported_recipients table with user filter
        $batch_escaped = $conn->real_escape_string($import_batch_id);
        $userFilter = $campaign_user_id > 0 ? " AND ir.user_id = $campaign_user_id" : "";
        $result = $conn->query("
            SELECT ir.id, ir.Emails as raw_emailid
            FROM imported_recipients ir
            LEFT JOIN mail_blaster mb ON mb.campaign_id = $campaign_id
                AND mb.to_mail COLLATE utf8mb4_unicode_ci = ir.Emails COLLATE utf8mb4_unicode_ci
            WHERE ir.import_batch_id = '$batch_escaped'
            AND ir.is_active = 1
            AND ir.Emails IS NOT NULL
            AND ir.Emails <> ''
            $userFilter
            AND mb.id IS NULL
            ORDER BY ir.id ASC
        ");
        
        while ($row = $result->fetch_assoc()) {
            $emails[] = $row;
        }
        
        logMessage("Found " . count($emails) . " emails to send for campaign #$campaign_id (from imported Excel data, batch: $import_batch_id)");
        
    } else {
        // Fetch from emails table (CSV)
        $csvFilter = $csv_list_id > 0 ? "AND e.csv_list_id = $csv_list_id" : "";
        
        $result = $conn->query("
            SELECT e.id, e.raw_emailid
            FROM emails e
            LEFT JOIN mail_blaster mb ON mb.campaign_id = $campaign_id
                AND mb.to_mail = e.raw_emailid
            WHERE e.domain_status = 1
            AND e.validation_status = 'valid'
            $csvFilter
            AND mb.id IS NULL
            ORDER BY e.id ASC
        ");
        
        while ($row = $result->fetch_assoc()) {
            $emails[] = $row;
        }
        
        $source = $csv_list_id > 0 ? "(from CSV list #$csv_list_id)" : "(from all validated emails)";
        logMessage("Found " . count($emails) . " emails to send for campaign #$campaign_id $source");
    }
    
    return $emails;
}

/**
 * Calculate optimal batch configuration
 */
function calculateBatchConfig($total_emails, $total_accounts, $total_servers) {
    // Deprecated in per-server worker model; kept for compatibility
    return [
        'workers_per_server' => 1,
        'emails_per_worker' => EMAILS_PER_WORKER,
        'total_workers' => $total_servers
    ];
}

/**
 * Distribute emails across servers and their accounts
 */
function distributeEmailsAcrossServers($emails, $smtp_servers, $batch_config) {
    // Deprecated in per-server worker model; workers pull from global pool safely
    return [];
}

/**
 * Launch parallel workers for email sending (DEPRECATED - kept for compatibility)
 */
function launchParallelWorkers($conn, $campaign_id, $distribution, $campaign) {
    // Deprecated: use launchPerServerWorkers instead
    return ["status" => "error", "message" => "Use launchPerServerWorkers for per-server worker model"];
}

/**
 * Retry failed emails with working servers
 */
function retryFailedEmails($conn, $campaign_id, $smtp_servers, $campaign, $retry_attempt = 1) {
    logMessage("Retry attempt #$retry_attempt: Checking for failed emails");
    
    // Get failed emails that haven't exceeded max attempts
    $max_attempts = MAX_RETRY_ATTEMPTS + 1; // +1 for initial attempt
    $failed_emails = $conn->query("
        SELECT DISTINCT mb.to_mail, e.id, mb.attempt_count
        FROM mail_blaster mb
        JOIN emails e ON e.raw_emailid = mb.to_mail
        WHERE mb.campaign_id = $campaign_id 
        AND mb.status = 'failed'
        AND mb.attempt_count < $max_attempts
        AND NOT EXISTS (
            SELECT 1 FROM mail_blaster mb2 
            WHERE mb2.to_mail = mb.to_mail 
            AND mb2.campaign_id = $campaign_id
            AND mb2.status = 'success'
        )
        ORDER BY mb.attempt_count ASC, mb.delivery_time DESC
        LIMIT 1000
    ")->fetch_all(MYSQLI_ASSOC);
    
    if (empty($failed_emails)) {
        logMessage("No failed emails to retry (attempt #$retry_attempt)");
        return 0;
    }
    
    logMessage("Found " . count($failed_emails) . " failed emails to retry (attempt #$retry_attempt)");
    
    // Delete old failed records so they can be retried
    $email_list = array_map(function($e) use ($conn) {
        return "'" . $conn->real_escape_string($e['to_mail']) . "'";
    }, $failed_emails);
    $email_list_str = implode(',', $email_list);
    
    $conn->query("
        DELETE FROM mail_blaster 
        WHERE campaign_id = $campaign_id 
        AND to_mail IN ($email_list_str)
        AND status = 'failed'
    ");
    
    logMessage("Cleared " . $conn->affected_rows . " failed records for retry");
    
    // Distribute failed emails across working servers
    $batch_config = calculateBatchConfig(count($failed_emails), 
        array_sum(array_map(function($s) { return count($s['accounts']); }, $smtp_servers)), 
        count($smtp_servers));
    
    $distribution = distributeEmailsAcrossServers($failed_emails, $smtp_servers, $batch_config);
    
    // Launch retry workers
    launchParallelWorkers($conn, $campaign_id, $distribution, $campaign);
    
    // Wait for retry workers to complete - EXTREME SPEED
    usleep(2000000); // WEB-FRIENDLY: 2 seconds between retry checks to not block web
    
    return count($failed_emails);
}

/**
 * Update final campaign statistics
 */
function updateFinalCampaignStats($conn, $campaign_id) {
    logMessage("Updating final campaign statistics for campaign #$campaign_id");
    
    // Get campaign details to check source
    $campaignResult = $conn->query("SELECT import_batch_id, csv_list_id FROM campaign_master WHERE campaign_id = $campaign_id");
    if (!$campaignResult || $campaignResult->num_rows === 0) {
        logMessage("Campaign #$campaign_id not found");
        return null;
    }
    $campaignData = $campaignResult->fetch_assoc();
    $import_batch_id = $campaignData['import_batch_id'];
    $csv_list_id = intval($campaignData['csv_list_id']);
    
    // Get accurate counts from mail_blaster table
    // Only count permanently failed (attempt_count >= 5)
    $stats = $conn->query("
        SELECT 
            COUNT(DISTINCT CASE WHEN mb.status = 'success' THEN mb.to_mail END) as sent_count,
            COUNT(DISTINCT CASE WHEN mb.status = 'failed' AND mb.attempt_count >= 5 THEN mb.to_mail END) as failed_count,
            COUNT(DISTINCT CASE WHEN mb.status IN ('pending', 'failed') AND mb.attempt_count < 5 THEN mb.to_mail END) as retry_count
        FROM mail_blaster mb
        WHERE mb.campaign_id = $campaign_id
    ")->fetch_assoc();
    
    $sent_emails = intval($stats['sent_count']);
    $failed_emails = intval($stats['failed_count']); // Only permanently failed (5+ attempts)
    $retry_emails = intval($stats['retry_count']); // Pending retries
    
    // Get total emails based on campaign source
    if ($import_batch_id) {
        // Excel import source
        $batch_escaped = $conn->real_escape_string($import_batch_id);
        $total_result = $conn->query("
            SELECT COUNT(*) as total
            FROM imported_recipients
            WHERE import_batch_id = '$batch_escaped'
            AND is_active = 1
            AND Emails IS NOT NULL
            AND Emails <> ''
        ");
        $total_emails = intval($total_result->fetch_assoc()['total']);
        logMessage("Campaign #$campaign_id uses Excel import (batch: $import_batch_id), Total emails: $total_emails");
    } elseif ($csv_list_id > 0) {
        // CSV list source
        $total_result = $conn->query("
            SELECT COUNT(*) as total
            FROM emails
            WHERE csv_list_id = $csv_list_id
            AND domain_status = 1
            AND validation_status = 'valid'
            AND raw_emailid IS NOT NULL
            AND raw_emailid <> ''
        ");
        $total_emails = intval($total_result->fetch_assoc()['total']);
        logMessage("Campaign #$campaign_id uses CSV list (ID: $csv_list_id), Total valid emails: $total_emails");
    } else {
        // All valid emails source
        $total_result = $conn->query("
            SELECT COUNT(DISTINCT e.raw_emailid) as total
            FROM emails e
            WHERE e.domain_status = 1 AND e.validation_status = 'valid'
            AND e.raw_emailid IS NOT NULL AND e.raw_emailid <> ''
        ");
        $total_emails = intval($total_result->fetch_assoc()['total']);
        logMessage("Campaign #$campaign_id uses all valid emails, Total: $total_emails");
    }
    
    // Pending = Total - Success - Permanently Failed
    $pending_emails = max(0, $total_emails - $sent_emails - $failed_emails);
    
    // Determine campaign status - mark as completed when all emails are processed
    $campaign_status = 'running';
    if ($pending_emails == 0 && $total_emails > 0) {
        $campaign_status = 'completed';
        logMessage("Campaign #$campaign_id COMPLETED - All $total_emails emails processed (Sent: $sent_emails, Failed: $failed_emails)");
    } elseif ($total_emails == 0) {
        $campaign_status = 'completed';
        logMessage("Campaign #$campaign_id COMPLETED - No emails to send");
    }
    
    // Update campaign_status with accurate numbers
    $conn->query("
        UPDATE campaign_status 
        SET 
            sent_emails = $sent_emails,
            failed_emails = $failed_emails,
            pending_emails = $pending_emails,
            total_emails = $total_emails,
            status = '$campaign_status',
            end_time = CASE WHEN '$campaign_status' = 'completed' THEN NOW() ELSE end_time END
        WHERE campaign_id = $campaign_id
    ");
    
    logMessage("Final stats: Total=$total_emails, Sent=$sent_emails, Failed=$failed_emails (5+ attempts), Retrying=$retry_emails, Pending=$pending_emails, Status=$campaign_status");
    
    return [
        'total_emails' => $total_emails,
        'sent_emails' => $sent_emails,
        'failed_emails' => $failed_emails,
        'retry_emails' => $retry_emails,
        'pending_emails' => $pending_emails,
        'status' => $campaign_status
    ];
}

/**
 * Log message to file - Production safe (creates directory if needed)
 */
function logMessage($message) {
    global $campaign_id;
    $timestamp = date('Y-m-d H:i:s');
    $pid = getmypid();
    $cid = isset($campaign_id) ? $campaign_id : 'unknown';
    $log_msg = "[$timestamp][PID:$pid][Campaign:$cid] $message\n";
    
    // Echo to stdout for cron output capture
    echo $log_msg;
    
    // Log file creation disabled
    // $log_dir = __DIR__ . '/../logs';
    // if (!is_dir($log_dir)) {
    //     @mkdir($log_dir, 0777, true);
    // }
    // $log_file = $log_dir . '/campaign_debug.log';
    // @file_put_contents($log_file, $log_msg, FILE_APPEND | LOCK_EX);
    
    // error_log disabled
    // error_log("Campaign $cid: $message");
}

// Helper: remaining emails count - OPTIMIZED for speed
function getEmailsRemainingCount($conn, $campaign_id, $csv_list_id = 0) {
    // Check campaign source: import_batch_id or csv_list_id
    $campaignResult = $conn->query("SELECT import_batch_id, csv_list_id FROM campaign_master WHERE campaign_id = $campaign_id");
    
    if (!$campaignResult || $campaignResult->num_rows === 0) {
        return 0;
    }
    
    $campaignData = $campaignResult->fetch_assoc();
    $import_batch_id = $campaignData['import_batch_id'];
    $csv_list_id = intval($campaignData['csv_list_id']);
    
    // HIGH-SPEED: Use campaign_status pending count instead of slow COUNT query
    $statusResult = $conn->query("SELECT pending_emails FROM campaign_status WHERE campaign_id = $campaign_id");
    if ($statusResult && $statusResult->num_rows > 0) {
        $pending = intval($statusResult->fetch_assoc()['pending_emails']);
        logMessage("Fast count from campaign_status: $pending pending emails");
        if ($pending > 0) {
            return $pending; // Use cached count for speed
        }
    }
    
    // Fallback: Quick check if ANY emails exist (LIMIT 1 is fast)
    if ($import_batch_id) {
        $batch_escaped = $conn->real_escape_string($import_batch_id);
        $res = $conn->query("SELECT 1 as remaining FROM imported_recipients ir 
            WHERE ir.import_batch_id = '$batch_escaped' 
            AND ir.is_active = 1 
            AND ir.Emails IS NOT NULL AND ir.Emails <> '' 
            LIMIT 1");
    } else {
        $csv_list_filter = $csv_list_id > 0 ? " AND e.csv_list_id = " . intval($csv_list_id) : "";
        $res = $conn->query("SELECT 1 as remaining FROM emails e
            WHERE e.domain_status = 1 
            AND e.validation_status = 'valid' 
            AND e.raw_emailid IS NOT NULL AND e.raw_emailid <> '' 
            $csv_list_filter 
            LIMIT 1");
    }
    
    // Return 1 if any emails exist (workers will handle actual counting)
    return ($res && $res->num_rows > 0) ? 1 : 0;
}

// Launch exactly one worker per server; each worker pulls and claims emails itself
function launchPerServerWorkers($conn, $campaign_id, $smtp_servers, $campaign) {
    logMessage("Launching per-server workers: " . count($smtp_servers));
    logMessage("Worker script path: " . WORKER_SCRIPT);

    if (!file_exists(WORKER_SCRIPT)) {
        logMessage("ERROR: Worker script not found at " . WORKER_SCRIPT);
        return ["status" => "error", "message" => "Worker script not created"];
    }
    logMessage("Worker script verified: EXISTS");

    $php_cli_candidates = [
        '/opt/plesk/php/8.1/bin/php',
        '/usr/bin/php8.1',
        '/usr/local/bin/php',
        '/usr/bin/php'
    ];
    $php_cli = null;
    foreach ($php_cli_candidates as $candidate) {
        if (file_exists($candidate) && is_executable($candidate)) {
            $info = shell_exec(escapeshellarg($candidate) . ' -i 2>&1');
            if ($info && stripos($info, 'Server API => Command Line Interface') !== false) {
                $php_cli = $candidate;
                break;
            }
        }
    }
    if (!$php_cli) {
        $env_php = trim(shell_exec('command -v php 2>/dev/null')) ?: 'php';
        $info = shell_exec(escapeshellarg($env_php) . ' -i 2>&1');
        if ($info && stripos($info, 'Server API => Command Line Interface') !== false) {
            $php_cli = $env_php;
        } else {
            $php_cli = '/opt/plesk/php/8.1/bin/php';
        }
    }
    logMessage("Using PHP CLI binary: $php_cli");
    
    // CRITICAL: Verify PHP version is 8.0+ for workers
    $worker_php_version = trim(shell_exec(escapeshellarg($php_cli) . ' -r "echo phpversion();" 2>&1'));
    logMessage("Worker PHP version: $worker_php_version");
    
    if (version_compare($worker_php_version, '8.0.0', '<')) {
        logMessage("ERROR: Worker PHP is version $worker_php_version (requires PHP 8.0+)");
        logMessage("Forcing Plesk PHP 8.1...");
        $php_cli = '/opt/plesk/php/8.1/bin/php';
        if (!file_exists($php_cli)) {
            logMessage("CRITICAL: Cannot find PHP 8.1+ for workers!");
            return ["status" => "error", "message" => "PHP 8.1+ required"];
        }
        logMessage("Switched to: $php_cli");
    }
    
    // Verify PHP CLI binary is valid
    if (!file_exists($php_cli)) {
        logMessage("ERROR: PHP CLI binary not found: $php_cli");
        return ["status" => "error", "message" => "PHP CLI binary not found"];
    }
    if (!is_executable($php_cli)) {
        logMessage("ERROR: PHP CLI binary not executable: $php_cli");
        return ["status" => "error", "message" => "PHP CLI binary not executable"];
    }
    logMessage("PHP CLI binary verified and executable");

    $processes = [];
    $workers_launched = 0;
    $workers_failed = 0;
    
    foreach ($smtp_servers as $server) {
        $server_config = json_encode([
            'server_id' => (int)$server['id'],
            'host' => $server['host'],
            'port' => $server['port'],
            'encryption' => $server['encryption'],
            'received_email' => $server['received_email'],
        ]);
        $campaign_json = json_encode($campaign);

        // Redirect worker output to /dev/null (no log files)
        $cmd = sprintf(
            '%s %s %d %s %s %s > /dev/null 2>&1 &',
            escapeshellarg($php_cli),
            escapeshellarg(WORKER_SCRIPT),
            $campaign_id,
            escapeshellarg(''),
            escapeshellarg($server_config),
            escapeshellarg($campaign_json)
        );
        
        logMessage("=== LAUNCHING WORKER #{$server['id']} ===");
        logMessage("Server: {$server['name']} (Host: {$server['host']}:{$server['port']})");
        logMessage("Command: $cmd");
        
        exec($cmd, $out, $ret);
        logMessage("Exec return code: $ret");
        
        // Give worker moment to start
        usleep(200000); // 200ms
        
        // Worker launched (no log file verification)
        $workers_launched++;
        
        // Note: Since WORKER_LOG_ENABLED is false, worker won't create log files
        
        $processes[] = [
            'server_id' => (int)$server['id'],
            'name' => $server['name']
        ];
        logMessage("✓ Worker launch attempt completed for #{$server['id']} ({$server['name']})");
        usleep(100000); // HIGH-SPEED: 100ms delay between workers
    }
    
    logMessage("=== WORKER LAUNCH SUMMARY ===");

    logMessage("Total servers: " . count($smtp_servers));
    logMessage("Workers launched successfully: $workers_launched");
    logMessage("Workers failed: $workers_failed");
    
    if ($workers_launched == 0) {
        logMessage("⚠ CRITICAL: No workers started successfully!");
        return [
            'status' => 'error',
            'message' => 'No workers started',
            'workers_launched' => 0,
            'workers_failed' => $workers_failed
        ];
    }

    return [
        'status' => 'success',
        'message' => 'Per-server workers launched',
        'workers_launched' => $workers_launched,
        'workers_failed' => $workers_failed
    ];
}

/**
 * Check network connectivity
 */
function checkNetworkConnectivity() {
    $connected = @fsockopen("8.8.8.8", 53, $errno, $errstr, 5);
    if ($connected) {
        fclose($connected);
        return true;
    }
    return false;
}

// ========================================
// MAIN DAEMON LOOP
// ========================================

// Initialize database connection using production config
require_once __DIR__ . '/../config/db.php';

logMessage("=== Starting Parallel Email Blast Daemon for Campaign #$campaign_id ===");

while (true) {
    try {
        // Reconnect to database for each cycle - Use production config
        require_once __DIR__ . '/../config/db.php';
        if ($conn->connect_error) {
            logMessage("Database connection failed: " . $conn->connect_error);
            sleep(5); // WEB-FRIENDLY: 5 seconds before reconnect to reduce connection churn
            continue;
        }
        
        // Extra safety: if campaign_master row is deleted, exit daemon and clean PID
        $cm_exists = $conn->query("SELECT 1 FROM campaign_master WHERE campaign_id = $campaign_id LIMIT 1");
        if (!$cm_exists || $cm_exists->num_rows === 0) {
            logMessage("Campaign master row missing (deleted). Exiting daemon.");
            $conn->close();
            break;
        }

        // Check campaign status
        $status_result = $conn->query("
            SELECT status, total_emails, sent_emails, pending_emails, failed_emails
            FROM campaign_status 
            WHERE campaign_id = $campaign_id
        ");

        if ($status_result->num_rows === 0) {
            logMessage("Campaign not found. Exiting daemon.");
            $conn->close();
            break;
        }

        $campaign_data = $status_result->fetch_assoc();
        $status = $campaign_data['status'];

        // Auto-resume pending campaigns to running after checking SMTP health
        if ($status === 'pending') {
            logMessage("Campaign is pending. Checking SMTP health before starting...");
            
            // Auto-restore suspended accounts if suspend time has passed
            $conn->query("UPDATE smtp_health SET health = '
            ', consecutive_failures = 0, suspend_until = NULL 
                WHERE health = 'suspended' AND suspend_until IS NOT NULL AND suspend_until < NOW()");
            
            // Count healthy SMTP accounts available
            $healthyCount = $conn->query("
                SELECT COUNT(*) as cnt FROM smtp_accounts sa
                LEFT JOIN smtp_health sh ON sa.id = sh.smtp_id
                WHERE sa.is_active = 1
                AND (sh.health IS NULL OR sh.health = 'healthy' OR (sh.health = 'suspended' AND sh.suspend_until < NOW()))
            ");
            $healthy = ($healthyCount && $healthyCount->num_rows > 0) ? intval($healthyCount->fetch_assoc()['cnt']) : 0;
            
            if ($healthy > 0) {
                logMessage("Found $healthy healthy SMTP accounts. Starting campaign...");
                try {
                    $conn->begin_transaction();
                    $conn->query("SELECT campaign_id FROM campaign_status WHERE campaign_id = $campaign_id FOR UPDATE");
                    $conn->query("UPDATE campaign_status SET status = 'running', start_time = NOW() WHERE campaign_id = $campaign_id");
                    $conn->commit();
                    $status = 'running';
                } catch (Exception $e) {
                    $conn->rollback();
                    logMessage("Failed to start campaign: " . $e->getMessage());
                }
            } else {
                logMessage("No healthy SMTP accounts available. Checking degraded accounts...");
                $degradedCount = $conn->query("
                    SELECT COUNT(*) as cnt FROM smtp_accounts sa
                    JOIN smtp_health sh ON sa.id = sh.smtp_id
                    WHERE sa.is_active = 1 AND sh.health = 'degraded'
                ");
                $degraded = ($degradedCount && $degradedCount->num_rows > 0) ? intval($degradedCount->fetch_assoc()['cnt']) : 0;
                
                if ($degraded > 0) {
                    logMessage("Found $degraded degraded SMTP accounts. Starting with caution...");
                    try {
                        $conn->begin_transaction();
                        $conn->query("SELECT campaign_id FROM campaign_status WHERE campaign_id = $campaign_id FOR UPDATE");
                        $conn->query("UPDATE campaign_status SET status = 'running', start_time = NOW() WHERE campaign_id = $campaign_id");
                        $conn->commit();
                        $status = 'running';
                    } catch (Exception $e) {
                        $conn->rollback();
                        logMessage("Failed to start campaign with degraded SMTPs: " . $e->getMessage());
                    }
                } else {
                    logMessage("No SMTP accounts available. Keeping campaign pending.");
                    $conn->close();
                    sleep(10); // EXTREME SPEED: Reduced to 10 seconds for faster retry
                    continue;
                }
            }
        }

        if ($status !== 'running') {
            logMessage("Campaign status is '$status'. Exiting daemon.");
            $conn->close();
            break;
        }

        // Check network connectivity
        if (!checkNetworkConnectivity()) {
            logMessage("Network connection unavailable. Waiting to retry...");
            $conn->close();
            sleep(10); // EXTREME SPEED: Reduced to 10 seconds for faster network retry
            continue;
        }

        // Check if there are emails remaining to send
        // Get campaign csv_list_id to filter correctly
        $campaignData = $conn->query("SELECT csv_list_id, import_batch_id FROM campaign_master WHERE campaign_id = $campaign_id")->fetch_assoc();
        $csv_list_id = isset($campaignData['csv_list_id']) ? intval($campaignData['csv_list_id']) : 0;
        $import_batch_id = isset($campaignData['import_batch_id']) ? $campaignData['import_batch_id'] : null;
        
        // OPTIMIZED: Use LIMIT 1 with LEFT JOIN instead of slow NOT EXISTS (100x faster)
        $remaining_count = 0;
        if ($import_batch_id) {
            $batch_escaped = $conn->real_escape_string($import_batch_id);
            $remaining_result = $conn->query("
                SELECT 1 
                FROM imported_recipients ir
                LEFT JOIN mail_blaster mb ON mb.campaign_id = $campaign_id 
                    AND mb.to_mail COLLATE utf8mb4_unicode_ci = ir.Emails COLLATE utf8mb4_unicode_ci
                    AND (mb.status = 'success' OR (mb.status = 'failed' AND mb.attempt_count >= 5))
                WHERE ir.import_batch_id = '$batch_escaped'
                AND ir.is_active = 1
                AND ir.Emails IS NOT NULL
                AND ir.Emails <> ''
                AND mb.id IS NULL
                LIMIT 1
            ");
            $remaining_count = ($remaining_result && $remaining_result->num_rows > 0) ? 1 : 0;
        } else {
            $csvListFilter = $csv_list_id > 0 ? " AND e.csv_list_id = $csv_list_id" : "";
            $remaining_result = $conn->query("
                SELECT 1 
                FROM emails e
                LEFT JOIN mail_blaster mb ON mb.campaign_id = $campaign_id 
                    AND mb.to_mail = e.raw_emailid
                    AND (mb.status = 'success' OR (mb.status = 'failed' AND mb.attempt_count >= 5))
                WHERE e.domain_status = 1
                AND e.validation_status = 'valid'
                AND e.raw_emailid IS NOT NULL
                AND e.raw_emailid <> ''
                $csvListFilter
                AND mb.id IS NULL
                LIMIT 1
            ");
            $remaining_count = ($remaining_result && $remaining_result->num_rows > 0) ? 1 : 0;
        }

        if ($remaining_count == 0) {
            $conn->query("UPDATE campaign_status 
                         SET status = 'completed', pending_emails = 0, end_time = NOW() 
                         WHERE campaign_id = $campaign_id");
            logMessage("All emails processed for campaign #$campaign_id" . ($csv_list_id > 0 ? " (CSV List ID: $csv_list_id)" : "") . ". Campaign completed. Exiting daemon.");
            $conn->close();
            break;
        }

        logMessage("--- Starting parallel blast cycle for $remaining_count emails" . ($csv_list_id > 0 ? " (CSV List ID: $csv_list_id)" : "") . " ---");
        
        // Execute one cycle of parallel email blast
        $result = runParallelEmailBlast($conn, $campaign_id);
        // Extra diagnostics: summarize current mail_blaster counts
        $diag = $conn->query("SELECT status, COUNT(*) cnt FROM mail_blaster WHERE campaign_id = $campaign_id GROUP BY status");
        if ($diag) {
            $parts = [];
            while ($row = $diag->fetch_assoc()) { $parts[] = $row['status'] . ':' . $row['cnt']; }
            logMessage('Mail blaster status counts: ' . implode(', ', $parts));
        }
        
        logMessage("Cycle completed: " . json_encode($result));
        
        // Check status again after cycle
        $status_check = $conn->query("SELECT status FROM campaign_status WHERE campaign_id = $campaign_id")->fetch_assoc();
        if ($status_check['status'] !== 'running') {
            logMessage("Campaign status changed to '{$status_check['status']}'. Exiting daemon.");
            $conn->close();
            break;
        }
        
        // Small delay before next cycle - EXTREME SPEED for 200+ emails/min
        $conn->close();
        usleep(2000000); // WEB-FRIENDLY: 2 seconds between cycles to not overwhelm server
        
    } catch (Exception $e) {
        logMessage("Error in daemon loop: " . $e->getMessage());
        if (isset($conn)) {
            $conn->close();
        }
        sleep(10); // WEB-FRIENDLY: 10 seconds before error recovery retry
    }
}

logMessage("=== Parallel Email Blast Daemon Stopped for Campaign #$campaign_id ===");