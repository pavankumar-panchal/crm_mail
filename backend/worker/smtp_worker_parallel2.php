<?php
date_default_timezone_set('Asia/Kolkata');
set_time_limit(0);

// Disable mysqli strict-exception mode (PHP 8.1 default) to prevent
// uncaught mysqli_sql_exception from causing exit code 255.
mysqli_report(MYSQLI_REPORT_OFF);

if (php_sapi_name() !== 'cli') {
    die("CLI only\n");
}

// Get arguments
if ($argc < 5) {
    error_log("ERROR: Insufficient arguments");
    exit(1);
}

$workerId = intval($argv[1]);
$processId = trim($argv[2]);
$startIndex = intval($argv[3]);
$endIndex = intval($argv[4]);
$userId = isset($argv[5]) ? intval($argv[5]) : null;
$dbWorkerId = isset($argv[6]) ? intval($argv[6]) : null;

$GLOBALS['workerId'] = $workerId;
$GLOBALS['userId'] = $userId;
$GLOBALS['dbWorkerId'] = $dbWorkerId;

// Logging configuration
if (!defined('LOG_DIR')) define('LOG_DIR', __DIR__ . '/../logs/');
if (!defined('ENABLE_DETAILED_LOGGING')) define('ENABLE_DETAILED_LOGGING', false);

// Tuning constants (enterprise-grade) - optimized for speed
if (!defined('SIP_SMTP_SOCKET_TIMEOUT')) define('SIP_SMTP_SOCKET_TIMEOUT', 20);  // Connection timeout for parallel fast probes — increased for slow/private MX
if (!defined('SIP_SMTP_MAX_MX')) define('SIP_SMTP_MAX_MX', 3);
if (!defined('SIP_SMTP_MAX_IPS_PER_MX')) define('SIP_SMTP_MAX_IPS_PER_MX', 2);
if (!defined('SIP_SMTP_CATCHALL_PROBES')) define('SIP_SMTP_CATCHALL_PROBES', 2);
if (!defined('SIP_SMTP_BACKOFF_CONNECT_MS')) define('SIP_SMTP_BACKOFF_CONNECT_MS', 80);
if (!defined('SIP_SMTP_RETRYABLE_CODES')) define('SIP_SMTP_RETRYABLE_CODES', serialize(['421','450','451','452','447','449']));
if (!defined('SIP_SMTP_DEFERRAL_DELAY_MIN')) define('SIP_SMTP_DEFERRAL_DELAY_MIN', 5);
if (!defined('SIP_MAX_TOTAL_SMTP_TIME')) define('SIP_MAX_TOTAL_SMTP_TIME', 45);   // Used by verifyEmailViaSMTP budget tracking
if (!defined('SIP_DISABLE_CATCHALL_DETECTION')) define('SIP_DISABLE_CATCHALL_DETECTION', true); // Disable for speed

// ============================================================
// ENHANCED LOGGING FUNCTIONS - Write to both console and .log files
// ============================================================
$WORKER_LOG_FILE = null;

function init_worker_logging() {
    global $WORKER_LOG_FILE, $workerId, $userId, $dbWorkerId, $processId;

    if (!ENABLE_DETAILED_LOGGING) return;

    if (!is_dir(LOG_DIR)) {
        mkdir(LOG_DIR, 0755, true);
    }

    if ($userId !== null && $dbWorkerId !== null) {
        $logFileName = 'srv' . $dbWorkerId . '_user_' . $userId . '_worker_' . $workerId . '_' . date('Y-m-d_H-i-s') . '.log';
    } elseif ($userId !== null) {
        $logFileName = 'user_' . $userId . '_worker_' . $workerId . '_' . date('Y-m-d_H-i-s') . '.log';
    } else {
        $logFileName = 'worker_' . $workerId . '_' . date('Y-m-d_H-i-s') . '.log';
    }
    $WORKER_LOG_FILE = LOG_DIR . $logFileName;

    // Always write header (fresh log file per worker run)
    $header  = "╔══════════════════════════════════════════════════╗\n";
    $header .= "║            SMTP WORKER LOG - STARTED            ║\n";
    $header .= "╚══════════════════════════════════════════════════╝\n";
    $header .= "  Parallel Worker ID : $workerId\n";
    $header .= "  User ID            : " . ($userId ?? 'N/A') . "\n";
    $header .= "  DB Worker (Server) : " . ($dbWorkerId ?? 'N/A') . "\n";
    $header .= "  Process ID         : $processId\n";
    $header .= "  Started            : " . date('Y-m-d H:i:s') . "\n";
    $header .= "══════════════════════════════════════════════════\n\n";
    file_put_contents($WORKER_LOG_FILE, $header); // overwrite = fresh log
}

// Log function — always writes to both console and log file
function log_worker($msg) {
    if (!ENABLE_DETAILED_LOGGING) return;
    global $workerId, $userId, $WORKER_LOG_FILE;
    $timestamp = date('Y-m-d H:i:s');
    $prefix    = $userId !== null ? "[User $userId | Worker $workerId]" : "[Worker $workerId]";
    $formattedMsg = "[$timestamp] $prefix $msg\n";

    echo $formattedMsg;

    // Always write to log file
    if ($WORKER_LOG_FILE) {
        file_put_contents($WORKER_LOG_FILE, $formattedMsg, FILE_APPEND);
    }
}

// Log individual email result — always written to log file
function log_email_processed($email, $status, $response) {
    if (!ENABLE_DETAILED_LOGGING) return;
    global $WORKER_LOG_FILE, $workerId;
    if (!$WORKER_LOG_FILE) return;

    $timestamp    = date('Y-m-d H:i:s');
    $statusSymbol = ($status === 'valid' || $status === 'catch-all') ? '✓' : '✗';
    $msg = "[$timestamp] $statusSymbol  {$email}  |  {$status}  |  {$response}\n";
    file_put_contents($WORKER_LOG_FILE, $msg, FILE_APPEND);
}

// Initialize logging (single call)
init_worker_logging();

log_worker("▶ STARTED  workerId={$workerId}  userId=" . ($userId ?? 'null') . "  dbWorkerId=" . ($dbWorkerId ?? 'null') . "  processId={$processId}  range=[{$startIndex},{$endIndex}]");

// Database connection from config
require_once __DIR__ . '/../config/db.php';

// Ensure connection always closes (prevents "too many connections" error)
register_shutdown_function(function() use (&$conn) {
    if (isset($conn) && $conn instanceof mysqli) {
        @$conn->close();
    }
});

if (!isset($conn) || $conn->connect_error) {
    log_worker("Connection failed: " . ($conn->connect_error ?? 'No connection'));
    exit(1);
}

log_worker("Database connection established");
// Keep the initial connection alive for the full 30-min worker runtime.
// Without this, the MySQL default or hosting-provider wait_timeout (often
// 600s) can drop an idle connection mid-batch, causing DB errors on the
// next commit.
try {
    $conn->query("SET SESSION wait_timeout = 3600");
    $conn->query("SET SESSION interactive_timeout = 3600");
} catch (Throwable $e) {}

// ============================================================
// RECONNECT HELPER — re-establishes $conn when MySQL drops the
// idle connection during long SMTP verification loops.
// ============================================================
function reconnect_db(&$conn) {
    global $dbConfig;
    // Ping first — cheap check
    if ($conn instanceof mysqli) {
        try {
            if (@$conn->ping()) return true;
        } catch (Throwable $e) { /* connection is dead */ }
        try { @$conn->close(); } catch (Throwable $e) {}
    }
    log_worker("⚡ Database connection lost — reconnecting...");
    try {
        mysqli_report(MYSQLI_REPORT_OFF);
        $conn = mysqli_init();
        $conn->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
        $conn->options(MYSQLI_OPT_READ_TIMEOUT, 120);
        if (!$conn->real_connect($dbConfig['host'], $dbConfig['username'], $dbConfig['password'], $dbConfig['name'], $dbConfig['port'])) {
            log_worker("❌ Reconnect failed: " . mysqli_connect_error());
            return false;
        }
        $conn->set_charset('utf8mb4');
        // Keep the reconnected connection alive for the full worker runtime
        try { $conn->query("SET SESSION wait_timeout = 3600"); } catch (Throwable $e) {}
        try { $conn->query("SET SESSION interactive_timeout = 3600"); } catch (Throwable $e) {}
        log_worker("✓ Database reconnected successfully");
        return true;
    } catch (Throwable $e) {
        log_worker("❌ Reconnect exception: " . $e->getMessage());
        return false;
    }
}

