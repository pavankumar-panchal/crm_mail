<?php
// Local testing UI for the single-email validation API. Self-provisioning: on load, it checks
// for a saved session; if none exists (or it's expired and can't be refreshed), it registers +
// verifies a test account automatically via real API calls, then saves the session so the NEXT
// page load reuses it instantly instead of registering again. This matters because /api/register
// is rate-limited to 5/hour/IP — re-registering on every single page load would lock this page
// out of its own API after 5 opens. Session lives in storage/ (outside public/, never web-served)
// so a repeat visitor never needs Postman, curl, or manual token copying to use this page.
//
// Everything below is wrapped defensively (function_exists guards, try/catch around the whole
// provisioning flow) so that on an unfamiliar host — different curl/outbound-network config,
// disabled functions, unwritable storage/ — this page degrades to a visible diagnostic message
// instead of a blank 500. It must render SOMETHING on every host, local or production.
//
// Not part of the actual API surface. Don't deploy this file to a public-facing server as-is —
// it holds a live bearer token server-side and hands it to the browser on every load.

$sessionPath = __DIR__ . '/../storage/test_ui_session.json';

// Derived from the request, not hardcoded, so this file works unmodified at any deployment
// path/hostname (local XAMPP, payrollsoft.in, a renamed copy, etc.) as long as index.php
// lives in the same directory as this file.
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
    ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$selfDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
$apiBaseForBrowser = $selfDir . '/index.php';
$testAccountEmail = 'panchalpavan800@gmail.com';

/**
 * Three independent HTTP transports, tried in order, so this works regardless of which ones a
 * given host has locked down (shared hosting commonly disables specific curl_* functions via
 * disable_functions while leaving curl_init callable, or disables allow_url_fopen). Raw sockets
 * are the final fallback — this app's own SMTP validation engine already depends on
 * stream_socket_client/fsockopen to do its core job, so if those didn't work the API wouldn't
 * validate a single email either; they're the most trustworthy transport available here.
 */
function test_ui_http_curl($scheme, $host, $path, $bodyJson, $token, &$err)
{
    if (!function_exists('curl_init') || !function_exists('curl_exec') || !function_exists('curl_setopt') || !function_exists('curl_close')) {
        $err = 'curl functions unavailable';
        return null;
    }
    $ch = curl_init($scheme . '://' . $host . $path);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 12);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    $headers = ['Content-Type: application/json', 'Accept-Encoding: identity'];
    if ($token) $headers[] = 'Authorization: Bearer ' . $token;
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    if ($bodyJson !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $bodyJson);
    }
    $resp = curl_exec($ch);
    $errno = curl_errno($ch);
    $errStr = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($errno !== 0 || $code <= 0) {
        $err = "curl [$errno] $errStr";
        return null;
    }
    return [$code, $resp];
}

function test_ui_http_stream($scheme, $host, $path, $bodyJson, $token, &$err)
{
    if (!function_exists('file_get_contents') || !ini_get('allow_url_fopen')) {
        $err = 'allow_url_fopen disabled';
        return null;
    }
    $headerLines = "Content-Type: application/json\r\nAccept-Encoding: identity\r\n";
    if ($token) $headerLines .= 'Authorization: Bearer ' . $token . "\r\n";
    $opts = [
        'http' => [
            'method'        => $bodyJson !== null ? 'POST' : 'GET',
            'header'        => $headerLines,
            'content'       => $bodyJson ?? '',
            'timeout'       => 12,
            'ignore_errors' => true, // still return the body on 4xx/5xx instead of just false
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ];
    $context = stream_context_create($opts);
    $resp = @file_get_contents($scheme . '://' . $host . $path, false, $context);
    if ($resp === false) {
        $lastErr = error_get_last();
        $err = 'stream request failed: ' . ($lastErr['message'] ?? 'unknown');
        return null;
    }
    $code = 200;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $code = (int)$m[1];
    }
    return [$code, $resp];
}

function test_ui_dechunk_body($body)
{
    $out = '';
    while (strlen($body) > 0) {
        $pos = strpos($body, "\r\n");
        if ($pos === false) break;
        $lenHex = trim(substr($body, 0, $pos));
        $semi = strpos($lenHex, ';');
        if ($semi !== false) $lenHex = substr($lenHex, 0, $semi);
        $len = hexdec($lenHex);
        if ($len <= 0) break;
        $out .= substr($body, $pos + 2, $len);
        $body = substr($body, $pos + 2 + $len + 2);
    }
    return $out;
}

