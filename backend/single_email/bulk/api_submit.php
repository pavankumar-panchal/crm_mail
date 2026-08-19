<?php
/**
 * POST /api/bulk/submit — HTTP entry point into the bulk validation pipeline.
 *
 * Accepts, in order of what's present:
 *   1. A file upload (multipart/form-data, field name "file") — plain list or real CSV.
 *   2. A raw JSON body: {"emails": ["a@x.com", "b@x.com"]} or {"email": "a@x.com, b@x.com"}
 *      (comma/semicolon/newline-separated string) or {"email": [...]} — matches the same raw-
 *      JSON-body style every other endpoint here already uses (/api/register, /api/single-email),
 *      for pasting a handful of addresses directly into a Postman body instead of uploading a file.
 *   3. A raw request body treated as a file — plain "one email per line" list or real CSV with an
 *      "email" column (header auto-detected, see queue_lib.php).
 * Queues it exactly like
 * submit_batch.php does (same shared bulk_queue_lines()), then launches N background
 * worker_batch.php processes so the batch starts processing immediately with no separate SSH
 * step — this is the one part of the pipeline that's genuinely new here, not just an HTTP
 * wrapper: bulk/bootstrap.php's CLI-only guard exists specifically because bulk jobs open
 * potentially millions of live SMTP connections and "has no business being reachable over HTTP
 * under any circumstances" for a request that WAITS on that work. This endpoint doesn't wait —
 * it queues, launches detached background processes, and returns immediately; the actual SMTP
 * traffic still only ever runs from CLI-spawned worker_batch.php processes, same as before.
 *
 * Bounded deliberately tighter than the CLI path: capped email count per upload and capped
 * worker count per request, both because this is a web-facing endpoint that can spawn OS
 * processes — the CLI scripts remain the right tool for a true many-million-row migration.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../oauth/validate_token.php';
require_once __DIR__ . '/queue_lib.php';
require_bearer();
$userId = require_verified_user($conn);

// Needed below for the worker log directory — normally defined by single_email_processor.php,
// which this file never requires (it doesn't need the validation engine itself, only the queue).
if (!defined('APP_ROOT_DIR')) define('APP_ROOT_DIR', dirname(__DIR__));

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'method_not_allowed']);
    exit;
}

// Same throttling philosophy as /api/register (routes/api.php) — this endpoint can spawn OS
// processes, so it needs its own limit independent of the general request rate limiting.
// Raised from the original 10/hour: MailPilot's own cron submits on a fixed schedule
// (currently 2 workers x 5/hour = 10/hour baseline demand) with zero headroom for manual
// runs, retries, or debugging on top of that — every manual `php single_email_bulk_bridge.php`
// competed with the cron for the same 10 slots and lost. 100/hour still bounds runaway
// process-spawning (each submission can launch up to 30 OS workers) while giving real
// working room above baseline cron demand.
if (!client_rate_limit_check($conn, "bulk_submit:user:$userId", 3600, 100)) {
    http_response_code(429);
    echo json_encode(['error' => 'rate_limited', 'message' => 'Too many bulk submissions. Please try again later.']);
    exit;
}

const MAX_BULK_EMAILS_PER_UPLOAD = 50000; // true many-million-row migrations should use the CLI path
// 30: raised from 10 after a real 13,711-email batch measured ~2.1s/domain at 3 workers (159
// minutes total) — that per-domain time is live SMTP round-trip latency, a network floor that
// more parallelism doesn't reduce, but running MORE domains at once proportionally cuts wall-clock
// time. 30 is also the point past which raising it further stops helping for any single-provider-
// heavy list anyway: Gmail/Microsoft are capped at 20 simultaneous connections regardless of
// worker count (smtp_provider_lock_acquire() in redis_cache.php) — extra workers beyond that just
// queue for a slot rather than doing more work in parallel.
const MAX_WORKERS_PER_REQUEST = 30;

// ── Resolve the input into a plain array of lines, whichever of the 3 forms was sent ──────────
// Materialized in memory rather than streamed — safe here specifically because this endpoint is
// already capped at MAX_BULK_EMAILS_PER_UPLOAD below; the CLI path (submit_batch.php) is what
// stays generator-based for genuinely unbounded files.
$lines = null;
$sourceName = 'upload.csv';
if (!empty($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK) {
    $sourceName = basename($_FILES['file']['name'] ?: 'upload.csv');
    $lines = iterator_to_array(bulk_lines_from_file($_FILES['file']['tmp_name']), false);
} elseif (!empty($_FILES['file']['error']) && $_FILES['file']['error'] !== UPLOAD_ERR_NO_FILE) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_upload', 'message' => 'File upload failed (code ' . $_FILES['file']['error'] . ')']);
    exit;
} else {
    $raw = file_get_contents('php://input');
    if (trim((string)$raw) === '') {
        http_response_code(400);
        echo json_encode(['error' => 'missing_file', 'message' => 'Upload a file as multipart/form-data field "file", send raw JSON {"emails": ["a@x.com", "b@x.com"]} (or {"email": "a@x.com, b@x.com"}), or send the CSV/list as the raw request body.']);
        exit;
    }

    // Content-Type deliberately decides how a decode failure is handled, not just whether decoding
    // is attempted: a client that explicitly sent application/json and got malformed JSON back
    // (e.g. an unescaped literal newline inside a string value — invalid per RFC 8259, a common
    // mistake) needs a clear error, not a silent reinterpretation as a raw email list — that
    // previously queued garbage lines like "{" and "\"email\":\"" as if they were addresses.
    $contentType = strtolower($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '');
    $looksLikeJson = strpos($contentType, 'json') !== false || (isset($raw[0]) && $raw[0] === '{');
    $decoded = json_decode($raw, true);

    if ($looksLikeJson && $decoded === null && json_last_error() !== JSON_ERROR_NONE) {
        http_response_code(400);
        echo json_encode([
            'error' => 'invalid_json',
            'message' => 'Malformed JSON body: ' . json_last_error_msg() . '. Common cause: a literal newline inside a string value — JSON strings must escape newlines as \n, not contain a raw line break. Either put all addresses on one line separated by commas, or send {"emails": ["a@x.com", "b@x.com"]} as an array instead.',
        ]);
        exit;
    }

    if (is_array($decoded) && (isset($decoded['emails']) || isset($decoded['email']))) {
        $field = $decoded['emails'] ?? $decoded['email'];
        // Accepts either a JSON array, or a single string with addresses separated by comma,
        // semicolon, and/or newlines (all three, so a value copy-pasted with any of those
        // separators — or a mix — just works, as long as the JSON itself is valid).
        $lines = is_array($field) ? array_map('strval', $field) : preg_split('/[,;\r\n]+/', (string)$field);
        $sourceName = 'json-body';
    } else {
        // Not JSON (or JSON without an email/emails key) — treat the raw body as a file, same as
        // the original plain-list/CSV-body behavior.
        $tmpPath = tempnam(sys_get_temp_dir(), 'bulk_upload_');
        file_put_contents($tmpPath, $raw);
        $lines = iterator_to_array(bulk_lines_from_file($tmpPath), false);
        @unlink($tmpPath);
    }
}

$listName = trim((string)($_POST['name'] ?? $sourceName));

// ── Pre-count so an oversized upload is rejected before anything gets queued ──────────────────
$lineCount = 0;
foreach ($lines as $line) {
    $t = trim((string)$line);
    if ($t === '' || $t[0] === '#') continue;
    $lineCount++;
}
if ($lineCount === 0) {
    http_response_code(400);
    echo json_encode(['error' => 'empty_file', 'message' => 'No email addresses found in the request.']);
    exit;
}
if ($lineCount > MAX_BULK_EMAILS_PER_UPLOAD) {
    http_response_code(413);
    echo json_encode([
        'error' => 'too_many_emails',
        'message' => "This endpoint accepts up to " . MAX_BULK_EMAILS_PER_UPLOAD . " emails per request (found $lineCount). For larger lists, use the CLI pipeline (bulk/submit_batch.php) directly on the server.",
    ]);
    exit;
}

// ── Queue it — identical logic/keys to the CLI path (bulk_create_batch_row + bulk_queue_lines
// live in queue_lib.php, required at the top of this file, shared with submit_batch.php) ──────
$batchId = (string) bulk_create_batch_row($conn, $userId, $listName, $sourceName);

$redis = get_redis();
$keys = bulk_redis_keys($batchId);
$redis->set($keys['status'], 'submitting');
$redis->set($keys['started_at'], (string)time());

$total = bulk_queue_lines($redis, $keys, $batchId, $lines);

// Sized to the batch when not explicitly requested — no point launching 30 workers for 5 emails,
// and a small batch should get as much parallelism as it can use: 30 emails queued -> 30 workers,
// each grabbing one domain-chunk and finishing in roughly one SMTP round-trip's worth of time
// instead of running through a fixed worker count sequentially. Caps out at
// MAX_WORKERS_PER_REQUEST regardless of batch size — see that constant's comment for why 30 is
// also close to where more workers stop helping for any single-provider-heavy list anyway.
$workerCount = isset($_POST['workers'])
    ? max(1, min(MAX_WORKERS_PER_REQUEST, (int)$_POST['workers']))
    : max(1, min(MAX_WORKERS_PER_REQUEST, $total));

$redis->set($keys['total'], (string)$total);
$redis->set($keys['status'], 'running');

$updStmt = $conn->prepare("UPDATE csv_list SET total_emails = ?, status = 'running' WHERE id = ?");
$updStmt->bind_param('ii', $total, $batchId);
$updStmt->execute();
$updStmt->close();

// ── Launch background workers ──────────────────────────────────────────────────────────────────
// A child spawned here inherits THIS request's process environment — including the DB_*/
// SMTP_EHLO_HOST/etc vars Apache's SetEnv already put there — which is exactly what a plain SSH
// shell does NOT get (SetEnv is Apache-only), so launching from here sidesteps that gap rather
// than needing a separate CLI-env fix.
$phpBin = getenv('BULK_PHP_CLI_BIN') ?: (PHP_BINDIR . '/php');
if (!is_executable($phpBin)) {
    foreach (['/usr/bin/php', '/usr/local/bin/php'] as $candidate) {
        if (is_executable($candidate)) { $phpBin = $candidate; break; }
    }
}
$workerScript = __DIR__ . '/worker_batch.php';
$logDir = APP_ROOT_DIR . '/storage/bulk_logs';
// 0777, not 0755: the spawned worker process needs to WRITE its log here, but it runs as
// whatever OS user the web server runs as (e.g. "daemon"), which is a different user than
// whoever owns this directory when it's created via CLI (submit_batch.php/launch_workers*.sh) —
// same cross-user-write problem logging.php's _log_append() already documents and works around
// with chmod(0666) after every write; this is that same fix applied to the directory itself.
if (!is_dir($logDir)) @mkdir($logDir, 0777, true);
@chmod($logDir, 0777);