// Get worker directory and emails
$workerDir = '/tmp/bulk_workers_' . $processId . '/';
if (!is_dir($workerDir)) {
    log_worker("ERROR: Worker directory not found: $workerDir");
    exit(1);
}

log_worker("Worker directory found: $workerDir");

$emailsFile = $workerDir . 'emails.txt';
if (!file_exists($emailsFile)) {
    log_worker("ERROR: emails.txt not found in $workerDir");
    exit(1);
}

// Read emails
$emailsText = file_get_contents($emailsFile);
$allEmails = array_filter(explode("\n", trim($emailsText)));
$emailsToProcess = array_slice($allEmails, $startIndex, ($endIndex - $startIndex));

log_worker("Total emails in file: " . count($allEmails));
log_worker("Processing emails from index $startIndex to $endIndex (" . count($emailsToProcess) . " emails)");
// NOTE: The old per-email N+1 validation loop has been intentionally REMOVED.
// It used `WHERE raw_emailid = ? AND domain_processed = 0 LIMIT 1` with NO
// user_id / worker_id filter, so it could return a row from a DIFFERENT user
// who shared the same raw_emailid — causing every email to be mis-identified
// as "wrong user/worker" and silently skipped, leaving hundreds of emails
// stuck in pending forever.
// The correct replacement is the pre-fetch batch query below (pendingEmailsSet).

// ========== ENTERPRISE HELPER FUNCTIONS (from single_email.php) ==========

/**
 * Normalize Gmail addresses (remove dots, ignore +tags)
 */
function normalize_gmail($email) {
    $parts = explode('@', strtolower(trim($email)));
    if (count($parts) !== 2) return $email;
    if ($parts[1] !== 'gmail.com') return $email;
    $local = explode('+', $parts[0])[0];
    $local = str_replace('.', '', $local);
    return $local . '@gmail.com';
}

/**
 * Validate account name (local part)
 */
function is_valid_account_name($account) {
    if (strlen($account) < 1 || strlen($account) > 64) return false;
    // Single-character accounts are valid per RFC 5321
    if (strlen($account) === 1) {
        return (bool) preg_match('/^[a-z0-9]$/i', $account);
    }
    if (!preg_match('/^[a-z0-9](?!.*[._-]{2})[a-z0-9._-]*[a-z0-9]$/i', $account)) return false;
    if (preg_match('/^[0-9]+$/', $account)) return false;
    return true;
}

/**
 * ZEROBOUNCE-LEVEL: Disposable/temporary email detection with comprehensive list
 */
function is_disposable_email($email) {
    $domain = strtolower(explode('@', $email)[1] ?? '');
    if (empty($domain)) return false;
    
    $disposableDomains = [
        '10minutemail.com', '10minutemail.net', 'tempmail.com', 'guerrillamail.com', 'guerrillamail.net',
        'mailinator.com', 'maildrop.cc', 'temp-mail.org', 'throwaway.email', 'getnada.com',
        'yopmail.com', 'yopmail.fr', 'yopmail.net', 'cool.fr.nf', 'jetable.fr.nf',
        'nospam.ze.tc', 'nomail.xl.cx', 'discardmail.com', 'trashmail.com', 'fakeinbox.com',
        'sharklasers.com', 'grr.la', 'guerrillamail.biz', 'guerrillamail.org', 'guerrillamail.de',
        'spam4.me', 'tmails.net', 'mohmal.com', 'emailondeck.com', 'mintemail.com',
        'mytrashmail.com', 'tempinbox.com', 'tempemail.net', 'temporary-mail.net', 'temp-mail.io',
        'disposablemail.com', 'anonbox.net', 'anonymbox.com', 'mailcatch.com', 'spambox.us',
        'dispostable.com', 'throwemail.com', 'trashymail.com', 'tempsky.com', 'mailnesia.com'
    ];
    
    if (in_array($domain, $disposableDomains, true)) {
        return true;
    }
    
    if (preg_match('/^(mail|temp|trash|spam|fake|throwaway|discard)\d+\.(com|net|org)$/i', $domain)) {
        return true;
    }
    
    return false;
}

/**
 * ZEROBOUNCE-LEVEL: Role-based email detection
 */
function is_role_email($email) {
    $account = strtolower(explode('@', $email)[0] ?? '');
    
    $roleAccounts = [
        'admin', 'administrator', 'hostmaster', 'postmaster', 'webmaster',
        'abuse', 'noc', 'security', 'mailer-daemon', 'root',
        'info', 'marketing', 'sales', 'support', 'help',
        'service', 'contact', 'team', 'office', 'jobs',
        'careers', 'hr', 'recruitment', 'billing', 'finance',
        'accounts', 'legal', 'privacy', 'compliance', 'feedback',
        'no-reply', 'noreply', 'donotreply', 'do-not-reply'
    ];
    
    return in_array($account, $roleAccounts, true);
}

/**
 * Get excluded accounts (noreply, postmaster, etc)
 */
function get_excluded_accounts($conn) {
    $out = [];
    try {
        $tbl = $conn->query("SHOW TABLES LIKE 'exclude_accounts'");
        if (!$tbl || $tbl->num_rows === 0) return $out;
        $res = $conn->query("SELECT account FROM exclude_accounts");
        if (!$res) return $out;
        while ($r = $res->fetch_assoc()) $out[] = strtolower(trim($r['account']));
    } catch (Throwable $e) {}
    return $out;
}

/**
 * Get excluded domains with their IPs
 */
function get_excluded_domains_with_ips($conn) {
    $out = [];
    try {
        $tbl = $conn->query("SHOW TABLES LIKE 'exclude_domains'");
        if (!$tbl || $tbl->num_rows === 0) return $out;
        $res = $conn->query("SELECT domain, ip_address FROM exclude_domains");
        if (!$res) return $out;
        while ($r = $res->fetch_assoc()) {
            $d = strtolower(trim($r['domain']));
            $ip = trim($r['ip_address']);
            if ($d !== '') $out[$d] = $ip;
        }
    } catch (Throwable $e) {}
    return $out;
}

/**
 * Parallel SMTP fast probe - probes multiple MX hosts simultaneously
 */
