<?php
// Structured logging: per-request ID, JSON-lines log format for both the
// general application log and the SMTP step-by-step trace.

// Enhanced logger with detailed SMTP tracking
function _log_timestamp()
{
    // date('v')/date('u') both return a fake .000 here — date() has no sub-second precision
    // without building it from microtime() first.
    return date('Y-m-d H:i:s', (int)microtime(true)) . sprintf('.%03d', (microtime(true) - floor(microtime(true))) * 1000);
}

// Shared append helper. This app is written to by two different OS users depending on how a
// request arrives — Apache/PHP-FPM (e.g. "daemon") for HTTP requests, and whatever user runs
// bulk/worker.php from a shell or cron (e.g. "rsl" in local dev). Whichever one touches a log
// file FIRST becomes its owner with a default 644 mode, silently locking the other one out of
// ever appending to it again — file_put_contents(..., FILE_APPEND) with a permission error just
// returns false, and every call site here already wraps it in @, so this failure mode produces
// no error and no log line, ever, until someone happens to compare a log's mtime against its
// actual last line by hand. Found exactly that way: bulk workers had been silently failing to
// log anything for as long as an HTTP request had touched these files first. chmod 0666 after
// every write keeps the file open to both users regardless of which one created it.
function _log_append(string $path, string $line): void
{
    @file_put_contents($path, $line, FILE_APPEND);
    @chmod($path, 0666);
}

// Writes one JSON-lines entry, prefixed with a plain-text "[timestamp] " before the JSON object
// — confirmed directly (via the `file`/libmagic utility Plesk's File Manager uses to decide
// whether a file is previewable) that a line starting with a bare "{" gets these log files
// classified as "JSON data", which Plesk's built-in file viewer refuses to preview ("Unsupported
// file format"), while the exact same content prefixed with a bracketed timestamp classifies as
// plain "ASCII text", which it previews fine. Every log-writing function below goes through this
// one place so the fix (and the format) stays consistent across all of them.
function _log_write_entry(string $path, array $entry): void
{
    $ts = $entry['timestamp'] ?? _log_timestamp();
    _log_append($path, "[$ts] " . json_encode($entry, JSON_UNESCAPED_SLASHES) . "\n");
}

// Structured (JSON-lines) logger — one JSON object per line, so log lines are machine-parseable
// (grep by request_id, level, etc.) instead of only human-readable flat text.
function sip_log($msg, $level = 'INFO')
{
    $dir = APP_ROOT_DIR . '/storage';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $entry = [
        'timestamp'   => _log_timestamp(),
        'level'       => $level,
        'request_id'  => get_request_id(),
        'message'     => $msg,
    ];
    _log_write_entry($dir . '/single_email_processor.log', $entry);
}

// SMTP detailed logger. Single shared log file only (not per-email-per-day files) — this runs on
// every SMTP step for every request, so per-email files would grow unbounded under real traffic.
function smtp_log($email, $step, $details, $success = true)
{
    $dir = APP_ROOT_DIR . '/storage/smtp_logs';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $entry = [
        'timestamp'   => _log_timestamp(),
        'level'       => $success ? 'INFO' : 'WARN',
        'request_id'  => get_request_id(),
        'email'       => $email,
        'step'        => $step,
        'details'     => $details,
    ];
    _log_write_entry($dir . '/smtp_verification.log', $entry);
}

// ─── Consolidated validation summary log ──────────────────────────────────────────────────────
// One JSON line per completed validation with every field the API returned PLUS how long it took
// and which fast path (if any) was taken. smtp_verification.log answers "how was this verdict
// reached" (every DNS/SMTP step); this answers "what was decided and how long did it take" —
// cross-reference the two by request_id. duration_ms is what makes domain-level caching's speed
// benefit checkable instead of assumed: the first email at a brand-new domain pays a live DNS
// lookup + full SMTP handshake, a second email at that SAME domain (within the 3-month MX cache
// window) skips the DNS lookup entirely — that difference shows up directly as a smaller
// duration_ms and an explicit 'dns_source' value, not just as a comment claiming it's faster.
function validation_log(array $fields)
{
    $dir = APP_ROOT_DIR . '/storage';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $entry = array_merge([
        'timestamp'  => _log_timestamp(),
        'request_id' => get_request_id(),
    ], $fields);
    _log_write_entry($dir . '/validation.log', $entry);
}

// ─── Full step-by-step validation trace (storage/email_validations.log) ──────────────────────
// One comprehensive JSON object per validated email: every step from the moment SMTP verification
// starts through to the final valid/invalid decision — MX lookup, connect, EHLO (command +
// response), STARTTLS, MAIL FROM (command + response, which identity), RCPT TO (command +
// response) — each with its own timestamp and how long that specific step took, plus the total
// time for the whole thing. Distinct from smtp_log() (storage/smtp_logs/smtp_verification.log),
// which scatters high-level events across many separate lines with no per-step timing breakdown,
// and validation_log() (summary-only: the final decision, no step detail) — this is the one place
// to see a single email's entire SMTP journey as one object. Keyed by request_id (same one
// smtp_log()/validation_log() use) so all three logs cross-reference the same validation.
function evlog_reset(string $email): void
{
    global $__evlog_steps, $__evlog_email, $__evlog_start, $__evlog_last;
    $__evlog_steps = [];
    $__evlog_email = $email;
    $__evlog_start = microtime(true);
    $__evlog_last = $__evlog_start;
}