function test_ui_http_socket($scheme, $host, $path, $bodyJson, $token, &$err)
{
    if (!function_exists('stream_socket_client')) {
        $err = 'sockets unavailable';
        return null;
    }
    $port = $scheme === 'https' ? 443 : 80;
    $transport = ($scheme === 'https' ? 'ssl' : 'tcp') . '://' . $host . ':' . $port;
    $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true]]);
    $fp = @stream_socket_client($transport, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $context);
    if (!$fp) {
        $err = "socket [$errno] $errstr";
        return null;
    }
    stream_set_timeout($fp, 12);
    $lines = [
        ($bodyJson !== null ? 'POST' : 'GET') . " $path HTTP/1.1",
        "Host: $host",
        "Connection: close",
        "Accept-Encoding: identity",
        "Content-Type: application/json",
    ];
    if ($token) $lines[] = 'Authorization: Bearer ' . $token;
    if ($bodyJson !== null) $lines[] = 'Content-Length: ' . strlen($bodyJson);
    $request = implode("\r\n", $lines) . "\r\n\r\n" . ($bodyJson ?? '');
    fwrite($fp, $request);
    $raw = '';
    while (!feof($fp)) { $raw .= fread($fp, 8192); }
    fclose($fp);

    $sep = strpos($raw, "\r\n\r\n");
    if ($sep === false) {
        $err = 'malformed HTTP response';
        return null;
    }
    $headerPart = substr($raw, 0, $sep);
    $respBody = substr($raw, $sep + 4);
    if (stripos($headerPart, 'Transfer-Encoding: chunked') !== false) {
        $respBody = test_ui_dechunk_body($respBody);
    }
    preg_match('#^HTTP/\S+\s+(\d+)#', $headerPart, $m);
    $code = isset($m[1]) ? (int)$m[1] : 0;
    return [$code, $respBody];
}

/** Returns [httpCode, decodedBody, lastErrorString]. httpCode 0 means every transport failed. */
function test_ui_api_call($scheme, $host, $path, $body = null, $token = null)
{
    $bodyJson = $body !== null ? json_encode($body) : null;
    $errors = [];
    foreach (['curl' => 'test_ui_http_curl', 'stream' => 'test_ui_http_stream', 'socket' => 'test_ui_http_socket'] as $name => $fn) {
        $err = '';
        $result = $fn($scheme, $host, $path, $bodyJson, $token, $err);
        if ($result !== null) {
            [$code, $rawBody] = $result;
            return [$code, json_decode((string)$rawBody, true) ?? [], ''];
        }
        $errors[] = "$name: $err";
    }
    return [0, [], implode(' | ', $errors)];
}

$session = null;
$statusMessage = '';
$statusOk = true;