function smtp_parallel_fast(string $email, array $mxHosts, int $maxParallel = 5, int $globalTimeout = 10): array {
    $mxHosts = array_slice($mxHosts, 0, $maxParallel);
    
    if (empty($mxHosts)) {
        return ['status' => 'inconclusive', 'reason' => 'no_mx_hosts', 'host' => null, 'response' => null, 'time' => 0.0];
    }
    
    $sockets = [];
    $meta = [];
    $firstHardInvalid = null;
    $firstTempFail    = null; // Track greylisting / rate-limit responses
    $start = microtime(true);
    
    foreach ($mxHosts as $host) {
        $host = rtrim($host, '.');
        
        $sock = @stream_socket_client(
            "tcp://{$host}:25",
            $errno,
            $errstr,
            SIP_SMTP_SOCKET_TIMEOUT,
            STREAM_CLIENT_ASYNC_CONNECT
        );
        
        if ($sock) {
            stream_set_blocking($sock, false);
            stream_set_timeout($sock, 10); // Per-socket read timeout — increased for slow/private MX hosts
            $id = (int)$sock;
            $sockets[$id] = $sock;
            $meta[$id] = [
                'host' => $host,
                'state' => 'connect',
                'buffer' => '',
                'last_activity' => microtime(true)
            ];
        }
    }
    
    if (empty($sockets)) {
        return ['status' => 'inconclusive', 'reason' => 'no_connections', 'host' => null, 'response' => null, 'time' => round(microtime(true) - $start, 3)];
    }
    
    while (!empty($sockets) && (microtime(true) - $start) < $globalTimeout) {
        $read = [];
        $write = [];
        $except = [];
        
        foreach ($sockets as $sock) {
            $read[] = $sock;
            $write[] = $sock;
        }
        
        $selectResult = @stream_select($read, $write, $except, 1);
        
        if ($selectResult === false) {
            break;
        }
        
        if ($selectResult === 0) {
            $now = microtime(true);
            foreach ($sockets as $id => $sock) {
                if ($now - $meta[$id]['last_activity'] > 25) { // Increased: allow 25s idle for slow/private banners
                    fclose($sock);
                    unset($sockets[$id]);
                    unset($meta[$id]);
                }
            }
            continue;
        }
        
        foreach ($read as $sock) {
            $id = (int)$sock;
            if (!isset($meta[$id])) continue;
            
            $line = @fgets($sock, 512);
            
            if ($line === false) {
                fclose($sock);
                unset($sockets[$id]);
                unset($meta[$id]);
                continue;
            }
            
            if (empty(trim($line))) continue;
            
            $meta[$id]['buffer'] .= $line;
            $meta[$id]['last_activity'] = microtime(true);
            
            $code = substr($line, 0, 3);
            $state = $meta[$id]['state'];
            $host = $meta[$id]['host'];
            
            if ($state === 'connect' && $code === '220') {
                @fwrite($sock, "EHLO fast.validator\r\n");
                @fflush($sock);
                $meta[$id]['state'] = 'ehlo';
            }
            elseif ($state === 'ehlo' && $code === '250') {
                if (strpos($line, '250-') === 0) {
                    continue;
                }
                @fwrite($sock, "MAIL FROM:<validator@payrollsoft.in>\r\n"); // Use real sender — empty sender rejected by many servers
                @fflush($sock);
                $meta[$id]['state'] = 'mailfrom';
            }
            elseif ($state === 'mailfrom' && $code === '250') {
                @fwrite($sock, "RCPT TO:<{$email}>\r\n");
                @fflush($sock);
                $meta[$id]['state'] = 'rcpt';
            }
            elseif ($state === 'rcpt') {
                if ($code === '250' || $code === '251') {
                    foreach ($sockets as $s) {
                        @fwrite($s, "QUIT\r\n");
                        @fclose($s);
                    }
                    return [
                        'status' => 'valid',
                        'host' => $host,
                        'response' => trim($line),
                        'code' => $code,
                        'time' => round(microtime(true) - $start, 3)
                    ];
                }
                
                if (in_array($code, ['550', '553', '554'], true)) {
                    if ($firstHardInvalid === null) {
                        $firstHardInvalid = [
                            'host' => $host,
                            'response' => trim($line),
                            'code' => $code
                        ];
                    }
                    @fwrite($sock, "QUIT\r\n");
                    @fclose($sock);
                    unset($sockets[$id]);
                    unset($meta[$id]);
                    continue;
                }
                
                if (in_array($code, ['421', '450', '451', '452', '447', '449'], true)) {
                    // Temp failure / greylisting — track for reporting
                    if ($firstTempFail === null) {
                        $firstTempFail = [
                            'host'     => $host,
                            'response' => trim($line),
                            'code'     => $code
                        ];
                    }
                    @fwrite($sock, "QUIT\r\n");
                    fclose($sock);
                    unset($sockets[$id]);
                    unset($meta[$id]);
                    continue;
                }
                
                if ($code[0] === '5') {
                    @fwrite($sock, "QUIT\r\n");
                    fclose($sock);
                    unset($sockets[$id]);
                    unset($meta[$id]);
                    continue;
                }
            }
            elseif (in_array($code, ['421', '451', '452'], true)) {
                @fwrite($sock, "QUIT\r\n");
                fclose($sock);
                unset($sockets[$id]);
                unset($meta[$id]);
            }
            elseif (in_array($code, ['550', '553', '554'], true)) {
                @fwrite($sock, "QUIT\r\n");
                fclose($sock);
                unset($sockets[$id]);
                unset($meta[$id]);
            }
        }
    }
    
    foreach ($sockets as $sock) {
        @fwrite($sock, "QUIT\r\n");
        @fclose($sock);
    }
    
    $elapsed = round(microtime(true) - $start, 3);
    
    if ($firstHardInvalid !== null) {
        return [
            'status' => 'invalid',
            'host' => $firstHardInvalid['host'],
            'response' => $firstHardInvalid['response'],
            'code' => $firstHardInvalid['code'],
            'time' => $elapsed
        ];
    }

    // Only temp failures seen (greylisting / rate-limit) — fall back to full SMTP for retry
    if ($firstTempFail !== null) {
        return [
            'status'   => 'tempfail',
            'host'     => $firstTempFail['host'],
            'response' => $firstTempFail['response'],
            'code'     => $firstTempFail['code'],
            'time'     => $elapsed
        ];
    }

    return [
        'status' => 'inconclusive',
        'reason' => 'no_decisive_rcpt',
        'host' => null,
        'response' => 'No decisive RCPT response within time budget',
        'time' => $elapsed
    ];
}

/**
 * Extract domain from email
 */
function extractDomain($email) {
    $parts = explode('@', $email);
    return isset($parts[1]) ? strtolower(trim($parts[1])) : '';
}

/**
 * Detect typo domains - common misspellings of popular email providers
 * Conservative approach - only obvious typos
 */
function is_typo_domain($domain) {
    $domain = strtolower(trim($domain));
    
    // CONSERVATIVE typo detection - only obvious misspellings of major providers
    $typoDomains = [
        // Gmail - only clear typos
        'gmai.com', 'gmial.com', 'gmaill.com', 'gmil.com', 'gmal.com',
        'gnail.com', 'gmeil.com', 'gameail.com',
        
        // Gmail - missing/wrong TLD
        'gmail.co', 'gmail.om', 'gmail.cmo', 'gmailcom',
        
        // Yahoo - clear typos only
        'yahooo.com', 'yaho.com', 'yahho.com', 'yhaoo.com',
        'yahoo.co', 'yahoo.om', 'yahoocom',
        
        // Hotmail - clear typos only  
        'hotmial.com', 'hotmai.com', 'hotmil.com', 'hotmal.com', 'hotmaill.com',
        'hotmail.co', 'hotmail.om', 'hotmailcom',
        
        // Outlook - clear typos only
        'outlok.com', 'outllook.com', 'outloook.com', 'outloo.com',
        'outlook.co', 'outlook.om', 'outlookcom'
    ];
    
    // Exact match only - no pattern matching to avoid false positives
    return in_array($domain, $typoDomains, true);
}

/**
 * Extract readable error from SMTP response - raw but clean
 * Like ZeroBounce: preserve the error code and main message, remove tracking IDs
 */
function extract_readable_error($smtpResponse, $errorCode) {
    $original = trim($smtpResponse);
    
    // If response is short enough (< 150 chars), return as-is
    if (strlen($original) < 150) {
        return $original;
    }
    
    $cleanResponse = $original;
    
    // Remove tracking codes and URLs but keep error message
    // Remove Microsoft tracking blocks: AS(1426) [OSA0EPF000000CB...]
    $cleanResponse = preg_replace('/AS\(\d+\)\s*\[.*?\]/i', '', $cleanResponse);
    
    // Remove tracking IDs: [BN6NAM04FT044...], [EUR04-AM6...]
    $cleanResponse = preg_replace('/\[[A-Z0-9]{10,}.*?\]/i', '', $cleanResponse);
    
    // Remove URLs
    $cleanResponse = preg_replace('/https?:\/\/[^\s]+/i', '', $cleanResponse);
    
    // Remove "For more information" and similar phrases
    $cleanResponse = preg_replace('/To request.*$/i', '', $cleanResponse);
    $cleanResponse = preg_replace('/For more information.*$/i', '', $cleanResponse);
    $cleanResponse = preg_replace('/Please visit.*$/i', '', $cleanResponse);
    $cleanResponse = preg_replace('/See .*$/i', '', $cleanResponse);
    
    // Clean up multiple spaces and trim
    $cleanResponse = preg_replace('/\s+/', ' ', $cleanResponse);
    $cleanResponse = trim($cleanResponse);
    
    // Limit to 200 characters max for readability
    if (strlen($cleanResponse) > 200) {
        $cleanResponse = substr($cleanResponse, 0, 197) . '...';
    }
    
    return $cleanResponse ?: $original; // Return original if cleaning failed
}

// ========== END ENTERPRISE HELPER FUNCTIONS ==========

/**
 * FULL SMTP VERIFICATION - Thorough validation trying all MX hosts (fallback mode)
 * Used when parallel fast mode is inconclusive
 */