// Some hardened hosting setups (confirmed on relyonmails2.com, a Plesk box) disable shell_exec/
// escapeshellarg entirely via php.ini's disable_functions — calling a disabled function in PHP 8
// is a fatal "Call to undefined function" Error, not a silent no-op, so this MUST be checked
// before calling either, not just before deciding whether launching worked.
$canSpawn = function_exists('shell_exec') && function_exists('escapeshellarg');
$launched = 0;
if ($canSpawn && is_executable($phpBin) && is_readable($workerScript)) {
    for ($i = 1; $i <= $workerCount; $i++) {
        $logFile = $logDir . "/batch_{$batchId}_apiworker_{$i}.log";
        $cmd = 'nohup ' . escapeshellarg($phpBin) . ' ' . escapeshellarg($workerScript)
             . ' --batch-id=' . (int)$batchId
             . ' --worker-name=' . escapeshellarg("api-worker-$i")
             . ' >> ' . escapeshellarg($logFile) . ' 2>&1 & echo $!';
        $pid = trim((string) shell_exec($cmd));
        if ($pid !== '' && ctype_digit($pid)) $launched++;
    }
}

$manualCmd = "php bulk/worker_batch.php --batch-id=$batchId";
$reasonNoLaunch = !$canSpawn
    ? 'process spawning is disabled on this server (shell_exec/escapeshellarg unavailable)'
    : (!is_executable($phpBin) ? 'no usable PHP CLI binary found on this server' : null);

send_bulk_json_response([
    'status'           => 'success',
    'batch_id'         => $batchId,
    'total_queued'     => $total,
    'workers_launched' => $launched,
    'worker_type'      => 'domain-grouped',
    'message'          => $launched > 0
        ? "Queued $total emails, $launched worker(s) started."
        : "Queued $total emails, but no workers could be auto-started" . ($reasonNoLaunch ? " ($reasonNoLaunch)" : '') . " — run manually: $manualCmd",
]);

// Local helper — routes/api.php's send_json() isn't in scope here (this file is required
// directly, not through the router), and this endpoint has its own response shape anyway.
function send_bulk_json_response($data, $code = 200)
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}