try {
    $storageDir = dirname($sessionPath);
    if (!is_dir($storageDir)) {
        @mkdir($storageDir, 0775, true);
    }

    $saved = null;
    if (is_readable($sessionPath)) {
        $saved = json_decode((string)@file_get_contents($sessionPath), true) ?: null;
    }

    // 1) Reuse a still-valid saved session — the common case on every load after the first.
    if ($saved && !empty($saved['access_token']) && !empty($saved['expires_at']) && $saved['expires_at'] > time() + 60) {
        $session = $saved;
        $statusMessage = 'Session ready (registered ' . date('Y-m-d H:i', $saved['issued_at'] ?? time()) . ', reused from a previous visit).';
    }

    // 2) Saved session expired — refresh it (not rate-limited, unlike register).
    if (!$session && $saved && !empty($saved['refresh_token'])) {
        [$code, $data, $err] = test_ui_api_call($scheme, $host, $selfDir . '/index.php/api/token/refresh', ['refresh_token' => $saved['refresh_token']]);
        if ($code === 200 && !empty($data['access_token'])) {
            $session = [
                'access_token'  => $data['access_token'],
                'refresh_token' => $saved['refresh_token'],
                'expires_at'    => time() + (int)($data['expires_in'] ?? 86400),
                'issued_at'     => $saved['issued_at'] ?? time(),
            ];
            $writeOk = @file_put_contents($sessionPath, json_encode($session));
            $statusMessage = 'Previous session had expired — refreshed it automatically.'
                . ($writeOk === false ? ' (could not persist session to disk — will refresh again next load)' : '');
        } else {
            $statusMessage = 'Refresh failed (HTTP ' . $code . '): ' . ($data['message'] ?? $err ?: 'unknown error');
        }
    }

    // 3) No usable session at all — register + verify fresh, exactly once, then save for next time.
    if (!$session) {
        [$regCode, $regData, $regErr] = test_ui_api_call($scheme, $host, $selfDir . '/index.php/api/register', ['email' => $testAccountEmail, 'name' => 'Test UI']);
        if ($regCode === 200 && !empty($regData['access_token'])) {
            [$verCode, $verData, $verErr] = test_ui_api_call($scheme, $host, $selfDir . '/index.php/api/verify-email', [
                'email' => $testAccountEmail,
                'oauth_code' => $regData['oauth_code'] ?? '',
            ]);
            $session = [
                'access_token'  => $regData['access_token'],
                'refresh_token' => $regData['refresh_token'] ?? null,
                'expires_at'    => time() + (int)($regData['expires_in'] ?? 86400),
                'issued_at'     => time(),
            ];
            $writeOk = @file_put_contents($sessionPath, json_encode($session));
            if ($verCode === 200) {
                $statusMessage = 'Account registered and verified automatically — ready to validate.';
            } else {
                $statusOk = false;
                $statusMessage = 'Registered, but auto-verification failed (HTTP ' . $verCode . '): ' . ($verData['message'] ?? $verErr ?: 'unknown error');
            }
            if ($writeOk === false) {
                $statusMessage .= ' Warning: could not write session to ' . $sessionPath . ' — check storage/ is writable.';
            }
        } else {
            $statusOk = false;
            $reason = $regData['message'] ?? ($regErr ?: 'server error');
            $statusMessage = 'Auto-registration failed (HTTP ' . $regCode . '): ' . $reason;
            if (str_contains($reason, 'Too many')) {
                $statusMessage .= ' — register is rate-limited to 5/hour/IP, try again later.';
            }
            // Fall back to a stale saved session rather than leaving the page completely unusable —
            // an expired-but-present token still fails gracefully via the browser's own 401 handling.
            if ($saved && !empty($saved['access_token'])) {
                $session = $saved;
                $statusMessage .= ' Falling back to the last known session (may itself be expired).';
            }
        }
    }
} catch (\Throwable $e) {
    $statusOk = false;
    $statusMessage = 'Unexpected setup error: ' . $e->getMessage();
}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Email Validator — Test UI</title>
<style>
  :root { color-scheme: light dark; }
  body { font-family: -apple-system, Segoe UI, Roboto, sans-serif; max-width: 720px; margin: 40px auto; padding: 0 20px; line-height: 1.5; }
  h1 { font-size: 1.4rem; }
  .session-status { font-size: 0.85rem; padding: 8px 12px; border-radius: 6px; margin-bottom: 16px; word-break: break-word; }
  .session-status.ok { background: rgba(22,163,74,0.12); color: #16a34a; }
  .session-status.fail { background: rgba(220,38,38,0.12); color: #dc2626; }
  .row { display: flex; gap: 8px; margin: 16px 0; }
  input[type=email] { flex: 1; padding: 10px 12px; font-size: 1rem; border: 1px solid #888; border-radius: 6px; }
  button { padding: 10px 18px; font-size: 1rem; border: none; border-radius: 6px; background: #2563eb; color: white; cursor: pointer; }
  button:disabled { background: #94a3b8; cursor: default; }
  button:hover:not(:disabled) { background: #1d4ed8; }
  .meta { font-size: 0.9rem; color: #666; margin-bottom: 8px; }
  .badge { display: inline-block; padding: 2px 10px; border-radius: 999px; font-size: 0.85rem; font-weight: 600; color: white; }
  .badge.valid, .badge.catch_all { background: #16a34a; }
  .badge.invalid, .badge.do_not_mail { background: #dc2626; }
  .badge.risky, .badge.greylisted, .badge.unknown { background: #d97706; }
  pre { background: #0f172a; color: #e2e8f0; padding: 16px; border-radius: 8px; overflow-x: auto; font-size: 0.85rem; }
  .timer { font-weight: 600; }
  .error { color: #dc2626; }
  .history-item { border-top: 1px solid #ddd; padding-top: 10px; margin-top: 10px; }
</style>
</head>
<body>
<h1>Single Email Validator</h1>
<div class="session-status <?= $statusOk ? 'ok' : 'fail' ?>"><?= htmlspecialchars($statusMessage) ?></div>

<div class="row">
  <input type="email" id="emailInput" placeholder="someone@example.com" autofocus <?= $session ? '' : 'disabled' ?>>
  <button id="validateBtn" <?= $session ? '' : 'disabled' ?>>Validate</button>
</div>

<div id="result"></div>
<h3 id="historyHeading" style="display:none">History</h3>
<div id="history"></div>

<script>
const API_BASE = <?= json_encode($apiBaseForBrowser) ?>;
let accessToken = <?= json_encode($session['access_token'] ?? null) ?>;
const refreshToken = <?= json_encode($session['refresh_token'] ?? null) ?>;

async function refreshAccessToken() {
    if (!refreshToken) return false;
    const res = await fetch(API_BASE + '/api/token/refresh', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ refresh_token: refreshToken })
    });
    const data = await res.json();
    if (data.access_token) {
        accessToken = data.access_token;
        return true;
    }
    return false;
}

function statusClass(status) {
    return (status || 'unknown').toLowerCase();
}

function renderResult(container, email, data, elapsedMs, httpStatus) {
    const badgeClass = statusClass(data.status);
    container.innerHTML = `
        <div class="meta">
            <span class="badge ${badgeClass}">${data.status || 'error'}</span>
            &nbsp; HTTP ${httpStatus} &nbsp;
            <span class="timer">${elapsedMs} ms</span>
        </div>
        <pre>${JSON.stringify(data, null, 2)}</pre>
    `;
}

async function validateEmail(email) {
    const t0 = performance.now();
    let res = await fetch(API_BASE + '/api/single-email', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Authorization': 'Bearer ' + accessToken
        },
        body: JSON.stringify({ email })
    });

    // Access token expires after 24h — refresh once transparently and retry if that happens.
    if (res.status === 401) {
        const refreshed = await refreshAccessToken();
        if (refreshed) {
            res = await fetch(API_BASE + '/api/single-email', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Authorization': 'Bearer ' + accessToken
                },
                body: JSON.stringify({ email })
            });
        }
    }

    const elapsedMs = Math.round(performance.now() - t0);
    let data;
    try { data = await res.json(); } catch (e) { data = { error: 'non-JSON response' }; }
    return { data, elapsedMs, httpStatus: res.status };
}

const btn = document.getElementById('validateBtn');
const input = document.getElementById('emailInput');
const resultDiv = document.getElementById('result');
const historyDiv = document.getElementById('history');
const historyHeading = document.getElementById('historyHeading');

async function runValidation() {
    const email = input.value.trim();
    if (!email) return;
    btn.disabled = true;
    btn.textContent = 'Validating...';
    resultDiv.innerHTML = '<p class="meta">Checking ' + email + '...</p>';

    try {
        const { data, elapsedMs, httpStatus } = await validateEmail(email);
        renderResult(resultDiv, email, data, elapsedMs, httpStatus);

        const item = document.createElement('div');
        item.className = 'history-item';
        renderResult(item, email, data, elapsedMs, httpStatus);
        const label = document.createElement('div');
        label.innerHTML = '<strong>' + email + '</strong>';
        item.prepend(label);
        historyDiv.prepend(item);
        historyHeading.style.display = 'block';
    } catch (e) {
        resultDiv.innerHTML = '<p class="error">Request failed: ' + e.message + '</p>';
    } finally {
        btn.disabled = false;
        btn.textContent = 'Validate';
    }
}

btn.addEventListener('click', runValidation);
input.addEventListener('keydown', (e) => { if (e.key === 'Enter') runValidation(); });
</script>
</body>
</html>