function smtp_verify_full($email, $domain, $mxHosts, int $maxTotalSeconds = 60) {
    $result = [
        'email' => $email,
        'domain' => $domain,
        'attempted' => false,
        'ip' => null,
        'validation_status' => 'invalid',
        'validation_response' => null,
        'domain_status' => 0,
        'domain_verified' => 1,
        'has_mx' => 1
    ];
    
    $lastError    = null;  // Track last error message
    $hadHardFail  = false; // True if at least one MX gave a 5xx hard rejection
    $hadTempFail  = false; // True if at least one MX gave a 4xx temp rejection (greylisting)
    $tempFailCode = null;
    $tempFailMsg  = null;
    $fullSmtpStart = time(); // Track cumulative SMTP time budget

    $port        = 25;
    $timeout     = 30;  // Connection timeout — increased for slow/private/corporate MX hosts
    $readTimeout = 30;  // Read timeout per SMTP command — increased for tarpitting/greylisting/private servers
    
    // Try ALL MX hosts for maximum accuracy
    foreach ($mxHosts as $hostIndex => $host) {
        // Bail out immediately if the per-email time budget is spent
        if ((time() - $fullSmtpStart) >= $maxTotalSeconds) {
            log_worker("Full SMTP time budget ({$maxTotalSeconds}s) exceeded for $email — stopping MX loop");
            break;
        }
        log_worker("Full SMTP verify for $email: Trying MX host $host");
        
        $result['attempted'] = true;
        $result['ip'] = $host;
        
        $errNo = 0;
        $errStr = '';
        
        $smtp = @stream_socket_client("tcp://$host:$port", $errNo, $errStr, $timeout);
        
        if (!$smtp) {
            log_worker("Connection failed to $host: $errStr");
            continue;
        }
        
        stream_set_blocking($smtp, true);
        stream_set_timeout($smtp, $readTimeout);
        
        // Wait for banner (with retry for tarpitting servers)
        $banner = '';
        $maxBannerWait = min(30, max(5, $maxTotalSeconds - (time() - $fullSmtpStart))); // Allow up to 30 s for slow/private banners
        $bannerStart = time();
        
        while ((time() - $bannerStart) < $maxBannerWait) {
            $line = fgets($smtp, 4096);
            if ($line === false || $line === '') {
                usleep(500000);
                continue;
            }
            $banner .= $line;
            if (strlen($line) >= 4 && $line[3] === ' ') {
                break;
            }
        }
        
        if (strlen($banner) === 0 || substr($banner, 0, 3) !== '220') {
            // Capture banner failure so we don't fall to generic "All MX hosts failed"
            if (!empty(trim($banner))) {
                $lastError = trim($banner);
            } else {
                $lastError = $lastError ?? "No SMTP banner from $host (connection refused or timeout)";
            }
            fclose($smtp);
            log_worker("Invalid banner from $host");
            continue;
        }
        
        // EHLO
        fputs($smtp, "EHLO server.payrollsoft.in\r\n");
        fflush($smtp);
        usleep(2500000); // Wait 2.5s — extra time for slow/private servers
        
        $ehloLines = [];
        $supportsStartTLS = false;
        $ehloStart = time();
        $maxEhloWait = min(45, max(5, $maxTotalSeconds - (time() - $fullSmtpStart))); // Allow up to 45 s for slow EHLO responses
        
        while ((time() - $ehloStart) < $maxEhloWait) {
            $line = fgets($smtp, 4096);
            if ($line === false) {
                usleep(300000);
                continue;
            }
            $ehloLines[] = $line;
            if (stripos($line, 'STARTTLS') !== false) {
                $supportsStartTLS = true;
            }
            if (strlen($line) >= 4 && $line[3] === ' ') break;
            if (count($ehloLines) > 30) break;
        }
        
        if (empty($ehloLines) || substr($ehloLines[0], 0, 3) !== '250') {
            // Try HELO fallback
            fputs($smtp, "HELO server.payrollsoft.in\r\n");
            fflush($smtp);
            usleep(500000);
            
            $helo = fgets($smtp, 4096);
            if (!$helo || substr($helo, 0, 3) !== '250') {
                // Capture EHLO/HELO failure for accurate error reporting
                $heloResp = $helo ? trim($helo) : '';
                if (!empty($heloResp)) {
                    $lastError = $heloResp;
                } else {
                    $lastError = $lastError ?? "EHLO/HELO rejected by $host";
                }
                fclose($smtp);
                log_worker("EHLO/HELO failed on $host");
                continue;
            }
        }
        
        // MAIL FROM
        fputs($smtp, "MAIL FROM:<validator@payrollsoft.in>\r\n");
        fflush($smtp);
        usleep(1000000); // Wait 1s (was 2s — reduced; response is buffered)
        
        $mfr = '';
        $mfrStart = time();
        while ((time() - $mfrStart) < min(25, max(5, $maxTotalSeconds - (time() - $fullSmtpStart)))) { // Allow up to 25 s for MAIL FROM
            $mfr = fgets($smtp, 4096);
            if ($mfr !== false && $mfr !== '') break;
            usleep(200000);
        }
        
        if (!$mfr || substr($mfr, 0, 3) !== '250') {
            // Capture MAIL FROM failure so "All MX hosts failed" is not shown for relay rejections
            if ($mfr && !empty(trim($mfr))) {
                $lastError = trim($mfr);
            } else {
                $lastError = $lastError ?? "MAIL FROM rejected by $host (relay/policy denial)";
            }
            fclose($smtp);
            log_worker("MAIL FROM failed on $host: " . ($mfr ? trim($mfr) : 'no response'));
            continue;
        }
        
        // RCPT TO - THE CRITICAL TEST
        fputs($smtp, "RCPT TO:<$email>\r\n");
        fflush($smtp);
        usleep(1000000); // Wait 1s (was 2s — reduced; response is buffered)
        
        $rcpt = '';
        $rcptStart = time();
        $maxRcptWait = min(30, max(5, $maxTotalSeconds - (time() - $fullSmtpStart))); // Allow up to 30 s — some servers delay RCPT deliberately
        
        while ((time() - $rcptStart) < $maxRcptWait) {
            $rcpt = fgets($smtp, 4096);
            if ($rcpt !== false && $rcpt !== '') break;
            usleep(200000);
        }
        
        $rCode = $rcpt !== false ? substr($rcpt, 0, 3) : null;
        
        // Check for spam block
        if ($rCode == '550' && $rcpt !== false) {
            $rcptLower = strtolower($rcpt);
            if (strpos($rcptLower, 'spamhaus') !== false || 
                strpos($rcptLower, 'blocked') !== false || 
                strpos($rcptLower, 'blacklist') !== false ||
                strpos($rcptLower, 'spam') !== false) {
                log_worker("Spam block detected on $host - trying next MX");
                fclose($smtp);
                continue; // Try next MX host
            }
        }
        
        // VALID response (250/251)
        if (in_array($rCode, ['250', '251'])) {
            // Detect catch-all
            $isCatchAll = detect_catchall($email, $domain, $host, $smtp);
            
            fputs($smtp, "QUIT\r\n");
            fflush($smtp);
            fclose($smtp);
            
            // Resolve hostname to IP address
            $ipAddress = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
            
            $result['validation_status'] = $isCatchAll ? 'catch-all' : 'valid';
            $result['validation_response'] = $ipAddress;
            $result['domain_status'] = 1;
            $result['is_catchall'] = $isCatchAll;
            
            log_worker("✓ VALID: $email on $host (IP: $ipAddress)" . ($isCatchAll ? " [CATCH-ALL]" : ""));
            return $result; // SUCCESS!
        }

        // ---------------------------------------------------------------
        // 4xx TEMP FAILURE — greylisting / rate-limit / tarpitting
        // Strategy: RSET the transaction, wait 5 s, then retry MAIL FROM
        // + RCPT TO once.  Many greylisting systems lift after a short gap.
        // ---------------------------------------------------------------
        if ($rCode !== null && in_array($rCode, ['421', '450', '451', '452', '447', '449'], true)) {
            $hadTempFail = true;
            $tempFailCode = $rCode;
            $tempFailMsg  = trim($rcpt);
            log_worker("RCPT temp-fail ($rCode) for $email on $host — waiting 5s then retrying");

            // RSET to restart the mail transaction
            fputs($smtp, "RSET\r\n");
            fflush($smtp);
            $rsetStart = time();
            while ((time() - $rsetStart) < 10) {
                $rsetResp = fgets($smtp, 4096);
                if ($rsetResp !== false && $rsetResp !== '') break;
                usleep(200000);
            }

            sleep(5); // Wait for greylisting to lift

            // MAIL FROM retry
            fputs($smtp, "MAIL FROM:<validator@payrollsoft.in>\r\n");
            fflush($smtp);
            usleep(1500000);
            $mfr2 = ''; $mfr2Start = time();
            while ((time() - $mfr2Start) < 20) {
                $mfr2 = fgets($smtp, 4096);
                if ($mfr2 !== false && $mfr2 !== '') break;
                usleep(200000);
            }

            if (!$mfr2 || substr($mfr2, 0, 3) !== '250') {
                log_worker("MAIL FROM retry failed on $host — moving to next MX");
                fputs($smtp, "QUIT\r\n"); fflush($smtp); fclose($smtp);
                if ($mfr2 && !empty(trim($mfr2))) $lastError = trim($mfr2);
                continue;
            }

            // RCPT TO retry
            fputs($smtp, "RCPT TO:<$email>\r\n");
            fflush($smtp);
            usleep(2000000); // 2 s before reading retry response
            $rcpt2 = ''; $rcpt2Start = time();
            while ((time() - $rcpt2Start) < $maxRcptWait) {
                $rcpt2 = fgets($smtp, 4096);
                if ($rcpt2 !== false && $rcpt2 !== '') break;
                usleep(200000);
            }

            $rCode2 = $rcpt2 !== false ? substr($rcpt2, 0, 3) : null;

            if (in_array($rCode2, ['250', '251'])) {
                // Greylisting lifted — email is valid
                $isCatchAll = detect_catchall($email, $domain, $host, $smtp);
                fputs($smtp, "QUIT\r\n"); fflush($smtp); fclose($smtp);
                $ipAddress = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
                $result['validation_status']  = $isCatchAll ? 'catch-all' : 'valid';
                $result['validation_response'] = $ipAddress;
                $result['domain_status']       = 1;
                $result['is_catchall']         = $isCatchAll;
                log_worker("✓ VALID (greylisting retry): $email on $host (IP: $ipAddress)" . ($isCatchAll ? " [CATCH-ALL]" : ""));
                return $result;
            }

            if ($rCode2 !== null && $rCode2[0] === '5') {
                // Hard rejection on retry — definitively invalid
                $hadHardFail   = true;
                $rawError2     = trim($rcpt2);
                $readableError2 = extract_readable_error($rawError2, $rCode2);
                fputs($smtp, "QUIT\r\n"); fflush($smtp); fclose($smtp);
                $result['validation_status']   = 'invalid';
                $result['validation_response'] = $readableError2;
                $result['domain_status']       = 0;
                $result['raw_smtp_response']   = $rawError2;
                log_worker("✗ INVALID (on greylisting retry): $email on $host — $readableError2");
                return $result;
            }

            // Still temp-fail on retry — try next MX
            log_worker("Retry still temp-fail ($rCode2) for $email on $host — trying next MX");
            if ($rcpt2 !== false && !empty(trim($rcpt2))) $lastError = trim($rcpt2);
            fputs($smtp, "QUIT\r\n"); fflush($smtp); fclose($smtp);
            continue;
        }

        fputs($smtp, "QUIT\r\n");
        fflush($smtp);
        fclose($smtp);

        // Definitive invalid (5xx hard failure)
        if ($rCode == '550' || $rCode == '553' || $rCode == '554') {
            $hadHardFail = true;
            // Store raw but readable error - like ZeroBounce
            $rawError = trim($rcpt);
            $readableError = extract_readable_error($rawError, $rCode);
            
            $result['validation_status'] = 'invalid';
            $result['validation_response'] = $readableError;
            $result['domain_status'] = 0;
            $result['raw_smtp_response'] = $rawError; // Keep original for debugging
            
            log_worker("✗ INVALID: $email - " . $readableError);
            return $result;
        }

        // Other 4xx/5xx inconclusive responses — try next host
        log_worker("Inconclusive response $rCode from $host - trying next");
        if ($rCode !== null && $rCode[0] === '4') {
            $hadTempFail = true;
            if ($tempFailCode === null && !empty(trim($rcpt))) {
                $tempFailCode = $rCode;
                $tempFailMsg  = trim($rcpt);
            }
        }
        
        // Track the last error for reporting if all hosts fail
        if ($rcpt !== false && !empty(trim($rcpt))) {
            $lastError = trim($rcpt);
        }
    }
    
    // All MX hosts tried
    // If every attempt ended with a TEMPORARY rejection (4xx) and NOT a single
    // hard 5xx was seen, the email existence is UNCERTAIN — likely greylisting
    // or rate-limiting on corporate mail servers like relyonsoft.com.
    // Mark as 'unknown' so it is NOT incorrectly listed as invalid.
    if ($hadTempFail && !$hadHardFail) {
        $result['validation_status'] = 'unknown';
        if ($tempFailMsg) {
            $result['validation_response'] = extract_readable_error($tempFailMsg, $tempFailCode ?? '4xx');
            $result['raw_smtp_response']   = $tempFailMsg;
        } else {
            $result['validation_response'] = 'Temporary rejection by all MX hosts (greylisting/rate-limit) — email may be valid';
        }
        $result['domain_status'] = 0;
        log_worker("? UNKNOWN: $email — all MX servers gave temporary rejections (greylisting/rate-limit)");
        return $result;
    }

    // Hard failures or no response at all — genuinely invalid
    $result['validation_status'] = 'invalid';
    // Show the last actual error message (cleaned but readable)
    if ($lastError) {
        $result['validation_response'] = extract_readable_error($lastError, '550');
        $result['raw_smtp_response'] = $lastError; // Keep original
    } else {
        $result['validation_response'] = 'All MX hosts failed to respond';
    }
    $result['domain_status'] = 0;

    return $result;
}

