<?php
// Minimal Router for email verification and Google OAuth
require_once __DIR__ . '/../config/db.php';
// Needed for resolve_mx()'s domain_dns_cache-backed lookup, used by the register handler below
// instead of a raw uncached getmxrr() call.
require_once __DIR__ . '/../includes/modules/logging.php';
require_once __DIR__ . '/../includes/modules/redis_cache.php';
require_once __DIR__ . '/../includes/modules/cache.php';
require_once __DIR__ . '/../includes/modules/dns_resolution.php';

function send_json($data, $code = 200)
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

function normalizeEmail($email)
{
    $email = urldecode(trim((string)$email));
    if (stripos($email, '@gamil.com') !== false) {
        $email = str_ireplace('@gamil.com', '@gmail.com', $email);
    }
    return $email;
}

$endpoint = $_GET['endpoint'] ?? null;
$fullPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
// Normalize script name and directory for robust base stripping
$scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME']);
$scriptDir = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');

// Derive request path by removing either the script path (index.php) or its directory
$request = $fullPath;
// Prefer removing exact script path if present
if (strpos($request, $scriptName) === 0) {
    $request = substr($request, strlen($scriptName));
} elseif ($scriptDir !== '' && $scriptDir !== '/' && strpos($request, $scriptDir) === 0) {
    // Fall back to removing just the directory (when index.php is omitted in URL)
    $request = substr($request, strlen($scriptDir));
}
// Clean and normalize
$request = preg_replace('/\?.*/', '', $request);
$request = rtrim($request, '/');
$method = $_SERVER['REQUEST_METHOD'];

// Creates the oauth_clients row backing a token bucket (client_id) if it doesn't exist yet.
function ensure_oauth_client($conn, $client_id, $name)
{
    $stmt = $conn->prepare('SELECT id FROM oauth_clients WHERE client_id = ? LIMIT 1');
    $stmt->bind_param('s', $client_id);
    $stmt->execute();
    $exists = (bool)$stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($exists) return;

    // This bucket's secret is randomly generated and thrown away right here — nothing is ever
    // given the plaintext to authenticate with, and this is the only place these auto-provisioned
    // per-user buckets are created (real developer clients go through oauth/create_client.php,
    // whose own secrets DO get checked via password_verify() in oauth/token.php and must stay on
    // bcrypt). Bcrypt's whole purpose is resisting a real verification-guessing attack, which
    // can't happen against a hash nothing ever compares to — measured at ~55ms per call, called
    // up to 3x per registration, for a value with no security property to protect. A fast hash
    // still satisfies the NOT NULL column with zero attacker-relevant difference.
    $dummySecret = hash('sha256', bin2hex(random_bytes(16)));
    $ins = $conn->prepare('INSERT INTO oauth_clients (client_id, client_secret_hash, name) VALUES (?,?,?)');
    $ins->bind_param('sss', $client_id, $dummySecret, $name);
    $ins->execute();
    $ins->close();
}

