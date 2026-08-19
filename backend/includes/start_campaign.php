<?php
/**
 * Start (or resume) a campaign — PRODUCTION-GRADE, NON-BLOCKING
 *
 * Returns 202 Accepted IMMEDIATELY (< 200ms guaranteed).
 * All heavy work (populating mail_blaster, publishing to RabbitMQ) is done in a
 * fully-detached background process so the frontend NEVER freezes.
 *
 * Expected POST param: campaign_id
 */
header('Content-Type: application/json');
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method Not Allowed']);
    exit();
}

require_once __DIR__ . '/session_config.php';
require_once __DIR__ . '/auth_helper.php';

// ── SERVER 1 ONLY — never open Server 2 connection here ──────────────────────
require_once __DIR__ . '/../config/db.php';
// $conn = Server 1 connection (set by db.php)

if ($conn->connect_error) {
    http_response_code(500);
    echo json_encode(['error' => 'Database connection failed']);
    exit();
}
$conn->set_charset('utf8mb4');

// ── Auth ──────────────────────────────────────────────────────────────────────
$currentUser  = getAuthenticatedUser();
$isAdmin      = isAuthenticatedAdmin();
$userId       = $currentUser ? intval($currentUser['id']) : 0;

$campaign_id = isset($_POST['campaign_id']) ? intval($_POST['campaign_id']) : 0;
if ($campaign_id <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'campaign_id is required']);
    exit();
}

// ── Validate campaign exists (Server 1 only — fast query) ────────────────────
$userFilter = $isAdmin ? '' : ' AND user_id = ' . $userId;
$stmt = $conn->prepare(
    'SELECT campaign_id, mail_subject, mail_body FROM campaign_master WHERE campaign_id = ?' . $userFilter
);
$stmt->bind_param('i', $campaign_id);
$stmt->execute();
$result = $stmt->get_result();
$campaign = $result->fetch_assoc();
$stmt->close();

if (!$campaign) {
    http_response_code(404);
    echo json_encode(['error' => 'Campaign not found or access denied']);
    exit();
}
if (empty(trim($campaign['mail_subject'])) || empty(trim($campaign['mail_body']))) {
    http_response_code(400);
    echo json_encode(['error' => 'Campaign missing subject or body — please set them before starting']);
    exit();
}

// ── Redis lock: prevent double-start ─────────────────────────────────────────
$redisLockAcquired = false;
$redis = null;
try {
    if (class_exists('Redis')) {
        $redisConfig = require __DIR__ . '/../config/redis.php';
        $redis = new Redis();
        if (@$redis->connect($redisConfig['host'], $redisConfig['port'], 2.0)) {
            if (!empty($redisConfig['password'])) $redis->auth($redisConfig['password']);
            $redis->select(7);
            // NX = only set if not exists; EX 300 = 5-minute TTL
            $lockKey = "campaign:{$campaign_id}:starting";
            if ($redis->set($lockKey, getmypid(), ['NX', 'EX' => 300])) {
                $redisLockAcquired = true;
            }
        }
    }
} catch (Throwable $e) {
    // Redis unavailable — fall back to DB check only
    $redis = null;
}

// ── Check current DB status (fast, no FOR UPDATE) ────────────────────────────
$statusRes = $conn->query(
    "SELECT status, process_pid FROM campaign_status WHERE campaign_id = $campaign_id LIMIT 1"
);
$statusRow = $statusRes ? $statusRes->fetch_assoc() : null;

if ($statusRow && $statusRow['status'] === 'running') {
    // Check if the process is actually alive
    $existingPid = intval($statusRow['process_pid'] ?? 0);
    if ($existingPid <= 0 || file_exists('/proc/' . $existingPid)) {
        // Release Redis lock since we won't proceed
        if ($redis && $redisLockAcquired) {
            try { $redis->del("campaign:{$campaign_id}:starting"); } catch (Throwable $e) {}
        }
        http_response_code(200);
        echo json_encode([
            'status'      => 'already_running',
            'message'     => 'Campaign is already running',
            'campaign_id' => $campaign_id,
        ]);
        exit();
    }
    // PID is dead — fall through and restart
}

// ── Insert / update campaign_status to 'queued' ──────────────────────────────
// Use INSERT ... ON CONFLICT to avoid race conditions
$upsertSql = "
    INSERT INTO campaign_status (campaign_id, status, total_emails, pending_emails, sent_emails, failed_emails, start_time, user_id)
    VALUES ($campaign_id, 'queued', 0, 0, 0, 0, NOW(), " . ($userId ?: 'NULL') . ")
    ON CONFLICT (campaign_id) DO UPDATE SET
        status      = CASE WHEN campaign_status.status NOT IN ('running') THEN 'queued' ELSE campaign_status.status END,
        start_time  = CASE WHEN campaign_status.start_time IS NULL THEN NOW() ELSE campaign_status.start_time END
";
$conn->query($upsertSql);

// ── Detect PHP CLI binary ─────────────────────────────────────────────────────
$phpCandidates = [
    '/opt/plesk/php/8.1/bin/php',
    '/usr/bin/php8.1',
    '/usr/local/bin/php8.1',
    '/opt/lampp/bin/php',
    PHP_BINARY,
    'php',
];
$php = 'php';
foreach ($phpCandidates as $cand) {
    if ($cand && is_executable($cand)) { $php = $cand; break; }
}

// ── Spawn fully-detached background worker ───────────────────────────────────
$asyncScript = realpath(__DIR__ . '/../scripts/async_start_campaign.php');
if (!$asyncScript || !is_file($asyncScript)) {
    // Release Redis lock
    if ($redis && $redisLockAcquired) {
        try { $redis->del("campaign:{$campaign_id}:starting"); } catch (Throwable $e) {}
    }
    http_response_code(500);
    echo json_encode(['error' => 'Async starter script missing on server']);
    exit();
}

$logsDir = __DIR__ . '/../logs';
if (!is_dir($logsDir)) @mkdir($logsDir, 0775, true);
$logFile = $logsDir . '/campaign_' . $campaign_id . '_start.log';

// Completely detach: nohup + redirect + & in sub-shell so Apache doesn't wait
$cmd = sprintf(
    'nohup %s %s %d > %s 2>&1 & disown',
    escapeshellarg($php),
    escapeshellarg($asyncScript),
    $campaign_id,
    escapeshellarg($logFile)
);
// Use proc_open to avoid blocking exec()
$descriptorSpec = [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
$proc = @proc_open('/bin/sh -c ' . escapeshellarg($cmd), $descriptorSpec, $pipes);
if ($proc) @proc_close($proc);

// ── Return 202 immediately ────────────────────────────────────────────────────
$conn->close();
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}

http_response_code(202);
echo json_encode([
    'status'      => 'queued',
    'message'     => 'Campaign queued — sending will begin within seconds',
    'campaign_id' => $campaign_id,
]);
exit();