/**
 * Detect catch-all domain (accepts any email)
 */
function detect_catchall($email, $domain, $host, $smtp = null) {
    if (SIP_DISABLE_CATCHALL_DETECTION) {
        return 0;
    }
    
    $closeSocket = false;
    if ($smtp === null) {
        // Open new connection for catch-all detection
        $smtp = @stream_socket_client("tcp://$host:25", $errNo, $errStr, 10);
        if (!$smtp) {
            return 0;
        }
        $closeSocket = true;
        
        stream_set_blocking($smtp, true);
        stream_set_timeout($smtp, 10);
        
        // Banner
        $banner = fgets($smtp, 4096);
        if (!$banner || substr($banner, 0, 3) !== '220') {
            if ($closeSocket) fclose($smtp);
            return 0;
        }
        
        // EHLO
        fputs($smtp, "EHLO server.payrollsoft.in\r\n");
        fflush($smtp);
        usleep(500000);
        fgets($smtp, 4096);
        
        // MAIL FROM
        fputs($smtp, "MAIL FROM:<validator@payrollsoft.in>\r\n");
        fflush($smtp);
        usleep(500000);
        fgets($smtp, 4096);
    }
    
    // Test with random addresses
    $allAccepted = true;
    for ($i = 0; $i < SIP_SMTP_CATCHALL_PROBES; $i++) {
        $rand = 'ca' . bin2hex(random_bytes(4));
        $probe = $rand . '@' . $domain;
        
        fputs($smtp, "RCPT TO:<$probe>\r\n");
        fflush($smtp);
        usleep(500000);
        
        $pr = fgets($smtp, 4096);
        $pCode = $pr ? substr($pr, 0, 3) : null;
        
        if (!in_array($pCode, ['250', '251'])) {
            $allAccepted = false;
            break;
        }
    }
    
    if ($closeSocket) {
        fputs($smtp, "QUIT\r\n");
        fflush($smtp);
        fclose($smtp);
    }
    
    return $allAccepted ? 1 : 0;
}

/**
 * ENTERPRISE-GRADE SMTP VERIFICATION - Complete validation (no retryable status)
 * Matches single_email_processor.php logic: tries parallel fast, then falls back to full SMTP
 */