// $detail: short human-readable text (e.g. the exact command sent and/or response line received).
function evlog_step(string $step, string $detail = ''): void
{
    global $__evlog_steps, $__evlog_start, $__evlog_last;
    if (!isset($__evlog_steps)) return; // evlog_reset() was never called — nothing to record into
    $now = microtime(true);
    $__evlog_steps[] = [
        'step'          => $step,
        'detail'        => $detail,
        'time'          => _log_timestamp(),
        'step_ms'       => (int) round(($now - $__evlog_last) * 1000),
        'elapsed_ms'    => (int) round(($now - $__evlog_start) * 1000),
    ];
    $__evlog_last = $now;
}

// Call once at the very end of the SMTP verification this evlog_reset() started — writes the
// full accumulated step trace plus the final verdict and total elapsed time as ONE log entry.
function evlog_finish(string $domain, string $finalStatus, array $extra = []): void
{
    global $__evlog_steps, $__evlog_email, $__evlog_start;
    if (!isset($__evlog_steps)) return; // no matching evlog_reset() — nothing to flush
    $totalMs = (int) round((microtime(true) - $__evlog_start) * 1000);
    $dir = APP_ROOT_DIR . '/storage';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $entry = array_merge([
        'timestamp'      => _log_timestamp(),
        'request_id'     => get_request_id(),
        'email'          => $__evlog_email,
        'domain'         => $domain,
        'final_status'   => $finalStatus,
        'total_time_ms'  => $totalMs,
        'total_time_sec' => round($totalMs / 1000, 3),
        'steps'          => $__evlog_steps,
    ], $extra);
    _log_write_entry($dir . '/email_validations.log', $entry);
    unset($__evlog_steps, $__evlog_email, $__evlog_start, $__evlog_last);
}

// ─── Shared-connection variant (bulk domain-grouped batch: one connection, many RCPTs) ────────
// The reset/step/finish trio above assumes one email owns the whole conversation from connect to
// verdict. A batch connection breaks that assumption — EHLO/STARTTLS/MAIL FROM happen ONCE and
// are shared by every account that gets RCPT'd over that same connection, and the account's FINAL
// verdict isn't known until smtp_verify_batch()'s caller finishes its post-hoc catch-all check
// (which can relabel a raw 'valid' RCPT into 'catch_all'). So smtp_handshake_batch_on_socket()
// builds each account's step list with evlog_make_step() (pure — no global state, so building N
// accounts' lists concurrently from the same shared step prefix is trivial) and stashes it
// alongside the verdict via smtp_batch_result_stash(); the eventual final verdict is written out
// with evlog_write() once smtp_verify()'s batch-precomputed path (see there) has the real answer.
function evlog_make_step(string $step, string $detail, float $stepStartTime, float $overallStartTime): array
{
    $now = microtime(true);
    return [
        'step'       => $step,
        'detail'     => $detail,
        'time'       => _log_timestamp(),
        'step_ms'    => (int) round(($now - $stepStartTime) * 1000),
        'elapsed_ms' => (int) round(($now - $overallStartTime) * 1000),
    ];
}

// Writes one complete entry directly — the shared-connection counterpart to evlog_finish(), for
// callers that built their own $steps array (via evlog_make_step()) instead of using the
// reset/step global buffer.
function evlog_write(string $email, string $domain, string $finalStatus, array $steps, float $totalTimeSec, array $extra = []): void
{
    $dir = APP_ROOT_DIR . '/storage';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $entry = array_merge([
        'timestamp'      => _log_timestamp(),
        'request_id'     => get_request_id(),
        'email'          => $email,
        'domain'         => $domain,
        'final_status'   => $finalStatus,
        'total_time_ms'  => (int) round($totalTimeSec * 1000),
        'total_time_sec' => round($totalTimeSec, 3),
        'steps'          => $steps,
    ], $extra);
    _log_write_entry($dir . '/email_validations.log', $entry);
}

// ─── Bulk-worker liveness log (storage/worker_activity.log) ───────────────────────────────────
// Every other log here answers "what happened to this one email" — none of them answer "are the
// parallel workers actually alive right now, or did something hang/die silently". A worker that
// crashes between BLPOPs (e.g. the OOM edge case, or an uncaught error outside the try/catch
// bulk_process_one_domain_group() already has) just vanishes with no trace anywhere else. One line
// per worker per lifecycle event (started/claimed_domain/idle_exit/finished) — cheap enough to
// call on every domain claim (bulk batches are domain-count, not email-count, so this is at most a
// few thousand lines even for a huge batch, not one line per email).
function worker_activity_log(string $workerName, string $event, array $extra = []): void
{
    $dir = APP_ROOT_DIR . '/storage';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $entry = array_merge([
        'timestamp' => _log_timestamp(),
        'worker'    => $workerName,
        'event'     => $event, // started | claimed_domain | idle | finished
        'pid'       => getmypid(),
    ], $extra);
    _log_write_entry($dir . '/worker_activity.log', $entry);
}