// Extracted: email-only registration handler used by both query param endpoint and short path
function handle_register()
{
    global $conn;
    $rawBody = file_get_contents('php://input');
    $input = json_decode($rawBody, true);
    if (trim($rawBody) !== '' && json_last_error() !== JSON_ERROR_NONE) {
        send_json(['status' => 'error', 'message' => 'Malformed JSON body: ' . json_last_error_msg()], 400);
    }
    $input = is_array($input) ? $input : [];
    $email = normalizeEmail($input['email'] ?? '');
    $name = trim($input['name'] ?? '');
    if (!$email) send_json(['status' => 'error', 'message' => 'Email is required'], 400);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) send_json(['status' => 'error', 'message' => 'Invalid email'], 400);

    // Rate limit registrations per IP — register→verify is two trivial self-service calls, so
    // without this an automated script could farm unlimited API tokens for free. 5/hour is
    // generous for a human retrying manually, tight enough to block automated farming.
    // Local/private IPs (loopback, LAN) are exempt — that's dev/testing traffic (Postman, this
    // machine's own test tooling), not the public-internet farming path this limit defends
    // against, and repeatedly hitting it while iterating locally has no security value.
    // Also exempt when the request's source IP matches this server's OWN public IP
    // (SERVER_ADDR) — on a server calling its own public hostname (test_ui.php's self-provisioning
    // curl, or manual testing against the live domain from the box itself), the source address
    // shows up as the server's real public IP, not a private/loopback range, so the check above
    // alone doesn't catch it. Confirmed live on relyonmails2.com: test_ui.php's self-registration
    // got rate-limited under "register:<the server's own public IP>" after normal repeated testing.
    $regIp = get_request_client_ip() ?? 'unknown';
    $isSelfCall = $regIp === 'unknown' || $regIp === '::1'
        || filter_var($regIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
        || (!empty($_SERVER['SERVER_ADDR']) && $regIp === $_SERVER['SERVER_ADDR']);
    if (!$isSelfCall && !client_rate_limit_check($conn, "register:$regIp", 3600, 5)) {
        send_json(['status' => 'error', 'message' => 'Too many registration attempts. Please try again later.'], 429);
    }

    // Ensure users.email_verified column exists (tinyint default 0) - add only if missing
    try {
        $colRes = $conn->query("SELECT column_name FROM information_schema.columns WHERE table_name = 'users' AND column_name = 'email_verified'");
        if ($colRes && $colRes->num_rows === 0) {
            $conn->query("ALTER TABLE users ADD COLUMN email_verified SMALLINT NOT NULL DEFAULT 0");
        }
    } catch (Throwable $e) {}

    // Ensure users.register_ip exists to record registration IP (VARCHAR(45) for IPv4/IPv6)
    $hasRegisterIp = false;
    try {
        $colRes2 = $conn->query("SELECT column_name FROM information_schema.columns WHERE table_name = 'users' AND column_name = 'register_ip'");
        if ($colRes2 && $colRes2->num_rows > 0) $hasRegisterIp = true;
        else {
            if ($conn->query("ALTER TABLE users ADD COLUMN register_ip VARCHAR(45) DEFAULT NULL")) {
                $hasRegisterIp = true;
            }
        }
    } catch (Throwable $e) {}

    // Resolve email domain to an IP (prefer MX host A/AAAA, fallback to domain A). Uses the same
    // domain_dns_cache-backed resolve_mx() the validation engine uses (3-month TTL) instead of a
    // raw uncached getmxrr() call — that raw call measured ~90-100ms per registration REGARDLESS
    // of whether the domain had already been resolved a thousand times elsewhere in the app,
    // nearly half of this endpoint's total response time for the common case (gmail.com, other
    // already-cached domains) of registering with a domain this app already knows about.
    $emailDomain = strtolower(trim(substr(strrchr($email, '@'), 1) ?: ''));
    $primaryDomainIp = null;
    if ($emailDomain !== '') {
        foreach (resolve_mx($conn, $emailDomain) as $host) {
            $ips = @gethostbynamel($host);
            if ($ips && is_array($ips) && count($ips) > 0) { $primaryDomainIp = $ips[0]; break; }
        }
        if ($primaryDomainIp === null) {
            $ips = @gethostbynamel($emailDomain);
            if ($ips && is_array($ips) && count($ips) > 0) $primaryDomainIp = $ips[0];
        }
    }

    // Check if user exists
    $stmt = $conn->prepare("SELECT id, email_verified, register_ip FROM users WHERE email = ?");
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($row = $res->fetch_assoc()) {
        $userId = (int)$row['id'];
        if (!empty($primaryDomainIp) && $hasRegisterIp) {
            $upd = $conn->prepare("UPDATE users SET register_ip = ? WHERE id = ? AND (register_ip IS NULL OR register_ip = '' OR register_ip = '::1' OR register_ip LIKE '127.%')");
            if ($upd) { $upd->bind_param('si', $primaryDomainIp, $userId); $upd->execute(); $upd->close(); }
        }
    } else {
        if ($name === '') { $name = strstr($email, '@', true) ?: 'User'; }
        // This app has no password-login flow — confirmed no password_verify() call anywhere
        // checks users.password — it's a random throwaway value satisfying a NOT NULL column,
        // same reasoning as ensure_oauth_client()'s dummy secret above. Bcrypt (~55ms) buys
        // nothing here since nothing ever verifies against it.
        $placeholderPassword = bin2hex(random_bytes(16));
        $hashed = hash('sha256', $placeholderPassword);
        // get client IP
        $client_ip = null; $keys = ['HTTP_CLIENT_IP','HTTP_X_FORWARDED_FOR','HTTP_X_FORWARDED','HTTP_X_CLUSTER_CLIENT_IP','HTTP_FORWARDED_FOR','HTTP_FORWARDED','REMOTE_ADDR'];
        foreach ($keys as $k) { if (!empty($_SERVER[$k])) { $val = $_SERVER[$k]; if ($k==='HTTP_X_FORWARDED_FOR' && strpos($val, ',')!==false) $val = trim(explode(',', $val)[0]); if (filter_var($val, FILTER_VALIDATE_IP)) { $client_ip = $val; break; } } }
        $register_ip_to_store = $primaryDomainIp ?? $client_ip;
        if ($hasRegisterIp) {
            $stmtIns = $conn->prepare("INSERT INTO users (name,email,password,register_ip) VALUES (?,?,?,?)");
            $stmtIns->bind_param('ssss', $name, $email, $hashed, $register_ip_to_store);
        } else {
            $stmtIns = $conn->prepare("INSERT INTO users (name,email,password) VALUES (?,?,?)");
            $stmtIns->bind_param('sss', $name, $email, $hashed);
        }
        if (!$stmtIns->execute()) { send_json(['status' => 'error', 'message' => 'Registration failed'], 500); }
        $userId = $stmtIns->insert_id; $stmtIns->close();
    }
    $stmt->close();

    // Generate tokens
    // Backward compatible oauth_code (non-expiring) and new access + refresh tokens
    $oauth_code = bin2hex(random_bytes(24));
    $token_hash = hash('sha256', $oauth_code);
    $client_id = 'verify:user:' . $userId; // legacy token bucket for verification
    // New API tokens
    $access_token = bin2hex(random_bytes(24));
    $access_hash = hash('sha256', $access_token);
    $access_client = 'api:user:' . $userId;
    $access_ttl = 86400; // 24 hour
    $access_expires_at = time() + $access_ttl;
    $refresh_token = bin2hex(random_bytes(32));
    $refresh_hash = hash('sha256', $refresh_token);
    $refresh_client = 'refresh:user:' . $userId;
    $refresh_expires = time() + (30 * 24 * 3600); // 30 days
    $verify_expires_at = 0; // keep legacy oauth_code non-expiring

    // Ensure an oauth_clients row exists for each token bucket (verify/access/refresh) —
    // previously three near-identical copy-pasted blocks, one per client type.
    ensure_oauth_client($conn, $client_id, 'Email Verify for user ' . $userId);
    ensure_oauth_client($conn, $access_client, 'API Access for user ' . $userId);
    ensure_oauth_client($conn, $refresh_client, 'API Refresh for user ' . $userId);

    // Remove previous tokens and insert new ones (legacy verify + new access + refresh)
    foreach ([$client_id, $access_client, $refresh_client] as $cid) {
        $del = $conn->prepare('DELETE FROM oauth_access_tokens WHERE client_id = ?');
        $del->bind_param('s', $cid); $del->execute(); $del->close();
    }

    // Insert with optional columns
    $canStoreEmail = false; $canStoreIp = false;
    try { $colTok = $conn->query("SELECT column_name FROM information_schema.columns WHERE table_name = 'oauth_access_tokens' AND column_name = 'client_email'"); if ($colTok && $colTok->num_rows > 0) $canStoreEmail = true; } catch (Throwable $e) {}
    try { $colTok2 = $conn->query("SELECT column_name FROM information_schema.columns WHERE table_name = 'oauth_access_tokens' AND column_name = 'client_ip'"); if ($colTok2 && $colTok2->num_rows > 0) $canStoreIp = true; } catch (Throwable $e) {}

    if ($canStoreEmail && $canStoreIp) {
        $insTok = $conn->prepare('INSERT INTO oauth_access_tokens (access_token_hash, client_id, expires_at, client_ip, client_email) VALUES (?,?,?,?,?)');
        if ($insTok) {
            $ipForTok = $primaryDomainIp ?? null;
            if ($ipForTok === null) {
                $keysTok = ['HTTP_CLIENT_IP','HTTP_X_FORWARDED_FOR','HTTP_X_FORWARDED','HTTP_X_CLUSTER_CLIENT_IP','HTTP_FORWARDED_FOR','HTTP_FORWARDED','REMOTE_ADDR'];
                foreach ($keysTok as $k) { if (!empty($_SERVER[$k])) { $val = $_SERVER[$k]; if ($k==='HTTP_X_FORWARDED_FOR' && strpos($val, ',')!==false) $val = trim(explode(',', $val)[0]); if (filter_var($val, FILTER_VALIDATE_IP)) { $ipForTok = $val; break; } } }
            }
            $insTok->bind_param('ssiss', $token_hash, $client_id, $verify_expires_at, $ipForTok, $email);
            if (!$insTok->execute()) {
                $insTok->close();
                $insTok2 = $conn->prepare('INSERT INTO oauth_access_tokens (access_token_hash, client_id, expires_at) VALUES (?,?,?)');
                if ($insTok2) { $insTok2->bind_param('ssi', $token_hash, $client_id, $verify_expires_at); if (!$insTok2->execute()) { send_json(['status' => 'error', 'message' => 'Could not create verification code'], 500);} $insTok2->close(); }
                else { send_json(['status' => 'error', 'message' => 'Could not create verification code'], 500); }
            } else { $insTok->close(); }
        } else {
            $insTok2 = $conn->prepare('INSERT INTO oauth_access_tokens (access_token_hash, client_id, expires_at) VALUES (?,?,?)');
            if ($insTok2) { $insTok2->bind_param('ssi', $token_hash, $client_id, $verify_expires_at); if (!$insTok2->execute()) { send_json(['status' => 'error', 'message' => 'Could not create verification code'], 500);} $insTok2->close(); }
            else { send_json(['status' => 'error', 'message' => 'Could not create verification code'], 500); }
        }
    } elseif ($canStoreEmail && !$canStoreIp) {
        $insTok = $conn->prepare('INSERT INTO oauth_access_tokens (access_token_hash, client_id, expires_at, client_email) VALUES (?,?,?,?)');
        if ($insTok) { $insTok->bind_param('ssis', $token_hash, $client_id, $verify_expires_at, $email); if (!$insTok->execute()) { $insTok->close(); $insTok2 = $conn->prepare('INSERT INTO oauth_access_tokens (access_token_hash, client_id, expires_at) VALUES (?,?,?)'); if ($insTok2) { $insTok2->bind_param('ssi', $token_hash, $client_id, $verify_expires_at); if (!$insTok2->execute()) { send_json(['status'=>'error','message'=>'Could not create verification code'],500);} $insTok2->close(); } else { send_json(['status'=>'error','message'=>'Could not create verification code'],500);} } else { $insTok->close(); } }
        else { $insTok2 = $conn->prepare('INSERT INTO oauth_access_tokens (access_token_hash, client_id, expires_at) VALUES (?,?,?)'); if ($insTok2) { $insTok2->bind_param('ssi', $token_hash, $client_id, $expires_at); if (!$insTok2->execute()) { send_json(['status'=>'error','message'=>'Could not create verification code'],500);} $insTok2->close(); } else { send_json(['status'=>'error','message'=>'Could not create verification code'],500);} }
    } else {
        $insTok2 = $conn->prepare('INSERT INTO oauth_access_tokens (access_token_hash, client_id, expires_at) VALUES (?,?,?)');
        if ($insTok2) { $insTok2->bind_param('ssi', $token_hash, $client_id, $verify_expires_at); if (!$insTok2->execute()) { send_json(['status'=>'error','message'=>'Could not create verification code'],500);} $insTok2->close(); }
        else { send_json(['status'=>'error','message'=>'Could not create verification code'],500); }
    }

    // Insert access token (expiring)
    $insAcc = $conn->prepare('INSERT INTO oauth_access_tokens (access_token_hash, client_id, expires_at) VALUES (?,?,?)');
    if ($insAcc) { $insAcc->bind_param('ssi', $access_hash, $access_client, $access_expires_at); $insAcc->execute(); $insAcc->close(); }
    // Insert refresh token (longer expiry)
    $insRef = $conn->prepare('INSERT INTO oauth_access_tokens (access_token_hash, client_id, expires_at) VALUES (?,?,?)');
    if ($insRef) { $insRef->bind_param('ssi', $refresh_hash, $refresh_client, $refresh_expires); $insRef->execute(); $insRef->close(); }

    send_json([
        'status' => 'success',
        'message' => 'Registered',
        'oauth_code' => $oauth_code, // legacy
        'access_token' => $access_token,
        'token_type' => 'Bearer',
        'expires_in' => $access_ttl,
        'refresh_token' => $refresh_token
    ]);
}