function verifyEmailViaSMTP($email, $domain) {
    $PER_EMAIL_CAP  = 90;              // Hard wall: 90 s per email — allows private/corporate servers sufficient time
    $emailStartTime = microtime(true);

    $popularDomains = [
        'gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com', 'msn.com',
        'yahoo.com', 'yahoo.co.uk', 'yahoo.fr', 'yahoo.de', 'yahoo.in', 'ymail.com', 'rocketmail.com',
        'aol.com', 'protonmail.com', 'proton.me', 'icloud.com', 'me.com', 'mac.com',
        'zoho.com', 'mail.com', 'gmx.com', 'gmx.de', 'web.de', 'fastmail.com'
    ];
    $isPopularDomain = in_array(strtolower($domain), $popularDomains, true);
    
    $result = [
        'email' => $email,
        'domain' => $domain,
        'attempted' => false,
        'ip' => null,
        'validation_status' => 'invalid',
        'validation_response' => null,
        'domain_status' => 0,
        'domain_verified' => 1,
        'has_mx' => 0
    ];
    
    // Get MX hosts
    $mxHosts = [];
    if (getmxrr($domain, $hosts, $pri) && !empty($hosts)) {
        for ($i = 0; $i < count($hosts); $i++) {
            $mxHosts[] = rtrim($hosts[$i], '.');
        }
        $result['has_mx'] = 1;
    } else {
        $mxHosts[] = $domain;
    }
    
    if (empty($mxHosts)) {
        $result['validation_response'] = 'No MX or A records';
        $result['domain_verified'] = 0;
        return $result;
    }
    
    // TRY PARALLEL FAST MODE FIRST (3-10 seconds)
    $fastResult = smtp_parallel_fast($email, $mxHosts, 5, $isPopularDomain ? 20 : 35); // Increased timeout for private/corporate accuracy
    
    if ($fastResult['status'] === 'valid') {
        $host = $fastResult['host'] ?? 'unknown';
        // Resolve hostname to IP address
        $ipAddress = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
        
        $result['validation_status'] = 'valid';
        $result['validation_response'] = $ipAddress;
        $result['domain_status'] = 1;
        $result['ip'] = $ipAddress;
        return $result;
    }
    
    if ($fastResult['status'] === 'invalid') {
        // Check if the rejection was due to our IP being blocked/blacklisted
        // by a spam filter — if so, fall through to full SMTP for a real verdict
        $fastResp = strtolower($fastResult['response'] ?? '');
        $isIPBlock = (
            strpos($fastResp, 'spamhaus') !== false ||
            strpos($fastResp, 'blacklist') !== false ||
            strpos($fastResp, 'blocked') !== false ||
            strpos($fastResp, 'spam') !== false ||
            strpos($fastResp, 'denied') !== false ||
            strpos($fastResp, 'policy') !== false
        );
        
        if (!$isIPBlock) {
            // Genuine hard RCPT rejection — trust it immediately
            $host = $fastResult['host'] ?? 'unknown';
            $ipAddress = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
            $errorResponse = $fastResult['response'] ?? 'Email rejected by mail server';
            $errorCode = $fastResult['code'] ?? '5xx';
            $readableError = extract_readable_error($errorResponse, $errorCode);
            
            $result['validation_status'] = 'invalid';
            $result['validation_response'] = $readableError;
            $result['domain_status'] = 0;
            $result['ip'] = $ipAddress;
            $result['raw_smtp_response'] = $errorResponse;
            return $result;
        }
        // IP was blocked — fall through to smtp_verify_full for accurate result
        log_worker("Parallel fast blocked by spam filter for $email — falling back to full SMTP");
    }
    
    // PARALLEL INCONCLUSIVE — Fall back to FULL SMTP VERIFICATION
    // Compute how much of the 90 s per-email cap remains after parallel fast.
    $elapsed         = microtime(true) - $emailStartTime;
    $remainingBudget = (int) max(5, $PER_EMAIL_CAP - $elapsed);
    if ($elapsed >= $PER_EMAIL_CAP) {
        log_worker("Per-email cap ({$PER_EMAIL_CAP}s) already reached for $email — skipping full SMTP");
        $result['validation_status']   = 'invalid';
        $result['validation_response'] = 'SMTP timeout: per-email cap exceeded';
        return $result;
    }
    log_worker("Fast mode inconclusive for $email — full SMTP (budget: {$remainingBudget}s)");
    return smtp_verify_full($email, $domain, $mxHosts, $remainingBudget);
}

// Process emails
$validEmails = [];
$invalidEmails = [];
$emailDetails = [];
$processed = 0;
$validCount = 0;
$invalidCount = 0;
$BATCH_SIZE = 10; // Batch DB updates every 10 emails for real-time progress
$batchUpdates = ['valid' => [], 'invalid' => [], 'disposable' => [], 'excluded' => []];
$totalToProcess = count($emailsToProcess);

// Progress file written every 10 emails so the master cron can read it
$progressFile = $workerDir . "worker_{$workerId}_progress.txt";
@file_put_contents($progressFile, '0/' . $totalToProcess, LOCK_EX);

/**
 * Render a CLI progress bar on the SAME line (uses \r).
 */
function render_progress_bar(int $current, int $total, string $label = '', string $extra = ''): void {
    if (!ENABLE_DETAILED_LOGGING) return;
    $width  = 40;
    $pct    = $total > 0 ? $current / $total : 0;
    $filled = (int) round($width * $pct);
    $empty  = $width - $filled;
    $bar    = str_repeat("\xe2\x96\x88", $filled) . str_repeat("\xe2\x96\x91", $empty); // █░
    $pctStr = number_format($pct * 100, 1);
    $line   = "\r  {$label} [{$bar}] {$pctStr}% ({$current}/{$total}) {$extra}     ";
    echo $line;
    if (ob_get_level() > 0) { @ob_flush(); }
    @flush();
}

// ============================================================
// BATCH UPDATE FUNCTION - Critical for performance
// ============================================================
function executeBatchUpdates($conn, $batchUpdates, $workerIdFilter = null, $userIdFilter = null) {
    $totalUpdated = 0;

    // Build WHERE fragments that restrict updates to rows owned by this
    // specific server-worker AND this specific user.
    // - (worker_id = X OR worker_id IS NULL): also catch emails that were
    //   imported without a worker_id assignment so they don't stay pending.
    // - COALESCE(e.user_id, cl.user_id) = Y: prevent updating a DIFFERENT
    //   user's copy of the same raw_emailid.
    // For the user filter we need a LEFT JOIN with csv_list, so the UPDATE
    // uses multi-table syntax: UPDATE emails e LEFT JOIN csv_list cl ...
    $useJoin       = ($userIdFilter !== null);
    $tableClause   = $useJoin ? 'emails e LEFT JOIN csv_list cl ON e.csv_list_id = cl.id' : 'emails';
    $colPrefix     = $useJoin ? 'e.' : '';
    $workerWhere   = ($workerIdFilter !== null)
        ? ' AND (' . $colPrefix . 'worker_id = ' . intval($workerIdFilter) . ' OR ' . $colPrefix . 'worker_id IS NULL)'
        : '';
    $userWhere     = ($userIdFilter !== null)
        ? ' AND COALESCE(e.user_id, cl.user_id) = ' . intval($userIdFilter)
        : '';
    $rawCol        = $useJoin ? 'e.raw_emailid' : 'raw_emailid';
    
    // Process valid emails
    if (!empty($batchUpdates['valid'])) {
        foreach (array_chunk($batchUpdates['valid'], 500) as $chunk) {
            $cases = [];
            $emails = [];
            
            foreach ($chunk as $update) {
                $email = $conn->real_escape_string($update['email']);
                $status = $conn->real_escape_string($update['validation_status']);
                $response = $conn->real_escape_string($update['validation_response']);
                $domainStatus = intval($update['domain_status']);
                
                $emails[] = "'$email'";
                $cases['domain_status'][]     = "WHEN {$rawCol} = '$email' THEN $domainStatus";
                $cases['validation_status'][] = "WHEN {$rawCol} = '$email' THEN '$status'";
                $cases['validation_response'][] = "WHEN {$rawCol} = '$email' THEN '$response'";
            }
            
            $emailsList = implode(',', $emails);
            $sql = "UPDATE {$tableClause} SET
                {$colPrefix}domain_status = CASE " . implode(' ', $cases['domain_status']) . " END,
                {$colPrefix}validation_status = CASE " . implode(' ', $cases['validation_status']) . " END,
                {$colPrefix}domain_verified = 1,
                {$colPrefix}validation_response = CASE " . implode(' ', $cases['validation_response']) . " END,
                {$colPrefix}domain_processed = 1
                WHERE {$rawCol} IN ($emailsList){$workerWhere}{$userWhere}";
            
            $conn->query($sql);
            $totalUpdated += $conn->affected_rows;
        }
    }
    
    // Process invalid emails
    if (!empty($batchUpdates['invalid'])) {
        foreach (array_chunk($batchUpdates['invalid'], 500) as $chunk) {
            $cases = [];
            $emails = [];
            
            foreach ($chunk as $update) {
                $email = $conn->real_escape_string($update['email']);
                $status = isset($update['validation_status']) ? $conn->real_escape_string($update['validation_status']) : 'invalid';
                $response = $conn->real_escape_string($update['response'] ?? $update['validation_response'] ?? 'Invalid');
                
                $emails[] = "'$email'";
                $cases['validation_status'][] = "WHEN {$rawCol} = '$email' THEN '$status'";
                $cases['validation_response'][] = "WHEN {$rawCol} = '$email' THEN '$response'";
            }
            
            $emailsList = implode(',', $emails);
            $sql = "UPDATE {$tableClause} SET
                {$colPrefix}domain_status = 0,
                {$colPrefix}validation_status = CASE " . implode(' ', $cases['validation_status']) . " END,
                {$colPrefix}domain_verified = 1,
                {$colPrefix}validation_response = CASE " . implode(' ', $cases['validation_response']) . " END,
                {$colPrefix}domain_processed = 1
                WHERE {$rawCol} IN ($emailsList){$workerWhere}{$userWhere}";
            
            $conn->query($sql);
            $totalUpdated += $conn->affected_rows;
        }
    }
    
    // Process disposable emails
    if (!empty($batchUpdates['disposable'])) {
        $emails = array_map(function($u) use ($conn) {
            return "'" . $conn->real_escape_string($u['email']) . "'";
        }, $batchUpdates['disposable']);
        
        $emailsList = implode(',', $emails);
        $sql = "UPDATE {$tableClause} SET
            {$colPrefix}domain_status = 0,
            {$colPrefix}validation_status = 'disposable',
            {$colPrefix}domain_verified = 1,
            {$colPrefix}validation_response = 'Disposable/temporary email provider',
            {$colPrefix}domain_processed = 1
            WHERE {$rawCol} IN ($emailsList){$workerWhere}{$userWhere}";
        
        $conn->query($sql);
        $totalUpdated += $conn->affected_rows;
    }
    
    // Process excluded emails
    if (!empty($batchUpdates['excluded'])) {
        foreach (array_chunk($batchUpdates['excluded'], 500) as $chunk) {
            $cases = [];
            $emails = [];
            
            foreach ($chunk as $update) {
                $email = $conn->real_escape_string($update['email']);
                $response = $conn->real_escape_string($update['response']);
                
                $emails[] = "'$email'";
                $cases[] = "WHEN {$rawCol} = '$email' THEN '$response'";
            }
            
            $emailsList = implode(',', $emails);
            $sql = "UPDATE {$tableClause} SET
                {$colPrefix}domain_status = 1,
                {$colPrefix}validation_status = 'valid',
                {$colPrefix}domain_verified = 1,
                {$colPrefix}validation_response = CASE " . implode(' ', $cases) . " END,
                {$colPrefix}domain_processed = 1
                WHERE {$rawCol} IN ($emailsList){$workerWhere}{$userWhere}";
            
            $conn->query($sql);
            $totalUpdated += $conn->affected_rows;
        }
    }
    
    return $totalUpdated;
}

