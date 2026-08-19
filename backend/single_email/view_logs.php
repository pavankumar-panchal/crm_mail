<?php
/**
 * Read-only tail/filter over the app's step-by-step validation logs. Exists because production
 * (payrollsoft.in) has no confirmed SSH/CLI access — this is the same CLI-or-HTTP-with-secret
 * pattern as migrate_production_schema.php and verify_all_indexes.php, applied to log access
 * instead of schema access, so "is it actually doing X on the server" can be answered directly
 * instead of guessed at.
 *
 * Logs available (see includes/modules/logging.php):
 *   smtp       - storage/smtp_logs/smtp_verification.log — full step-by-step trace per validation:
 *                DNS_CACHE_HIT/DNS_RESOLVED (which MX tier/host, cache or live), then START,
 *                ATTEMPT, RCPT_VERDICT, CATCHALL*, RESULT/HEURISTIC — one JSON object per line,
 *                grep-able by request_id to reconstruct one email's entire validation.
 *   validation - storage/validation.log — one JSON line per completed validation with every
 *                field the API returned (status/sub_status/confidence/mx_record/smtp_provider/
 *                EHLO/RCPT_to/etc), plus 'source' (per_email_cache_hit / live_validation /
 *                exception), 'dns_source' (cache / live — whether this domain's MX came from the
 *                3-month domain_dns_cache or a fresh lookup), and duration_ms. This is what makes
 *                "second email at an already-seen domain is faster" a checkable fact instead of a
 *                claim: compare duration_ms and dns_source across two requests at the same domain.
 *   app        - storage/single_email_processor.log — general application-level log lines.
 *
 * Run:
 *   php view_logs.php --log=validation --lines=200 [--filter=text] [--email=addr] [--request-id=id]
 *   https://your-domain/path/view_logs.php?key=SEE_BELOW&log=validation&lines=200&filter=...
 */

define('LOG_VIEWER_SECRET', 'a17f9c3e6d0b4285f931cc7028e6b4a1d9573fa26b8e0c4d'); // same key convention as the other ops scripts — change before uploading if you want a different one

$isCli = (PHP_SAPI === 'cli');
if (!$isCli && !hash_equals(LOG_VIEWER_SECRET, (string)($_GET['key'] ?? ''))) {
    http_response_code(403);
    header('Content-Type: text/plain');
    exit("Forbidden. Run via CLI, or pass ?key=<the secret defined in this file>.\n");
}

if ($isCli) {
    $opts = getopt('', ['log::', 'lines::', 'filter::', 'email::', 'request-id::']);
} else {
    header('Content-Type: text/plain; charset=utf-8');
    $opts = $_GET;
}

$logName   = $opts['log'] ?? 'smtp';
$lines     = max(1, min(5000, (int)($opts['lines'] ?? 200)));
$filter    = $opts['filter'] ?? null;
$emailFilt = $opts['email'] ?? null;
$reqFilt   = $opts['request-id'] ?? ($opts['request_id'] ?? null);

$paths = [
    'smtp'       => __DIR__ . '/storage/smtp_logs/smtp_verification.log',
    'app'        => __DIR__ . '/storage/single_email_processor.log',
    'validation' => __DIR__ . '/storage/validation.log',
];
if (!isset($paths[$logName])) {
    http_response_code(400);
    exit("Unknown log '$logName'. Valid values: " . implode(', ', array_keys($paths)) . "\n");
}
$path = $paths[$logName];
if (!is_readable($path)) {
    exit("Log file not found or not readable: $path\n(This just means nothing has logged to it yet on this host.)\n");
}

// Memory-safe tail: read the last ~4MB instead of the whole file, which is plenty for thousands
// of these fairly short JSON-lines entries, then take the last N lines from that window.
$maxBytes = 4 * 1024 * 1024;
$size = filesize($path);
$fh = fopen($path, 'r');
if ($size > $maxBytes) fseek($fh, $size - $maxBytes);
$chunk = stream_get_contents($fh);
fclose($fh);

$allLines = explode("\n", trim($chunk));
if (count($allLines) === 1 && $allLines[0] === '') $allLines = [];

// A full email's DNS_CACHE_HIT/DNS_RESOLVED lines are logged under the bare domain, not the full
// address (DNS resolution happens once per domain, shared across every mailbox at it) — so
// filtering by email also needs to match on its domain, or those two lines silently vanish from
// what should be a complete per-email trace.
$emailDomainFilt = ($emailFilt !== null && strpos($emailFilt, '@') !== false)
    ? substr(strrchr($emailFilt, '@'), 1)
    : null;

if ($filter !== null || $emailFilt !== null || $reqFilt !== null) {
    $allLines = array_values(array_filter($allLines, function ($line) use ($filter, $emailFilt, $emailDomainFilt, $reqFilt) {
        if ($filter !== null && stripos($line, $filter) === false) return false;
        if ($emailFilt !== null && stripos($line, $emailFilt) === false
            && ($emailDomainFilt === null || stripos($line, '"email":"' . $emailDomainFilt . '"') === false)) return false;
        if ($reqFilt !== null && stripos($line, $reqFilt) === false) return false;
        return true;
    }));
}

$tail = array_slice($allLines, -$lines);

echo "=== $logName log ($path) — showing " . count($tail) . " of " . count($allLines) . " matching lines ===\n";
foreach ($tail as $line) {
    echo $line . "\n";
}