// Query param endpoints (backward compatibility)
if ($method === 'POST' && $endpoint === 'register') { handle_register(); }
if ($method === 'POST' && $endpoint === 'verify-email') { require __DIR__ . '/../public/verify_user_email.php'; }

try {
    switch (true) {
        case ($request === '/api/health' && $method === 'GET'):
            // Unauthenticated by design (standard for uptime monitors / load balancer probes).
            // Reveals no data — only whether the DB and its core tables are reachable.
            $checks = [];
            $healthy = true;

            $checks['database'] = $conn->ping() ? 'ok' : 'unreachable';
            if ($checks['database'] !== 'ok') $healthy = false;

            foreach (['users', 'emails', 'oauth_access_tokens', 'validation_cache', 'domain_dns_cache'] as $tbl) {
                $r = @$conn->query("SELECT 1 FROM $tbl LIMIT 1");
                $checks["table_$tbl"] = ($r !== false) ? 'ok' : 'missing_or_error';
                if ($r === false) $healthy = false;
            }

            $retryRes = @$conn->query("SELECT COUNT(*) AS c FROM smtp_retry_queue WHERE final_status IS NULL");
            $checks['pending_retries'] = $retryRes ? (int)$retryRes->fetch_assoc()['c'] : null;

            send_json([
                'status' => $healthy ? 'ok' : 'degraded',
                'checks' => $checks,
                'timestamp' => date('c'),
            ], $healthy ? 200 : 503);
            break;
        case ($request === '/api/metrics' && $method === 'GET'):
            // Bearer-protected (unlike /api/health) — this reveals request volume, which
            // /api/health deliberately doesn't. Any valid token can read it; there's no
            // per-tenant metrics scoping in this system, so that's the natural boundary here.
            require __DIR__ . '/../oauth/validate_token.php';
            require_bearer();
            ensure_request_metrics_table($conn);

            $windowMin = max(1, min(1440, (int)($_GET['window_minutes'] ?? 60)));
            // $windowMin is clamped to a validated int range above, safe to interpolate directly.
            // MySQL's DATE_SUB(NOW(), INTERVAL n MINUTE) has no matching function name in
            // Postgres, which instead does interval arithmetic directly on NOW().
            $sinceExpr = db_is_pg($conn)
                ? "NOW() - ($windowMin * INTERVAL '1 minute')"
                : "DATE_SUB(NOW(), INTERVAL $windowMin MINUTE)";
            $agg = $conn->query(
                "SELECT COUNT(*) AS total, SUM(cache_hit) AS cache_hits,
                        SUM(CASE WHEN status IN ('error','rate_limited') THEN 1 ELSE 0 END) AS errors,
                        AVG(duration_ms) AS avg_ms, MAX(duration_ms) AS max_ms
                 FROM request_metrics
                 WHERE endpoint = 'single-email' AND created_at > $sinceExpr"
            )->fetch_assoc();

            $total = (int)($agg['total'] ?? 0);
            $p95 = null;
            if ($total > 0) {
                // Percentile computed in PHP (fetch + sort) rather than SQL — this table's
                // realistic row count per window doesn't need a database-side percentile function,
                // and not every MySQL/MariaDB version this runs on has PERCENTILE_CONT anyway.
                $durRes = $conn->query(
                    "SELECT duration_ms FROM request_metrics
                     WHERE endpoint = 'single-email' AND created_at > $sinceExpr
                     ORDER BY duration_ms ASC"
                );
                $durations = [];
                while ($row = $durRes->fetch_assoc()) $durations[] = (int)$row['duration_ms'];
                $p95Index = (int)floor(0.95 * (count($durations) - 1));
                $p95 = $durations[$p95Index] ?? null;
            }

            send_json([
                'window_minutes'    => $windowMin,
                'total_requests'    => $total,
                'cache_hit_rate'    => $total > 0 ? round(($agg['cache_hits'] ?? 0) / $total, 4) : null,
                'error_rate'        => $total > 0 ? round(($agg['errors'] ?? 0) / $total, 4) : null,
                'avg_duration_ms'   => $agg['avg_ms'] !== null ? round((float)$agg['avg_ms'], 1) : null,
                'p95_duration_ms'   => $p95,
                'max_duration_ms'   => $agg['max_ms'] !== null ? (int)$agg['max_ms'] : null,
            ]);
            break;
        case ($request === '/api/register' && $method === 'POST'):
            // Short path for email-only registration
            handle_register();
            break;
        case ($request === '/api/verify-email' && $method === 'POST'):
            require __DIR__ . '/../public/verify_user_email.php';
            break;
        case ($request === '/api/single-email' && $method === 'POST'):
            // Protected
            require __DIR__ . '/../oauth/validate_token.php';
            require_bearer();
            require __DIR__ . '/../includes/single_email_processor.php';
            break;
        case ($request === '/api/single-email'):
            // protect single-email with bearer token
            require __DIR__ . '/../oauth/validate_token.php';
            require_bearer();
            require __DIR__ . '/../includes/single_email_processor.php';
            break;
        case ($request === '/api/bulk/submit' && $method === 'POST'):
            // Auth (Bearer + email_verified) handled inside — this file is required directly,
            // not through handle_register()-style helpers in this router, since it has its own
            // multipart-upload handling and response shape.
            require __DIR__ . '/../bulk/api_submit.php';
            break;
        case ($request === '/api/bulk/status' && $method === 'GET'):
            require __DIR__ . '/../bulk/api_status.php';
            break;
        case ($request === '/api/bulk/results' && $method === 'GET'):
            require __DIR__ . '/../bulk/api_results.php';
            break;
        case ($request === '/api/auth/google/start' && $method === 'GET'):
            require __DIR__ . '/../oauth/google_start.php';
            break;
        case ($request === '/api/auth/google/callback' && $method === 'GET'):
            require __DIR__ . '/../oauth/google_callback.php';
            break;
        case ($request === '/api/token/refresh' && $method === 'POST'):
            // Simple refresh: takes refresh_token, issues new access token
            require_once __DIR__ . '/../config/db.php';
            $body = json_decode(file_get_contents('php://input'), true) ?: [];
            $refresh = isset($body['refresh_token']) ? trim($body['refresh_token']) : '';
            if ($refresh === '') send_json(['error' => 'invalid_request', 'message' => 'refresh_token required'], 400);
            $hash = hash('sha256', $refresh);
            $stmt = $conn->prepare('SELECT client_id, expires_at FROM oauth_access_tokens WHERE access_token_hash = ? LIMIT 1');
            if (!$stmt) send_json(['error' => 'server_error'], 500);
            $stmt->bind_param('s', $hash);
            $stmt->execute();
            $res = $stmt->get_result();
            if (!$row = $res->fetch_assoc()) send_json(['error' => 'invalid_grant'], 401);
            $stmt->close();
            if (strpos($row['client_id'], 'refresh:user:') !== 0) send_json(['error' => 'invalid_grant'], 401);
            $exp = intval($row['expires_at'] ?? 0);
            if ($exp > 0 && time() > $exp) send_json(['error' => 'invalid_grant', 'message' => 'refresh_token expired'], 401);
            // derive user id
            if (!preg_match('/^refresh:user:(\d+)$/', $row['client_id'], $m)) send_json(['error' => 'invalid_grant'], 401);
            $uid = (int)$m[1];
            // issue new access token
            $access_token = bin2hex(random_bytes(24));
            $access_hash = hash('sha256', $access_token);
            $client = 'api:user:' . $uid;
            $ttl = 86400; $expAt = time() + $ttl;
            // delete old access tokens for this client
            $del = $conn->prepare('DELETE FROM oauth_access_tokens WHERE client_id = ?');
            $del->bind_param('s', $client); $del->execute(); $del->close();
            $ins = $conn->prepare('INSERT INTO oauth_access_tokens (access_token_hash, client_id, expires_at) VALUES (?,?,?)');
            if (!$ins) send_json(['error' => 'server_error'], 500);
            $ins->bind_param('ssi', $access_hash, $client, $expAt);
            $ins->execute(); $ins->close();
            send_json(['access_token' => $access_token, 'token_type' => 'Bearer', 'expires_in' => $ttl]);
            break;
        default:
            send_json(['status' => 'error', 'message' => 'Endpoint not found'], 404);
    }
} catch (Exception $e) {
    // Write exception details to storage for debugging
    $logDir = __DIR__ . '/../storage';
    if (!is_dir($logDir)) @mkdir($logDir, 0755, true);
    $logFile = $logDir . '/api_error.log';
    $msg = date('c') . ' Exception: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n\n";
    @file_put_contents($logFile, $msg, FILE_APPEND);
    // Only leak exception details when APP_DEBUG is on (local/dev); never in production
    $debugEnv = getenv('APP_DEBUG');
    $isDebugMode = ($debugEnv === '1' || strcasecmp($debugEnv ?: '', 'true') === 0);
    $errorPayload = ['status' => 'error', 'message' => 'Server error'];
    if ($isDebugMode) {
        $errorPayload['error'] = $e->getMessage();
    }
    send_json($errorPayload, 500);
}