log_worker("Starting complete email validation loop (domain + SMTP)...");
log_worker("Total to process: {$totalToProcess}  |  Batch size: {$BATCH_SIZE}");

// Load exclusion lists once
$excludedAccounts = get_excluded_accounts($conn);
$excludedDomains  = get_excluded_domains_with_ips($conn);

// ── Pre-fetch which emails still need processing (single batch query) ──
// $pendingEmailsSet is null → guard is DISABLED (process everything).
// $pendingEmailsSet is []   → guard is ACTIVE but nothing is pending (all skip).
// $pendingEmailsSet is [email=>true, ...] → guard is ACTIVE.
// Using null as the "disabled" sentinel means a prepare() failure keeps the
// guard disabled and does NOT silently skip every email.
$pendingEmailsSet = null; // null = guard disabled
if (!empty($emailsToProcess) && $userId !== null && $dbWorkerId !== null) {
    $placeholders = implode(',', array_fill(0, count($emailsToProcess), '?'));
    $batchGuardSQL = "
        SELECT e.raw_emailid
        FROM emails e
        LEFT JOIN csv_list cl ON e.csv_list_id = cl.id
        WHERE e.raw_emailid IN ($placeholders)
          AND e.domain_processed = 0
          AND e.worker_id = ?
          AND COALESCE(e.user_id, cl.user_id) = ?
        GROUP BY e.raw_emailid
    ";
    $batchGuardStmt = $conn->prepare($batchGuardSQL);
    if ($batchGuardStmt) {
        $pendingEmailsSet = []; // guard ACTIVE — start with empty set
        $types  = str_repeat('s', count($emailsToProcess)) . 'ii';
        $params = array_values($emailsToProcess);
        $params[] = $dbWorkerId;
        $params[] = $userId;
        $batchGuardStmt->bind_param($types, ...$params);
        if ($batchGuardStmt->execute()) {
            $batchResult = $batchGuardStmt->get_result();
            while ($batchRow = $batchResult->fetch_assoc()) {
                $pendingEmailsSet[$batchRow['raw_emailid']] = true;
            }
            $batchResult->free();
        } else {
            log_worker("⚠ Pre-fetch execute failed: " . $batchGuardStmt->error . " — disabling guard");
            $pendingEmailsSet = null; // disable guard on execute failure
        }
        $batchGuardStmt->close();
    } else {
        log_worker("⚠ Pre-fetch prepare failed: " . $conn->error . " — disabling guard, all emails will be processed");
        // $pendingEmailsSet stays null → guard remains disabled
    }
    log_worker("Pre-fetch: " . ($pendingEmailsSet !== null ? count($pendingEmailsSet) : 'N/A (guard disabled)') . "/" . count($emailsToProcess) . " emails still pending");
}

$loopStartTime = time();

foreach ($emailsToProcess as $email) {
    $email = trim($email);
    if (empty($email)) continue;
    
    // Store original email for DB lookup
    $originalEmail = $email;

    // ── Safety guard: skip if already processed ──
    // Only active when $pendingEmailsSet !== null (pre-fetch succeeded).
    // Uses the pre-fetched set so we never return a domain_processed=1 row
    // from a DIFFERENT user who has the same address.
    if ($pendingEmailsSet !== null && !isset($pendingEmailsSet[$originalEmail])) {
        // Already done — skip silently (do not count as processed)
        continue;
    }
    
    // Normalize Gmail addresses
    $email = normalize_gmail($email);
    
    // Remove non-printable characters
    $email = preg_replace('/[^\x20-\x7E]/', '', $email);
    
    $domain = extractDomain($email);
    if (empty($domain)) {
        log_worker("Skipping invalid email: $email");
        continue;
    }
    
    // Extract account (local part)
    list($account, $domainPart) = explode('@', $email) + [null, null];
    
    // Validate account name
    if (!is_valid_account_name($account)) {
        $invalidEmails[] = $email;
        $invalidCount++;
        $batchUpdates['invalid'][] = [
            'email' => $originalEmail,
            'status' => 'invalid',
            'response' => 'Invalid account name'
        ];
        continue;
    }
    
    // Check disposable domains with comprehensive detection
    if (is_disposable_email($email)) {
        $invalidEmails[] = $email;
        $invalidCount++;
        $batchUpdates['disposable'][] = [
            'email' => $originalEmail,
            'status' => 'disposable',
            'response' => 'Disposable/temporary email provider'
        ];
        continue;
    }
    
    // Flag if domain is possibly a typo (will verify but override result later)
    $isPossiblyTypo = is_typo_domain($domain);
    
    // Check excluded accounts (noreply, postmaster, etc)
    if (in_array(strtolower($account), $excludedAccounts, true)) {
        $validEmails[] = $email;
        $validCount++;
        $batchUpdates['excluded'][] = [
            'email' => $originalEmail,
            'status' => 'valid',
            'response' => 'Excluded: Account'
        ];
        continue;
    }
    
    // Check excluded domains
    if (array_key_exists(strtolower($domain), $excludedDomains)) {
        $validEmails[] = $email;
        $validCount++;
        $excludedIp = $excludedDomains[strtolower($domain)];
        $batchUpdates['excluded'][] = [
            'email' => $originalEmail,
            'status' => 'valid',
            'response' => $excludedIp
        ];
        continue;
    }
    
    // Verify via SMTP with enterprise-grade metadata
    $result = verifyEmailViaSMTP($email, $domain);
    
    // Override result if domain is a typo - mark as invalid regardless of SMTP result
    if ($isPossiblyTypo) {
        $result['validation_status'] = 'invalid';
        $result['domain_status'] = 0;
        $result['validation_response'] = 'Typo domain: ' . $domain;
        log_worker("✗ TYPO DOMAIN: $email - domain: $domain (forced invalid)");
    }
    
    // Classify result (only valid or invalid - no retryable)
    $isValid = ($result['validation_status'] === 'valid' || $result['validation_status'] === 'catch-all');
    $isInvalid = !$isValid;
    
    // Store for BATCH DATABASE UPDATE
    if ($isValid) {
        $validEmails[] = $email;
        $validCount++;
        $batchUpdates['valid'][] = [
            'email'             => $originalEmail,
            'domain_status'     => $result['domain_status'],
            'validation_status' => $result['validation_status'],
            'domain_verified'   => $result['domain_verified'],
            'validation_response' => $result['validation_response']
        ];
        // Always log each email result to the log file
        log_email_processed($email, $result['validation_status'], $result['validation_response'] ?? 'N/A');
    } else {
        $invalidEmails[] = $email;
        $invalidCount++;
        $batchUpdates['invalid'][] = [
            'email'             => $originalEmail,
            'domain_status'     => $result['domain_status'],
            'validation_status' => $result['validation_status'],
            'domain_verified'   => $result['domain_verified'],
            'validation_response' => $result['validation_response']
        ];
        // Always log each email result to the log file
        log_email_processed($email, $result['validation_status'], $result['validation_response'] ?? 'N/A');
    }
    
    // Store details for aggregation
    $emailDetails[$email] = [
        'validation_status' => $result['validation_status'],
        'domain_status' => $result['domain_status'],
        'mx_ip' => $result['ip'],
        'has_mx' => $result['has_mx'],
        'validation_response' => $result['validation_response'],
        'domain_verified' => $result['domain_verified']
    ];
    
    $processed++;

    // Update progress file & render bar every 10 emails (and on the last one)
    if ($processed % 10 === 0 || $processed === $totalToProcess) {
        @file_put_contents($progressFile, $processed . '/' . $totalToProcess, LOCK_EX);
        render_progress_bar(
            $processed,
            $totalToProcess,
            "Worker {$workerId}:",
            "V:{$validCount} I:{$invalidCount}"
        );
    }

    // Execute batch updates periodically for performance
    if ($processed % $BATCH_SIZE === 0) {
        executeBatchUpdates($conn, $batchUpdates, $dbWorkerId, $userId);
        $batchUpdates = ['valid' => [], 'invalid' => [], 'disposable' => [], 'excluded' => []];
        $loopElapsed = max(1, time() - $loopStartTime);
        $rate = number_format((int) round($processed / $loopElapsed));
        $pct  = $totalToProcess > 0 ? round($processed / $totalToProcess * 100, 1) : 0;
        log_worker("  ↳ Batch committed | {$processed}/{$totalToProcess} ({$pct}%)  V:{$validCount} I:{$invalidCount}  {$rate}/s");
    }
}

// End the progress-bar line
echo "\n";

// Update progress file to 100% so master sees completion
@file_put_contents($progressFile, $totalToProcess . '/' . $totalToProcess, LOCK_EX);

// Execute remaining batch updates
if (!empty($batchUpdates['valid']) || !empty($batchUpdates['invalid']) || !empty($batchUpdates['disposable']) || !empty($batchUpdates['excluded'])) {
    log_worker("Executing final batch updates...");
    // Reconnect if needed — connection may have died during SMTP verification
    reconnect_db($conn);
    executeBatchUpdates($conn, $batchUpdates, $dbWorkerId, $userId);
}

log_worker("Loop completed. Writing final results...");

$loopElapsed = max(1, time() - $loopStartTime);
$finalRate   = number_format((int) round($processed / $loopElapsed));
log_worker("╔══════════════════════════════════════════╗");
log_worker("║          WORKER FINISHED                 ║");
log_worker("╚══════════════════════════════════════════╝");
log_worker("  Processed : $processed / $totalToProcess");
log_worker("  Valid     : $validCount");
log_worker("  Invalid   : $invalidCount");
log_worker("  Time      : " . gmdate('H:i:s', $loopElapsed) . " ({$loopElapsed}s)");
log_worker("  Avg speed : {$finalRate} emails/sec");

// Write final results
$results = [
    'worker_id' => $workerId,
    'valid' => $validEmails,
    'invalid' => $invalidEmails,
    'details' => $emailDetails,
    'processed' => $processed,
    'total' => count($emailsToProcess),
    'counts' => [
        'valid' => $validCount,
        'invalid' => $invalidCount
    ],
    'completed_at' => date('Y-m-d H:i:s')
];

$jsonData = json_encode($results, JSON_PRETTY_PRINT);
if ($jsonData === false) {
    log_worker("ERROR: JSON encoding failed: " . json_last_error_msg());
    exit(1);
}

log_worker("JSON encoded successfully: " . strlen($jsonData) . " bytes");

$outputFile = $workerDir . "worker_{$workerId}.json";
$bytesWritten = file_put_contents($outputFile, $jsonData);

if ($bytesWritten === false) {
    log_worker("ERROR: Failed to write results to $outputFile");
    exit(1);
}

log_worker("Final results written successfully: $bytesWritten bytes to $outputFile");
log_worker("Processed $processed emails: Valid=$validCount, Invalid=$invalidCount");

// ============================================================
// OPTIMIZED CSV_LIST PROGRESS UPDATE - Single efficient query
// ============================================================
log_worker("Updating csv_list progress with optimized batch query...");

try {
    // Reconnect if connection was lost during long SMTP processing
    reconnect_db($conn);

    // Single optimized query to update all affected lists
    if (!empty($emailsToProcess)) {
        $escapedEmails = array_map(function($e) use ($conn) {
            return "'" . $conn->real_escape_string($e) . "'";
        }, $emailsToProcess);
        $emailsInClause = implode(',', $escapedEmails);

        $updateSQL = "
            UPDATE csv_list cl
            INNER JOIN (
                SELECT 
                    e.csv_list_id,
                    COUNT(*) as total_in_list,
                    SUM(CASE WHEN e.domain_status = 1 AND e.domain_processed = 1 THEN 1 ELSE 0 END) as valid_count,
                    SUM(CASE WHEN e.domain_status = 0 AND e.domain_processed = 1 THEN 1 ELSE 0 END) as invalid_count,
                    SUM(CASE WHEN e.domain_processed = 1 THEN 1 ELSE 0 END) as processed_count
                FROM emails e
                WHERE e.csv_list_id IN (
                    SELECT DISTINCT csv_list_id FROM emails
                    WHERE raw_emailid IN ($emailsInClause) AND csv_list_id IS NOT NULL
                )
                GROUP BY e.csv_list_id
            ) stats ON cl.id = stats.csv_list_id
            SET 
                cl.valid_count = stats.valid_count,
                cl.invalid_count = stats.invalid_count,
                cl.status = CASE 
                    WHEN stats.processed_count >= stats.total_in_list AND stats.total_in_list > 0 THEN 'completed'
                    WHEN stats.processed_count > 0 THEN 'running'
                    ELSE cl.status
                END
        ";

        $updateResult = $conn->query($updateSQL);
        if ($updateResult) {
            $affectedRows = $conn->affected_rows;
            log_worker("✓ Updated $affectedRows csv_list record(s) with progress");
        } else {
            log_worker("⚠ Warning: csv_list update failed: " . $conn->error);
        }
    } else {
        log_worker("No emails to update in csv_list");
    }
} catch (Throwable $e) {
    log_worker("⚠ Warning: csv_list update exception: " . $e->getMessage());
}

log_worker("Worker completed successfully with complete domain + SMTP validation");

// Close the connection ourselves, then NULL it out so the db.php shutdown
// closure (which checks `if ($conn && $conn instanceof mysqli)`) skips its
// error_log("[DB] Campaign connection closed successfully") call.  That
// error_log writes to PHP stderr in CLI mode and causes PHP 8.1 to exit
// with code 255 instead of 0, which misleads the parent cron into counting
// this worker as failed.
try { @$conn->close(); } catch (Throwable $ignored) {}
$conn = null;
if (isset($conn_logs) && $conn_logs) {
    try { @$conn_logs->close(); } catch (Throwable $ignored) {}
    $conn_logs = null;
}
exit(0);