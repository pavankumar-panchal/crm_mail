<?php
// The SMTP verification engine itself: low-level connection/command helpers, the concurrent
// host/port racing logic, the full EHLO/MAIL FROM/RCPT TO handshake (with PIPELINING support),
// catch-all detection, and smtp_verify()/smtp_probe_mx_tiers() which orchestrate all of it
// across a domain's MX priority tiers.

// ─── Worker IP Pool (optional outbound IP rotation) ──────────────────────────────────────────
function smtp_worker_ip_for_domain($domain)
{
    static $pool = null;
    if ($pool === null) {
        $cfg  = APP_ROOT_DIR . '/config/smtp_workers.php';
        $pool = (is_readable($cfg) ? (require $cfg) : []);
        if (!is_array($pool)) $pool = [];
    }
    if (empty($pool)) return null;   // no pool → OS default
    // Consistent assignment: same domain always uses same IP (helps greylisting + retry)
    $idx = abs(crc32(strtolower($domain))) % count($pool);
    return $pool[$idx];
}

// ─── Sending identity (EHLO hostname + MAIL FROM candidates) ─────────────────────────────────
// Two modes:
//   1. Static override via SMTP_EHLO_HOST/SMTP_MAIL_FROM env vars (SetEnv in .htaccess, same
//      pattern config/db.php uses for DB_* vars) — for a node that IS one of the 4 known servers
//      and whose outbound connections genuinely originate from that server's own IP, so
//      EHLO/MAIL FROM/PTR all align. Currently set this way on relyonmails2.com.
//   2. Round-robin across SMTP_IDENTITY_POOL (below) when no override is set — cycles
//      payrollsoft.in -> relyonmails2.com -> relyonmail.xyz -> relyonmails4.com -> repeat, one
//      identity per validation request, backed by a persistent DB counter (smtp_identity_counter)
//      so the rotation keeps advancing correctly across separate PHP processes/requests.
//      NOTE: only the pool entry matching THIS box's real outbound IP has a genuinely aligned
//      PTR/SPF; the other 3 are the same kind of best-effort MAIL FROM candidate this codebase
//      already tried before (payrollsoft.in's validator@/verify@/noreply@ list), just extended to
//      also rotate the EHLO hostname alongside it.

const SMTP_IDENTITY_POOL = [
    ['ehlo' => 'mail.payrollsoft.in',   'mail_froms' => ['validator@payrollsoft.in', 'verify@payrollsoft.in', 'noreply@payrollsoft.in']],
    ['ehlo' => 'mail.relyonmails2.com', 'mail_froms' => ['accounts@relyonmails2.com']],
    ['ehlo' => 'mail.relyonmail.xyz',   'mail_froms' => ['accounts@relyonmail.xyz']],
    ['ehlo' => 'mail.relyonmails4.com', 'mail_froms' => ['accounts@relyonmails4.com']],
];

// Self-healing CREATE TABLE branches explicitly on db_is_pg() instead of relying on
// translate_mysql_sql_to_pg() (config/pg_compat.php) — that function is currently a pass-through
// no-op, so MySQL-only DDL (ENGINE=InnoDB, INT(11)) silently fails on Postgres (query() swallows
// the PDOException and returns false). Existing self-healing calls elsewhere get away with that
// because their tables already exist via docs/postgres_schema.sql; this is a brand-new table, so
// it needs to actually be creatable on both backends from a cold start.
function ensure_smtp_identity_counter_table($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    if (db_is_pg($conn)) {
        @$conn->query("CREATE TABLE IF NOT EXISTS smtp_identity_counter (id INT PRIMARY KEY, counter INT NOT NULL DEFAULT 0)");
        @$conn->query("INSERT INTO smtp_identity_counter (id, counter) VALUES (1, 0) ON CONFLICT (id) DO NOTHING");
    } else {
        @$conn->query("CREATE TABLE IF NOT EXISTS smtp_identity_counter (id INT NOT NULL, counter INT NOT NULL DEFAULT 0, PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        @$conn->query("INSERT IGNORE INTO smtp_identity_counter (id, counter) VALUES (1, 0)");
    }
}

// Persistent, DB-backed rotation index — a static in-process counter would reset every request
// (each HTTP request is a fresh PHP process here), so the pool position has to live in the DB to
// actually advance 1st->2nd->3rd->4th->1st across separate requests. Best-effort increment, no
// row lock — a rotation only needs to cycle roughly evenly, not guarantee a strictly-unique index
// under concurrent requests (same consistency level client_rate_limit_check() already accepts).
function smtp_identity_next_index($conn): int
{
    ensure_smtp_identity_counter_table($conn);
    @$conn->query("UPDATE smtp_identity_counter SET counter = counter + 1 WHERE id = 1");
    $res = $conn->query("SELECT counter FROM smtp_identity_counter WHERE id = 1");
    $row = $res ? $res->fetch_assoc() : null;
    $n = (int)($row['counter'] ?? 0);
    return $n % count(SMTP_IDENTITY_POOL);
}

// Resolves once per request and caches (static) — deep call sites (smtp_handshake_on_socket(),
// smtp_probe_bogus_address()) call this with no argument and rely on smtp_verify() having already
// populated the cache by calling it with $conn first; smtp_verify() is the sole entry point into
// this whole subsystem (see single_email_processor.php / retry_processor.php), so that always holds.
function smtp_identity($conn = null): array
{
    static $identity = null;
    if ($identity !== null) return $identity;

    $ehloHostEnv = getenv('SMTP_EHLO_HOST') ?: '';
    $mailFromEnv = getenv('SMTP_MAIL_FROM') ?: '';
    if ($ehloHostEnv !== '' || $mailFromEnv !== '') {
        $mailFroms = $mailFromEnv !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $mailFromEnv))))
            : ['validator@payrollsoft.in', 'verify@payrollsoft.in', 'noreply@payrollsoft.in'];
        $identity = ['ehlo' => $ehloHostEnv ?: 'mail.payrollsoft.in', 'mail_froms' => $mailFroms];
        return $identity;
    }

    if ($conn !== null) {
        $idx = smtp_identity_next_index($conn);
        $identity = SMTP_IDENTITY_POOL[$idx];
        return $identity;
    }

    // No DB connection available on the very first call (shouldn't happen — smtp_verify() always
    // passes $conn) — fall back to the first pool entry rather than fail the request.
    $identity = SMTP_IDENTITY_POOL[0];
    return $identity;
}

// ─── Batch-precomputed SMTP result stash (bulk domain-grouped worker only) ────────────────────
// Populated by the bulk pipeline right after ONE smtp_verify_batch() call already got verdicts
// for every account at a domain over a single shared connection. smtp_verify() checks this
// before doing its own live connection — see the check at the top of smtp_verify() — so
// validate_email_core() (completely unmodified) transparently benefits from connection reuse
// without its own SMTP call site changing at all. Empty/no-op on the single-email HTTP path and
// the original flat-queue bulk worker, since neither ever calls the setter.
function smtp_batch_result_stash(string $email, ?array $result = null)
{
    static $stash = [];
    $key = strtolower($email);
    if ($result !== null) { $stash[$key] = $result; return null; }
    if (array_key_exists($key, $stash)) {
        $r = $stash[$key];
        // One-shot: a genuine duplicate of this email elsewhere in the same file falls through to
        // a normal fresh smtp_verify() call, same as it always has (duplicates aren't grouped
        // specially by the domain batch — the whole point of the stash is one lookup per account).
        unset($stash[$key]);
        return $r;
    }
    return null;
}

// ─── SMTP helper: open one SMTP connection (plain or SSL), return stream or false ────────────
function smtp_open_connection($host, $port, $connectTimeout, $ssl = false, $bindIp = null)
{
    $errNo = 0; $errStr = '';
    $sslOpts  = ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true];
    $sockOpts = ($bindIp !== null) ? ['socket' => ['bindto' => "$bindIp:0"]] : [];
    if ($ssl) {
        $ctx  = stream_context_create(array_merge(['ssl' => $sslOpts], $sockOpts));
        $sock = @stream_socket_client("ssl://$host:$port", $errNo, $errStr, $connectTimeout, STREAM_CLIENT_CONNECT, $ctx);
    } else {
        $ctx  = stream_context_create($sockOpts);
        $sock = @stream_socket_client("tcp://$host:$port", $errNo, $errStr, $connectTimeout, STREAM_CLIENT_CONNECT, $ctx);
    }
    return $sock ?: false;
}

// ─── SMTP helper: read multi-line response ────────────────────────────────────────────────────
function smtp_read_response($sock, $waitSeconds = 10)
{
    $buf = '';
    $start = time();
    while ((time() - $start) < $waitSeconds) {
        $line = @fgets($sock, 4096);
        if ($line === false || $line === '') { usleep(80000); continue; }
        $buf .= $line;
        if (strlen($line) >= 4 && $line[3] === ' ') break; // last line of multi-line
        if (strlen($buf) > 8192) break; // safety cap
    }
    return $buf;
}

// ─── SMTP helper: send command + read response ────────────────────────────────────────────────
function smtp_cmd($sock, $cmd, $waitSeconds = 8)
{
    @fputs($sock, $cmd . "\r\n");
    @fflush($sock);
    return smtp_read_response($sock, $waitSeconds);
}

// ─── Detect known accept-all / protected providers by MX hostname ─────────────────────────────
// NOTE: This function is for CORPORATE / CUSTOM domain catch-all detection only.
// Known big free-email providers (Gmail, Yahoo, Hotmail, etc.) are handled separately
// by the free-email fast-path — they are NOT treated as catch-all here.
function smtp_is_accept_all_provider($mxHost)
{
    // No major free-email providers here — they get their own "valid" fast-path treatment.
    // Only flag obscure or clearly anti-probe providers if discovered.
    return false;
}

// ─── Parse RCPT TO response into verdict ──────────────────────────────────────────────────────
// Returns: ['verdict'=>'valid'|'invalid'|'risky'|'spam_block', 'reason'=>string]
function smtp_parse_rcpt_verdict($code, $response)
{
    $r = strtolower(trim($response ?? ''));
    // Definitive VALID
    if ($code === '250' || $code === '251') {
        return ['verdict' => 'valid', 'reason' => trim($response)];
    }
    // Definitive INVALID (user unknown)
    if (in_array($code, ['550', '551', '552', '553', '554'], true)) {
        // Check if it's a spam/block rejection (not address-not-found)
        $spamPatterns = ['spamhaus','rbl','blacklist','blocked','spam','policy violation',
                         'reputation','dnsbl','sorbs','barracuda','sender verify failed',
                         'service unavailable','client host','5.7.1','5.7.60','5.7.606',
                         'access denied','sender ip','ip reputation'];
        foreach ($spamPatterns as $p) {
            if (strpos($r, $p) !== false) return ['verdict' => 'spam_block', 'reason' => trim($response)];
        }
        // Check if message explicitly says user unknown / mailbox not found
        $invalidPatterns = ['user unknown','no such user','does not exist','invalid address',
                            'address rejected','mailbox not found','invalid mailbox','5.1.1','5.1.0 '];
        foreach ($invalidPatterns as $p) {
            if (strpos($r, $p) !== false) return ['verdict' => 'invalid', 'reason' => trim($response)];
        }
        // Generic 550 without clear signal → risky (some servers always 550 as anti-harvest)
        return ['verdict' => 'risky', 'reason' => trim($response)];
    }
    // Temporary errors (4xx) → greylisted: server defers, cannot confirm valid/invalid
    if (in_array($code, ['421', '450', '451', '452'], true)) {
        return ['verdict' => 'greylisted', 'reason' => trim($response)];
    }
    // No code / empty → unknown
    return ['verdict' => 'unknown', 'reason' => trim($response ?: 'No SMTP response')];
}

// ─── Core SMTP handshake (connect → banner → EHLO → STARTTLS? → MAIL FROM → RCPT TO) ──────────
// Returns: ['verdict'=>..., 'reason'=>..., 'steps'=>[], 'port'=>int, 'tls'=>bool]
// or false if connection/banner failed (caller should try next port/host)
function smtp_handshake($host, $port, $email, $ssl = false, $mailFroms = [], $bindIp = null)
{
    $connectTimeout = 8;   // 8s: enough for MS365/slow servers, not too long to hang
    $readTimeout    = 12;  // 12s: handles tarpitting servers (MS365 can take 8-10s)

    $sock = smtp_open_connection($host, $port, $connectTimeout, $ssl, $bindIp);
    if (!$sock) return false;

    stream_set_blocking($sock, true);
    stream_set_timeout($sock, $readTimeout);

    // Read banner — some servers (MS365, Exchange) send the banner with a short delay
    $banner = smtp_read_response($sock, 8);
    if (strlen($banner) === 0 || substr($banner, 0, 3) !== '220') {
        @fclose($sock);
        return false; // try next port/host
    }

    return smtp_handshake_on_socket($sock, $port, $ssl, $email, $mailFroms);
}

// ─── Continue an SMTP handshake (EHLO onward) on an already-connected socket that has ─────────
// already received its 220 banner. Split out of smtp_handshake() so smtp_race_ports() can reuse
// the exact same protocol logic on whichever port wins the connection race.
function smtp_handshake_on_socket($sock, $port, $ssl, $email, $mailFroms = [])
{
    $steps = ['smtp_connection' => true, 'ehlo' => false, 'starttls' => false, 'mail_from' => false, 'rcpt_to' => false];
    $tlsActive = $ssl;
    $identity = smtp_identity();

    // EHLO
    $ehloCmd = 'EHLO ' . $identity['ehlo'];
    $ehloResp = smtp_cmd($sock, $ehloCmd, 10);
    evlog_step('ehlo', "sent: $ehloCmd | reply: " . trim($ehloResp));
    if (substr($ehloResp, 0, 3) !== '250') { @fclose($sock); return false; }
    $steps['ehlo'] = true;
    $supportsStartTLS = (stripos($ehloResp, 'STARTTLS') !== false);
    $supportsPipelining = (stripos($ehloResp, 'PIPELINING') !== false);

    // STARTTLS upgrade (only on plain port)
    if (!$ssl && $supportsStartTLS) {
        $tlsResp = smtp_cmd($sock, 'STARTTLS', 8);
        evlog_step('starttls', 'sent: STARTTLS | reply: ' . trim($tlsResp));
        if (substr($tlsResp, 0, 3) === '220') {
            $ctx = stream_context_create(['ssl' => [
                'verify_peer'       => false,
                'verify_peer_name'  => false,
                'allow_self_signed' => true,
            ]]);
            stream_context_set_option($sock, 'ssl', 'verify_peer', false);
            stream_context_set_option($sock, 'ssl', 'verify_peer_name', false);
            stream_context_set_option($sock, 'ssl', 'allow_self_signed', true);
            $cm = STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                $cm = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT | STREAM_CRYPTO_METHOD_TLS_CLIENT;
            }
            if (@stream_socket_enable_crypto($sock, true, $cm)) {
                $steps['starttls'] = true; $tlsActive = true;
                // re-EHLO after STARTTLS (MS365 requires this) — capabilities must be re-read,
                // a server could in principle advertise different extensions pre/post TLS.
                $ehloResp2 = smtp_cmd($sock, 'EHLO ' . $identity['ehlo'], 10);
                evlog_step('ehlo_post_tls', 'sent: EHLO ' . $identity['ehlo'] . ' | reply: ' . trim($ehloResp2));
                if (substr($ehloResp2, 0, 3) !== '250') { @fclose($sock); return false; }
                $supportsPipelining = (stripos($ehloResp2, 'PIPELINING') !== false);
            }
        }
    }

    // Try each MAIL FROM in order until one is accepted
    $mailFromAccepted = false;
    $mailFromUsed = '';
    if (empty($mailFroms)) {
        $mailFroms = $identity['mail_froms'];
    }

    $rcptResp = null; $rcptCode = null; // filled by the pipelined fast-path below when it fires

    // PIPELINING fast-path (RFC 2920): if the server advertised it — Gmail, Yahoo, and Outlook
    // all do — send the first MAIL FROM candidate and RCPT TO in the same write instead of
    // waiting for MAIL FROM's response before sending RCPT TO. Saves one full network round trip
    // in the common case (first sender accepted), which measured ~1-2s off a single verification
    // on this server. Falls back to the untouched sequential per-sender retry loop below if the
    // first sender is rejected — accuracy/decision-logic is identical either way, this only
    // changes how many network round trips the common case takes.
    if ($supportsPipelining && !empty($mailFroms)) {
        $firstMf = $mailFroms[0];
        @fputs($sock, "MAIL FROM:<$firstMf>\r\nRCPT TO:<$email>\r\n");
        @fflush($sock);
        $mfResp = smtp_read_response($sock, 5);
        $mfCode = substr($mfResp, 0, 3);
        evlog_step('mail_from', "sent (pipelined): MAIL FROM:<$firstMf> | reply: " . trim($mfResp));
        if ($mfCode === '250') {
            $mailFromAccepted = true;
            $mailFromUsed = $firstMf;
            // RCPT's response was sent together with MAIL FROM — it's already in flight/buffered.
            $rcptResp = smtp_read_response($sock, 7);
            $rcptCode = substr($rcptResp, 0, 3);
            evlog_step('rcpt_to', "sent (pipelined): RCPT TO:<$email> | reply: " . trim($rcptResp));
        } else {
            // First sender rejected — the pipelined RCPT TO response is now moot (servers
            // typically answer a RCPT after a failed MAIL FROM with a bad-sequence error).
            // Drain and discard it so the socket stays in sync, then retry with the remaining
            // senders via the normal non-pipelined loop below.
            @smtp_read_response($sock, 3);
            array_shift($mailFroms);
            if (in_array($mfCode, ['421', '450', '451'], true)) usleep(300000);
        }
    }

    if (!$mailFromAccepted) {
        foreach ($mailFroms as $mf) {
            $mfResp = smtp_cmd($sock, "MAIL FROM:<$mf>", 5);
            $mfCode = substr($mfResp, 0, 3);
            evlog_step('mail_from', "sent: MAIL FROM:<$mf> | reply: " . trim($mfResp));
            if ($mfCode === '250') { $mailFromAccepted = true; $mailFromUsed = $mf; break; }
            // 421/450 = temp reject, 550/553 = rejected - try next sender
            if (in_array($mfCode, ['550','551','552','553','554'], true)) continue;
            if (in_array($mfCode, ['421','450','451'], true)) { usleep(300000); continue; }
        }
    }
    if (!$mailFromAccepted) {
        @smtp_cmd($sock, 'QUIT', 2);
        @fclose($sock);
        return ['verdict' => 'risky', 'reason' => 'MAIL FROM rejected by server', 'steps' => $steps, 'port' => $port, 'tls' => $tlsActive];
    }
    $steps['mail_from'] = true;

    // RCPT TO — only send it fresh if the pipelined fast-path above didn't already get a response.
    if ($rcptResp === null) {
        $rcptResp = smtp_cmd($sock, "RCPT TO:<$email>", 7);
        $rcptCode = substr($rcptResp, 0, 3);
        evlog_step('rcpt_to', "sent: RCPT TO:<$email> | reply: " . trim($rcptResp));
    }
    $steps['rcpt_to'] = ($rcptCode === '250' || $rcptCode === '251');

    @smtp_cmd($sock, 'QUIT', 2);
    @fclose($sock);
    evlog_step('quit', 'sent: QUIT, connection closed');

    $parsed = smtp_parse_rcpt_verdict($rcptCode, $rcptResp);
    return array_merge($parsed, ['steps' => $steps, 'port' => $port, 'tls' => $tlsActive]);
}

// ─── Race every (host × port) combination within one MX priority tier concurrently ────────────
// Why: sequentially trying host1:25 → host1:587 → host1:465 → host2:25 → ... means a domain with
// several same-priority MX hosts (e.g. Yahoo's mta5/6/7.am0.yahoodns.net, all priority 1 — see
// resolve_mx_tiers()) pays a full connect-timeout PER PORT PER HOST before reaching one that
// answers. Per RFC 5321 §5.1, same-priority hosts are explicitly interchangeable, so racing all
// of them at once is spec-correct, not a shortcut — it does not change which *tier* of
// infrastructure answers, only how fast we find out. Hosts in a different (higher/backup)
// priority tier are never mixed into the same race by the caller, preserving the original
// priority-ordering semantics between tiers.
//
// Deliberately returns EVERY (host,port) that produced a live banner (not just the fastest one),
// re-ordered back into $hosts/$portMatrix's original preference sequence. The caller still walks
// them one at a time and applies the exact same per-connection verdict logic as before (try next
// on risky/spam/unknown, stop on valid/invalid/catch_all) — this function only removes the
// network-wait serialization, it does not change which answer wins a decision.
// Returns array of ['sock'=>resource, 'host'=>string, 'port'=>int, 'ssl'=>bool], possibly empty.
function smtp_race_ports(array $hosts, array $portMatrix, $bindIp = null, $totalBudgetSec = 10)
{
    $candidates = [];
    foreach ($hosts as $host) {
        foreach ($portMatrix as $pm) {
            $sockOpts = ($bindIp !== null) ? ['socket' => ['bindto' => "$bindIp:0"]] : [];
            $ctx = stream_context_create($sockOpts);
            $errNo = 0; $errStr = '';
            // Always async-connect over plain TCP first, even for the implicit-TLS port (465) —
            // we upgrade to TLS after the TCP connect succeeds, once we know it's actually reachable.
            $sock = @stream_socket_client(
                "tcp://$host:{$pm['port']}", $errNo, $errStr, 5,
                STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT, $ctx
            );
            if ($sock) {
                stream_set_blocking($sock, false);
                // phase: 'connecting' (waiting for TCP handshake) -> 'banner' (waiting for 220 line)
                $candidates[] = ['sock' => $sock, 'host' => $host, 'port' => $pm['port'], 'ssl' => $pm['ssl'],
                                  'phase' => 'connecting', 'buf' => '', 'banner_deadline' => null];
            }
        }
    }
    if (empty($candidates)) return [];

    $deadline = microtime(true) + $totalBudgetSec;
    $winnersByKey = [];
    $bannerWindowSec = 4; // once connected, how long to wait for the 220 line specifically
    // Once we have at least one live banner, only give the remaining candidates a short grace
    // window instead of running them to the full budget — e.g. Gmail answers on :25 in well under
    // a second, but :587/:465 frequently just sit there never completing the TCP handshake at
    // all (no RST, no timeout signal), which would otherwise burn the entire remaining budget
    // servicing ports we're very unlikely to need once we already have a working connection.
    // NOTE: this was originally 2.0s, which meant EVERY check paid a flat +2s tax even with an
    // instant winner, since 587/465 essentially never join late — measured directly and confirmed
    // this was the single largest remaining cost on a fresh check (~2.3s of a ~4.5s total).
    $graceSec = 0.4;
    $graceDeadline = null;

    // Everything here stays non-blocking end-to-end (connect AND banner wait) so N candidates
    // are genuinely probed in parallel — a single stream_select() per round covers all of them,
    // instead of looping through each one doing its own blocking read (which would silently
    // re-serialize exactly the wait this function exists to parallelize).
    while (!empty($candidates) && microtime(true) < $deadline) {
        if (!empty($winnersByKey) && $graceDeadline === null) {
            $graceDeadline = microtime(true) + $graceSec;
        }
        if ($graceDeadline !== null && microtime(true) > $graceDeadline) break;
        $write = []; $read = [];
        foreach ($candidates as $idx => $c) {
            if ($c['phase'] === 'connecting') $write[$idx] = $c['sock'];
            else $read[$idx] = $c['sock'];
        }
        $except = $write;
        $effectiveDeadline = $graceDeadline !== null ? min($deadline, $graceDeadline) : $deadline;
        $remaining = max(0.05, $effectiveDeadline - microtime(true));
        $sec = (int)$remaining;
        $usec = (int)(($remaining - $sec) * 1000000);
        $r = array_values($read); $w = array_values($write); $e = array_values($except);
        $changed = @stream_select($r, $w, $e, $sec, $usec);
        if ($changed === false) break;

        // Connecting → confirm TCP success, optionally upgrade TLS, move into banner phase.
        foreach ($write as $idx => $sock) {
            if (!in_array($sock, $w, true) && !in_array($sock, $e, true)) continue;
            $peer = @stream_socket_get_name($sock, true);
            if ($peer === false) { @fclose($sock); unset($candidates[$idx]); continue; }
            if ($candidates[$idx]['ssl']) {
                // TLS handshake is brief once TCP is up; a short blocking window here is fine —
                // it's milliseconds, not the multi-second network wait we're avoiding above.
                stream_set_blocking($sock, true);
                stream_context_set_option($sock, 'ssl', 'verify_peer', false);
                stream_context_set_option($sock, 'ssl', 'verify_peer_name', false);
                stream_context_set_option($sock, 'ssl', 'allow_self_signed', true);
                if (!@stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    @fclose($sock); unset($candidates[$idx]); continue;
                }
                stream_set_blocking($sock, false);
            }
            $candidates[$idx]['phase'] = 'banner';
            $candidates[$idx]['banner_deadline'] = microtime(true) + $bannerWindowSec;
        }

        // Awaiting banner → accumulate non-blocking reads until a full line or its own deadline.
        foreach ($read as $idx => $sock) {
            if (!in_array($sock, $r, true)) continue;
            $chunk = @fread($sock, 4096);
            if ($chunk === false || $chunk === '') { @fclose($sock); unset($candidates[$idx]); continue; }
            $candidates[$idx]['buf'] .= $chunk;
            if (strpos($candidates[$idx]['buf'], "\n") !== false) {
                $line = substr($candidates[$idx]['buf'], 0, strcspn($candidates[$idx]['buf'], "\r\n"));
                if (strlen($line) >= 3 && substr($line, 0, 3) === '220') {
                    // Hand back a blocking socket with a normal timeout — everything downstream
                    // (smtp_cmd/smtp_read_response) expects blocking semantics like the original
                    // sequential smtp_handshake() always provided.
                    stream_set_blocking($sock, true);
                    stream_set_timeout($sock, 12);
                    $key = $candidates[$idx]['host'] . ':' . $candidates[$idx]['port'];
                    $winnersByKey[$key] = ['sock' => $sock, 'host' => $candidates[$idx]['host'], 'port' => $candidates[$idx]['port'], 'ssl' => $candidates[$idx]['ssl']];
                } else {
                    @fclose($sock);
                }
                unset($candidates[$idx]);
            }
        }

        // Drop anything that's been sitting in the banner phase past its own short deadline —
        // don't let one tarpitting server hold the whole race hostage until the global deadline.
        foreach ($candidates as $idx => $c) {
            if ($c['phase'] === 'banner' && $c['banner_deadline'] !== null && microtime(true) > $c['banner_deadline']) {
                @fclose($c['sock']);
                unset($candidates[$idx]);
            }
        }
    }

    // Anything still pending when the budget ran out gets dropped (never got a banner in time).
    foreach ($candidates as $cand) {
        if (is_resource($cand['sock'])) @fclose($cand['sock']);
    }

    // Re-order into the caller's original host-then-port preference so downstream verdict logic
    // runs in exactly the same relative sequence the fully-sequential version always used.
    $ordered = [];
    foreach ($hosts as $host) {
        foreach ($portMatrix as $pm) {
            $key = $host . ':' . $pm['port'];
            if (isset($winnersByKey[$key])) $ordered[] = $winnersByKey[$key];
        }
    }
    return $ordered;
}

// ─── Batch SMTP verification: one connection, many RCPTs, for a single domain ─────────────────
// From email_verification_idea.pdf's "Reuse Connections" + "SMTP Optimization" sections: connect
// once per domain and run every account at that domain through the SAME connection (one EHLO,
// one MAIL FROM, many RCPT TOs) instead of a full connect->EHLO->MAIL FROM->RCPT->QUIT cycle per
// email. Bulk pipeline only (bulk/worker.php) — smtp_verify() (the single-email HTTP path) is
// untouched; connection reuse has nothing to reuse across when there's only one email.
//
// CONFIRMED LIVE (direct raw-socket test against gmail-smtp-in.l.google.com, independent of this
// function): Gmail correctly rejects the FIRST RCPT on a connection with a real 550, then accepts
// every subsequent RCPT on that SAME connection with 250 2.1.5 OK regardless of whether the
// mailbox exists — a documented anti-harvesting defense specifically aimed at defeating this exact
// "one connection, many RCPTs" technique. Blindly following the doc's advice here would turn real
// invalid Gmail addresses into false "valid" results for every RCPT after the first. So: reuse is
// capped at 1 RCPT per connection (i.e. effectively disabled, same as the non-batch path) for
// known strict major providers — reusing is_known_non_catchall_provider(), the exact same list
// classification.php already uses because these providers are documented to have defensive/
// inconsistent SMTP behavior. Every other domain (smaller/corporate mail servers, which don't run
// this defense) still gets the real throughput win.
// Returns [account => ['verdict'=>string,'reason'=>string], ...] for every account in $accounts.
function smtp_verify_batch($conn, string $domain, array $accounts, array $mailFroms, $workerIp = null, int $maxRcptPerConn = 100, ?string $workerName = null, ?string $batchId = null): array
{
    $results = [];
    if (empty($accounts)) return $results;
    if (is_known_non_catchall_provider($domain)) $maxRcptPerConn = 1;

    // Domain-level catch-all cache — same policy smtp_verify() already uses: a domain already
    // known catch-all needs zero SMTP round trips for any account here.
    $cached = domain_cache_get($conn, $domain);
    if ($cached !== null && ($cached['verdict'] ?? '') === 'catch_all') {
        $reason = ($cached['reason'] ?? '') . ' [domain cache]';
        foreach ($accounts as $acct) $results[$acct] = ['verdict' => 'catch_all', 'reason' => $reason];
        return $results;
    }

    $mxTiers = resolve_mx_tiers($conn, $domain);
    if (empty($mxTiers)) $mxTiers = [[$domain]];
    $hostsToTry = array_merge(...$mxTiers);

    // Known always-accept-all providers (Yahoo etc.) — same short-circuit smtp_probe_mx_tiers() uses.
    foreach ($hostsToTry as $checkHost) {
        $pt = smtp_is_accept_all_provider($checkHost);
        if ($pt !== false) {
            $reason = "Accept-all provider ($pt): cannot verify individual mailboxes via SMTP";
            domain_cache_set($conn, $domain, 'catch_all', $reason, $checkHost);
            foreach ($accounts as $acct) $results[$acct] = ['verdict' => 'catch_all', 'reason' => $reason];
            return $results;
        }
    }

    $portMatrix = [
        ['port' => 25,  'ssl' => false],
        ['port' => 587, 'ssl' => false],
        ['port' => 465, 'ssl' => true],
    ];

    // Cap concurrent connections to the same provider across all bulk workers (Redis-backed;
    // no-op on the single-email HTTP path — see smtp_provider_lock_acquire()). Acquired once for
    // this domain's whole batch rather than per reconnect attempt, since it's the same provider
    // either way.
    $provider = detect_smtp_provider($hostsToTry[0] ?? $domain);
    smtp_provider_lock_acquire($provider);

    $pending = $accounts;
    $catchAllChecked = false;
    // Counts CONSECUTIVE rounds that made zero progress (not total rounds) — with
    // $maxRcptPerConn=1 (forced for known strict providers, see above), a 5-account domain
    // genuinely needs 5 successful rounds, one fresh connection each; that must not burn down the
    // same budget meant for actual failures (connection refused, handshake failing before even one
    // RCPT). A round that processes at least one account resets this back to zero.
    $consecutiveFailures = 0;
    $maxConsecutiveFailures = 3;
    while (!empty($pending) && $consecutiveFailures < $maxConsecutiveFailures) {
        $beforeCount = count($pending);
        $liveConnections = [];
        foreach ($mxTiers as $tierHosts) {
            $liveConnections = smtp_race_ports($tierHosts, $portMatrix, $workerIp, 8);
            if (!empty($liveConnections)) break; // one working connection is enough for this round
        }
        // Heartbeat for the connection-finding phase specifically — everything from here up through
        // resolve_mx_tiers()/smtp_race_ports() runs BEFORE the per-email progress heartbeat in
        // bulk_process_one_domain_group() ever gets a chance to fire, and each round here can
        // legitimately take a while: up to 3 mxTiers x 3 ports x an 8s connect timeout = up to 72s
        // PER ROUND, times up to $maxConsecutiveFailures rounds. Confirmed live: a worker stuck on a
        // genuinely slow real domain (kenexa.com) showed as "stale" in the live dashboard for 6+
        // minutes with zero events logged, because this whole phase — the actual reason it was
        // taking so long — was invisible to worker_activity_log() entirely.
        if ($workerName !== null) {
            worker_activity_log($workerName, 'progress', [
                'batch_id' => $batchId, 'domain' => $domain,
                'detail' => empty($liveConnections) ? 'connecting (retry)' : 'connected',
            ]);
        }
        if (empty($liveConnections)) {
            $consecutiveFailures++;
            continue; // transient — try again rather than giving up on everything immediately
        }
        $live = $liveConnections[0];
        foreach (array_slice($liveConnections, 1) as $extra) @fclose($extra['sock']); // only need one

        $batchRes = smtp_handshake_batch_on_socket($live['sock'], $live['port'], $live['ssl'], $domain, $pending, $mailFroms, $maxRcptPerConn);
        foreach ($batchRes['results'] as $acct => $r) $results[$acct] = $r;
        $pending = $batchRes['remaining']; // whatever the cap or a mid-batch drop left unprocessed
        $consecutiveFailures = (count($pending) < $beforeCount) ? 0 : $consecutiveFailures + 1;

        // "Detect Catch-all Once" — as soon as the batch has produced one 'valid' verdict on a
        // domain that isn't a known non-catch-all provider, probe a single bogus address (reusing
        // the existing smtp_probe_bogus_address() helper) and relabel every 'valid' result in this
        // batch if the domain turns out to accept anything. Runs at most once per domain, not once
        // per email.
        if (!$catchAllChecked && !is_known_non_catchall_provider($domain)) {
            $anyValid = false;
            foreach ($batchRes['results'] as $r) { if (($r['verdict'] ?? '') === 'valid') { $anyValid = true; break; } }
            if ($anyValid) {
                $catchAllChecked = true;
                $bogus = 'random_very_unlikely_user_' . random_int(100000000, 999999999) . '@' . $domain;
                $bogusResult = smtp_probe_bogus_address($live['host'], $live['port'], $live['ssl'], $bogus);
                if ($bogusResult === 'accept') {
                    $reason = 'Catch-all domain (bogus address accepted)';
                    domain_cache_set($conn, $domain, 'catch_all', $reason, $live['host']);
                    foreach ($results as $acct => $r) {
                        // Preserves 'steps'/'total_time_sec' from the original RCPT result — a
                        // plain overwrite here would silently drop the connection trace that
                        // smtp_verify()'s batch-precomputed path (see there) needs to write the
                        // full email_validations.log entry, leaving only the one-line verdict.
                        if (($r['verdict'] ?? '') === 'valid') {
                            $results[$acct] = array_merge($r, ['verdict' => 'catch_all', 'reason' => $reason]);
                        }
                    }
                }
            }
        }
    }
    foreach ($pending as $acct) {
        if (!isset($results[$acct])) $results[$acct] = ['verdict' => 'unknown', 'reason' => 'SMTP batch exhausted reconnect attempts'];
    }
    smtp_provider_lock_release($provider);
    return $results;
}

// Continues an already-connected, banner-received socket for smtp_verify_batch(): EHLO once,
// MAIL FROM once, then RCPT TO for each account IN ORDER, stopping at $maxRcptPerConn or the
// first sign the server dropped the connection. Returns ['results'=>[account=>['verdict'=>,
// 'reason'=>], ...], 'remaining'=>array of accounts not yet attempted (goes back through
// smtp_verify_batch()'s reconnect loop on a fresh connection).
function smtp_handshake_batch_on_socket($sock, $port, $ssl, string $domain, array $accounts, array $mailFroms, int $maxRcptPerConn): array
{
    $identity = smtp_identity();
    $batchStart = microtime(true);
    $stepTime = $batchStart;
    // Shared setup steps (EHLO/STARTTLS/MAIL FROM) — happen ONCE, prefixed onto every account's
    // own step list below via evlog_make_step() (pure, no global state — see logging.php).
    $sharedSteps = [];
    $mk = function (string $step, string $detail) use (&$stepTime, $batchStart): array {
        $entry = evlog_make_step($step, $detail, $stepTime, $batchStart);
        $stepTime = microtime(true);
        return $entry;
    };

    $ehloResp = smtp_cmd($sock, 'EHLO ' . $identity['ehlo'], 10);
    $sharedSteps[] = $mk('ehlo', 'sent: EHLO ' . $identity['ehlo'] . ' | reply: ' . trim($ehloResp));
    if (substr($ehloResp, 0, 3) !== '250') { @fclose($sock); return ['results' => [], 'remaining' => $accounts]; }
    $supportsStartTLS = (stripos($ehloResp, 'STARTTLS') !== false);

    if (!$ssl && $supportsStartTLS) {
        $tlsResp = smtp_cmd($sock, 'STARTTLS', 8);
        $sharedSteps[] = $mk('starttls', 'sent: STARTTLS | reply: ' . trim($tlsResp));
        if (substr($tlsResp, 0, 3) === '220') {
            $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]]);
            stream_context_set_option($sock, 'ssl', 'verify_peer', false);
            stream_context_set_option($sock, 'ssl', 'verify_peer_name', false);
            stream_context_set_option($sock, 'ssl', 'allow_self_signed', true);
            $cm = STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                $cm = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT | STREAM_CRYPTO_METHOD_TLS_CLIENT;
            }
            if (@stream_socket_enable_crypto($sock, true, $cm)) {
                $ehloResp2 = smtp_cmd($sock, 'EHLO ' . $identity['ehlo'], 10);
                $sharedSteps[] = $mk('ehlo_post_tls', 'sent: EHLO ' . $identity['ehlo'] . ' | reply: ' . trim($ehloResp2));
                if (substr($ehloResp2, 0, 3) !== '250') { @fclose($sock); return ['results' => [], 'remaining' => $accounts]; }
            }
        }
    }

    // MAIL FROM once for the whole batch — RFC 5321 §3.3: one MAIL FROM covers every RCPT TO that
    // follows, until RSET/QUIT. This IS the "reuse connections" optimization.
    $mailFromAccepted = false;
    foreach ($mailFroms as $mf) {
        $mfResp = smtp_cmd($sock, "MAIL FROM:<$mf>", 5);
        $sharedSteps[] = $mk('mail_from', "sent: MAIL FROM:<$mf> | reply: " . trim($mfResp));
        if (substr($mfResp, 0, 3) === '250') { $mailFromAccepted = true; break; }
    }
    if (!$mailFromAccepted) {
        @smtp_cmd($sock, 'QUIT', 2); @fclose($sock);
        return ['results' => [], 'remaining' => $accounts];
    }

    $results = [];
    $count = 0;
    foreach ($accounts as $acct) {
        if ($count >= $maxRcptPerConn) break; // cap reached — rest gets a fresh connection
        $email = "$acct@$domain";
        $rcptResp = smtp_cmd($sock, "RCPT TO:<$email>", 7);
        $rcptStep = $mk('rcpt_to', "sent: RCPT TO:<$email> | reply: " . ($rcptResp === '' ? '(no response — connection dropped)' : trim($rcptResp)));
        if ($rcptResp === '') break; // connection dropped mid-batch
        $parsed = smtp_parse_rcpt_verdict(substr($rcptResp, 0, 3), $rcptResp);
        // 'steps'/'total_time_sec' ride along with the verdict through smtp_verify_batch() ->
        // smtp_batch_result_stash() -> smtp_verify()'s batch-precomputed path, which writes the
        // actual email_validations.log entry once it has the FINAL verdict (a raw 'valid' RCPT
        // here can still get relabeled to 'catch_all' by the caller's post-hoc bogus-address
        // check — logging here would capture the pre-relabel verdict instead of the real one).
        $results[$acct] = [
            'verdict' => $parsed['verdict'],
            'reason'  => $parsed['reason'],
            'steps'   => array_merge($sharedSteps, [$rcptStep]),
            'total_time_sec' => microtime(true) - $batchStart,
        ];
        $count++;
    }

    @smtp_cmd($sock, 'QUIT', 2);
    @fclose($sock);
    return ['results' => $results, 'remaining' => array_slice($accounts, $count)];
}

// ─── Catch-all detection: test a random bogus address at the domain ──────────────────────────
// Returns true if server is catch-all, false if not, null if inconclusive
// Probes ONE bogus address on a fresh connection. Returns 'accept', 'reject', or 'inconclusive'
// (banner/connect/EHLO/MAIL FROM failure — the probe never got far enough to mean anything).
function smtp_probe_bogus_address($host, $port, $ssl, $bogusEmail)
{
    $sock = smtp_open_connection($host, $port, 4, $ssl);
    if (!$sock) return 'inconclusive';
    stream_set_blocking($sock, true);
    stream_set_timeout($sock, 4);
    $banner = smtp_read_response($sock, 3);
    if (strlen($banner) === 0 || substr($banner, 0, 3) !== '220') { @fclose($sock); return 'inconclusive'; }
    $identity = smtp_identity();
    smtp_cmd($sock, 'EHLO ' . $identity['ehlo'], 4);
    $mfResp = smtp_cmd($sock, 'MAIL FROM:<' . $identity['mail_froms'][0] . '>', 4);
    if (substr($mfResp, 0, 3) !== '250') { @smtp_cmd($sock, 'QUIT', 2); @fclose($sock); return 'inconclusive'; }
    $rcptResp = smtp_cmd($sock, "RCPT TO:<$bogusEmail>", 4);
    $rcptCode = substr($rcptResp, 0, 3);
    @smtp_cmd($sock, 'QUIT', 2);
    @fclose($sock);
    if ($rcptCode === '250' || $rcptCode === '251') return 'accept';
    if (in_array($rcptCode, ['550', '551', '553'], true)) return 'reject';
    return 'inconclusive';
}

// ─── Catch-all detection: probe several DIFFERENTLY-SHAPED bogus addresses ────────────────────
// A single bogus-address probe can be fooled by a mail system that behaves inconsistently
// probe-to-probe. Confirmed concretely on TWO separate live Microsoft 365 tenants (texspin.com,
// then canarabank.com): the exact same probe pattern was accepted on one connection and rejected
// on another, with no reliable correlation to how "fake-looking" the local part was — this isn't
// a pattern-matching weakness, it's genuine non-determinism from EOP's own distributed frontend
// (different connections land on different proxy instances with different current state). No
// fixed number of probes makes this deterministic, but more independent samples with a stricter
// reject requirement substantially lowers the odds of a false "not catch-all" conclusion: with a
// per-probe accept-rate of p, the chance all N probes happen to avoid an accept is (1-p)^N — going
// from 3 probes to 5, and requiring 4 clean rejects instead of 2, roughly halves that chance again
// for the same underlying p. Small delays between probes also avoid firing a rapid burst at the
// same domain, which live testing suggests can itself escalate anti-abuse throttling mid-check.
function smtp_detect_catchall($host, $port, $domain, $ssl = false)
{
    $bogusCandidates = [
        'zcatchall_' . bin2hex(random_bytes(6)) . '@' . $domain,
        bin2hex(random_bytes(10)) . '@' . $domain,
        'nonexistent.' . bin2hex(random_bytes(8)) . '@' . $domain,
        'probe.' . bin2hex(random_bytes(7)) . '@' . $domain,
        bin2hex(random_bytes(9)) . '.check@' . $domain,
    ];

    $rejectCount = 0;
    foreach ($bogusCandidates as $i => $bogus) {
        if ($i > 0) usleep(250000); // 250ms between probes — avoid a rapid-fire burst at one domain
        $result = smtp_probe_bogus_address($host, $port, $ssl, $bogus);
        if ($result === 'accept') {
            return true; // one confirmed accept is enough to prove unreliable/catch-all behavior
        }
        if ($result === 'reject') {
            $rejectCount++;
        }
        // 'inconclusive' — move on to the next candidate, doesn't count either way
    }

    // Require at least 4 of 5 clean, consistent rejections before trusting "not catch-all" — a
    // single reject (or even two) could themselves have been the inconsistent ones, as seen live
    // on both texspin.com and canarabank.com.
    if ($rejectCount >= 4) return false;
    return null; // not enough consistent signal either way — treated as inconclusive upstream
}

// ─── Main smtp_verify (replaces old monolithic function) ─────────────────────────────────────
function smtp_verify($conn, $email_id)
{
    $stmt = $conn->prepare("SELECT raw_emailid, sp_domain FROM emails WHERE id = ? LIMIT 1");
    if (!$stmt) return ['error' => 'db_prepare'];
    $stmt->bind_param('i', $email_id);
    $stmt->execute();
    $res = $stmt->get_result();
    if (!$row = $res->fetch_assoc()) { $stmt->close(); return ['error' => 'not_found']; }
    $email  = $row['raw_emailid'];
    $domain = strtolower($row['sp_domain']);
    $stmt->close();

    // Starts the step-by-step trace this whole function writes to storage/email_validations.log
    // on every return path below (see evlog_finish() calls) — includes.modules/logging.php.
    evlog_reset($email);

    // A bulk domain-grouped worker may have already gotten this email's verdict via ONE shared
    // connection covering every account at this domain (smtp_verify_batch()) — use that instead
    // of opening our own connection. No-op on the single-email HTTP path and on the original
    // flat-queue bulk worker, since nothing ever populates the stash there.
    $batchVerdict = smtp_batch_result_stash($email);
    if ($batchVerdict !== null) {
        $finalVerdict = $batchVerdict['verdict'];
        $finalReason  = $batchVerdict['reason'];
        $dsMap  = ['valid' => 1, 'risky' => 1, 'invalid' => 0, 'unknown' => 1, 'greylisted' => 1, 'catch_all' => 1, 'do_not_mail' => 0];
        $ds     = $dsMap[$finalVerdict] ?? 0;
        $rcptOk = in_array($finalVerdict, ['valid', 'catch_all'], true);
        $steps  = ['smtp_connection' => true, 'ehlo' => true, 'starttls' => false, 'mail_from' => true, 'rcpt_to' => $rcptOk];
        smtp_log($email, 'BATCH_PRECOMPUTED', "domain:$domain verdict:$finalVerdict (from shared batch connection)");
        // Uses the DETAILED per-step trace smtp_handshake_batch_on_socket() built for this exact
        // account (evlog_write() instead of evlog_finish() — this branch never used the
        // reset/step global buffer for the real conversation, since that happened in a different
        // function call entirely, possibly even a different worker process's earlier iteration in
        // the same domain group). Falls back to an empty trace for the short-circuit paths in
        // smtp_verify_batch() that never opened a connection at all (domain cache hit, known
        // accept-all provider) — still logs the verdict, just with nothing to show step-by-step.
        evlog_write(
            $email, $domain, $finalVerdict,
            $batchVerdict['steps'] ?? [],
            $batchVerdict['total_time_sec'] ?? 0.0,
            ['reason' => $finalReason, 'source' => 'batch_shared_connection']
        );
        $up = $conn->prepare("UPDATE emails SET domain_status = ?, domain_processed = 1, validation_status = ?, validation_response = ? WHERE id = ?");
        if ($up) { $up->bind_param('issi', $ds, $finalVerdict, $finalReason, $email_id); $up->execute(); $up->close(); }
        return [
            'email' => $email, 'domain' => $domain, 'attempted' => true, 'ip' => null,
            'steps' => $steps, 'validation_status' => $finalVerdict, 'validation_response' => $finalReason,
            'domain_status' => $ds, 'hosts_tried' => [], 'spam_blocked_count' => 0,
        ];
    }

    // Resolves (and caches for the rest of this request) which sending identity to use — static
    // per-node override if configured, otherwise the next slot in the round-robin pool. Every
    // downstream smtp_identity() call in this request (smtp_handshake_on_socket(),
    // smtp_probe_bogus_address()) reuses this exact identity instead of re-resolving.
    $sendingIdentity = smtp_identity($conn);
    smtp_log($email, 'START', "v2 verification for email_id:$email_id domain:$domain identity:{$sendingIdentity['ehlo']}");

    // ── Domain-level cache check ───────────────────────────────────────────────────────────────
    // Only catch_all is cached at domain level (permanent domain trait).
    // Invalid/risky/unknown are NEVER served from domain cache — always re-verified fresh.
    $cached = domain_cache_get($conn, $domain);
    if ($cached !== null) {
        if (($cached['verdict'] ?? '') === 'catch_all') {
            smtp_log($email, 'CACHE_HIT', "Domain $domain cached as catch_all");
            $cachedVerdict = 'catch_all';
            $cachedReason  = ($cached['reason'] ?? '') . ' [domain cache]';
            $up = $conn->prepare("UPDATE emails SET domain_status=1, domain_processed=1, validation_status=?, validation_response=? WHERE id=?");
            if ($up) { $up->bind_param('ssi', $cachedVerdict, $cachedReason, $email_id); $up->execute(); $up->close(); }
            // Propagate to unprocessed peers at same domain
            propagate_domain_cache_to_peers($conn, $domain, $cachedVerdict, $cached['reason'] ?? '', $email_id);
            evlog_step('domain_cache_hit', "Domain $domain already known catch-all: $cachedReason");
            evlog_finish($domain, $cachedVerdict, ['reason' => $cachedReason, 'source' => 'domain_catch_all_cache']);
            return [
                'email'               => $email,
                'domain'              => $domain,
                'attempted'           => false,
                'ip'                  => $cached['mx_host'] ?? null,
                'steps'               => ['smtp_connection'=>true,'ehlo'=>true,'starttls'=>true,'mail_from'=>true,'rcpt_to'=>true],
                'validation_status'   => $cachedVerdict,
                'validation_response' => $cachedReason,
                'domain_status'       => 1,
                'hosts_tried'         => [],
                'spam_blocked_count'  => 0,
            ];
        } else {
            // Stale non-catch_all entry (invalid/risky/unknown) — delete it and re-probe fresh
            $dc = strtolower($domain);
            $stmtDc = $conn->prepare("DELETE FROM smtp_domain_cache WHERE domain = ?");
            $stmtDc->bind_param('s', $dc);
            $stmtDc->execute();
            $stmtDc->close();
            smtp_log($email, 'CACHE_BYPASS', "Domain $domain cached as {$cached['verdict']} — deleting, will re-verify");
        }
    }

    // ── Resolve worker IP (consistent per-domain outbound IP for greylist trust) ────────────
    $workerIp = smtp_worker_ip_for_domain($domain); // null = use OS default

    $result = [
        'email'             => $email,
        'domain'            => $domain,
        'attempted'         => false,
        'ip'                => null,
        'steps'             => ['smtp_connection' => false, 'ehlo' => false, 'starttls' => false, 'mail_from' => false, 'rcpt_to' => false],
        'validation_status' => 'unknown',
        'validation_response' => null,
        'domain_status'     => 0,
        'hosts_tried'       => [],
        'spam_blocked_count' => 0,
    ];

    // ── MX lookup (robust: getmxrr + dns_get_record fallback) ─────────────────────────────────
    // Grouped by priority tier so same-priority hosts (the common case for large providers, e.g.
    // Yahoo's mta5/6/7.am0.yahoodns.net all at priority 1) can be raced concurrently below, while
    // a genuinely different backup priority is still only tried after the primary tier fails.
    $mxTiers = resolve_mx_tiers($conn, $domain);
    // If absolutely nothing resolves, fall back to trying the domain itself (rare edge case)
    if (empty($mxTiers)) $mxTiers = [[$domain]];
    $hostsToTry = array_merge(...$mxTiers); // flat view, used for display/hasMX checks below
    evlog_step('mx_lookup', empty($hostsToTry)
        ? 'No MX/A records found'
        : 'MX hosts (' . mx_resolution_source($domain) . '): ' . implode(', ', $hostsToTry));

    // Port order to attempt: 25 → 587 (STARTTLS) → 465 (SSL)
    // For known providers, use the order that works fastest
    $portMatrix = [
        ['port' => 25,  'ssl' => false],
        ['port' => 587, 'ssl' => false],
        ['port' => 465, 'ssl' => true],
    ];

    $mailFroms = $sendingIdentity['mail_froms'];

    // Hard wall-clock ceiling for the whole probing phase, independent of how many MX hosts/tiers
    // a domain has. Without this, a domain with several priority tiers (or several already-
    // connected-but-then-idle-too-long sockets from the same race batch, which some servers drop
    // mid-handshake) can chain worst-case waits far past anything reasonable for a single request.
    // Whatever verdict has been found by the time this trips is what gets used below —
    // 'unknown' still gets the existing MX-based risky/invalid fallback treatment.
    $smtpDeadline = microtime(true) + 20;

    $probeStart = microtime(true);
    $probe = smtp_probe_mx_tiers($conn, $email, $domain, $email_id, $mxTiers, $portMatrix, $mailFroms, $workerIp, $smtpDeadline, $result);
    $finalVerdict = $probe['verdict'];
    $finalReason  = $probe['reason'];
    $finalSteps   = $probe['steps'];
    $usedPort     = $probe['usedPort'];

    // Per-domain SMTP behaviour stats (avg response time, last failure) — lets the caller (or a
    // future worker-allocation heuristic) see which domains are slow/flaky without re-deriving it
    // from raw logs. 'Failure' here means the SMTP conversation itself didn't yield a clean
    // answer (risky/unknown/greylisted/spam_block) — NOT 'invalid', which is a clean, working
    // negative result, not an operational failure.
    record_smtp_domain_stats($conn, $domain, (int) round((microtime(true) - $probeStart) * 1000),
        !in_array($finalVerdict, ['risky', 'unknown', 'greylisted', 'spam_block'], true));

    // ── Store domain-level verdict in cache ───────────────────────────────────────────────────
    // Only cache catch_all — all other results (invalid, risky, unknown) are NOT cached.
    // This means invalid/risky emails are always re-verified on next request (fresh SMTP probe).
    if ($finalVerdict === 'catch_all') {
        domain_cache_set($conn, $domain, $finalVerdict, $finalReason, $hostsToTry[0] ?? '', $usedPort);
        propagate_domain_cache_to_peers($conn, $domain, $finalVerdict, $finalReason, $email_id);
    }

    // ── Post-SMTP heuristics: if still unknown/risky, use domain signals ──────────────────────
    if ($finalVerdict === 'unknown') {
        // All SMTP attempts gave no response (port blocked, no banner, etc.)
        // Rely on domain - if MX/domain resolves, treat as risky (could be valid, can't confirm)
        $hasMX = !empty($hostsToTry) && $hostsToTry[0] !== $domain;
        if ($hasMX) {
            $finalVerdict = 'risky';
            $finalReason  = 'SMTP unreachable from this server (outbound port blocked). Domain and MX records valid.';
            smtp_log($email, 'HEURISTIC', "SMTP unreachable - domain valid - marking risky");
        } else {
            $finalVerdict = 'invalid';
            $finalReason  = 'No MX records and no SMTP response';
        }
    }

    // Map result to DB domain_status
    $dsMap = ['valid' => 1, 'risky' => 1, 'invalid' => 0, 'unknown' => 1, 'greylisted' => 1, 'catch_all' => 1, 'do_not_mail' => 0];
    $ds = $dsMap[$finalVerdict] ?? 0;

    // Ensure validation_status column exists (best-effort, once)
    static $vsColChecked = false;
    if (!$vsColChecked) {
        $vsColChecked = true;
        $vsRes = @$conn->query("SELECT column_name FROM information_schema.columns WHERE table_name = 'emails' AND column_name = 'validation_status'");
        if ($vsRes && $vsRes->num_rows === 0) {
            @$conn->query("ALTER TABLE emails ADD COLUMN validation_status VARCHAR(20) DEFAULT NULL");
        }
    }

    $up = $conn->prepare("UPDATE emails SET domain_status = ?, domain_processed = 1, validation_status = ?, validation_response = ? WHERE id = ?");
    if ($up) {
        $up->bind_param('issi', $ds, $finalVerdict, $finalReason, $email_id);
        $up->execute();
        $up->close();
    }

    $result['validation_status']   = $finalVerdict;
    $result['domain_status']       = $ds;
    $result['validation_response'] = $finalReason;
    $result['steps']               = $finalSteps;

    evlog_step('final_verdict', "$finalVerdict — $finalReason");
    // 'step_flags', NOT 'steps' — evlog_finish() already puts the detailed step-by-step trace
    // under the 'steps' key itself; using the same name here would silently overwrite it, since
    // this $extra array is merged in after the base entry.
    evlog_finish($domain, $finalVerdict, [
        'reason'      => $finalReason,
        'source'      => 'live_smtp_probe',
        'ip'          => $result['ip'] ?? null,
        'port'        => $usedPort,
        'step_flags'  => $finalSteps,
    ]);
    return $result;
}

// ─── Probe every MX tier in priority order, return the decisive (or best-effort) verdict ─────
// Extracted from smtp_verify() to replace its former goto-based early-exit control flow with
// plain `return`s — behaviour is unchanged (same per-tier/per-connection decision logic, same
// early-exit points), only the mechanism for exiting the nested loops changed.
// Returns ['verdict'=>string, 'reason'=>string, 'steps'=>array, 'usedPort'=>?int].
function smtp_probe_mx_tiers($conn, $email, $domain, $email_id, array $mxTiers, array $portMatrix, array $mailFroms, $workerIp, $smtpDeadline, array &$result)
{
    $finalVerdict = 'unknown';
    $finalReason  = 'No SMTP response from any MX host/port combination';
    $finalSteps   = $result['steps'];
    $usedPort     = null;

    foreach ($mxTiers as $tierHosts) {
        if (microtime(true) > $smtpDeadline) {
            smtp_log($email, 'DEADLINE', 'Overall SMTP probing time budget exceeded, stopping with best-known verdict');
            break;
        }
        $result['hosts_tried'] = array_merge($result['hosts_tried'], $tierHosts);
        $result['ip'] = $tierHosts[0];
        $result['attempted'] = true;

        // Known always-accept-all providers — no SMTP verification possible from external IPs
        // Yahoo accepts ANY RCPT TO at SMTP level for anti-harvesting
        $acceptAllHost = null; $acceptAllProviderType = false;
        foreach ($tierHosts as $checkHost) {
            $pt = smtp_is_accept_all_provider($checkHost);
            if ($pt !== false) { $acceptAllHost = $checkHost; $acceptAllProviderType = $pt; break; }
        }
        if ($acceptAllProviderType !== false) {
            $result['validation_status']   = 'catch_all';
            $result['validation_response'] = 'Accept-all provider (' . $acceptAllProviderType . '): cannot verify individual mailboxes via SMTP';
            $result['domain_status']       = 1;
            $result['steps'] = ['smtp_connection'=>true,'ehlo'=>true,'starttls'=>true,'mail_from'=>true,'rcpt_to'=>true];
            $finalVerdict = 'catch_all';
            $finalReason  = 'Accept-all (catch-all) server: accepts any address at this domain';
            smtp_log($email, 'SKIP_PROVIDER', "Known accept-all provider ($acceptAllProviderType) - skipping SMTP");
            // Cache and propagate immediately
            domain_cache_set($conn, $domain, $finalVerdict, $finalReason, $acceptAllHost);
            propagate_domain_cache_to_peers($conn, $domain, $finalVerdict, $finalReason, $email_id);
            return ['verdict' => $finalVerdict, 'reason' => $finalReason, 'steps' => $result['steps'], 'usedPort' => $usedPort];
        }

        // Connect to every (host, port) combination in this priority tier concurrently instead
        // of one at a time — same per-connection verdict handling below, just without paying a
        // serial connect-timeout for every host/port this tier doesn't answer on before reaching
        // the one that does. Same-priority hosts are RFC-interchangeable, so racing across them
        // (not just across ports on one host) is spec-correct.
        $raceBudget = max(2, min(10, $smtpDeadline - microtime(true)));
        $liveConnections = smtp_race_ports($tierHosts, $portMatrix, $workerIp, $raceBudget);

        foreach ($liveConnections as $live) {
            if (microtime(true) > $smtpDeadline) {
                smtp_log($email, 'DEADLINE', 'Time budget exceeded mid-tier, closing remaining pre-connected sockets');
                @fclose($live['sock']);
                continue;
            }
            $host = $live['host']; $port = $live['port']; $ssl = $live['ssl'];
            smtp_log($email, 'ATTEMPT', "Handshaking $host:$port ssl=" . ($ssl ? '1' : '0') . " (already connected via race)");
            evlog_step('connect', "Connected to $host:$port" . ($ssl ? ' (implicit TLS)' : ''));

            $res = smtp_handshake_on_socket($live['sock'], $port, $ssl, $email, $mailFroms);

            if ($res === false) {
                smtp_log($email, 'SKIP', "Handshake failed after connect on $host:$port, trying next");
                continue; // try next port
            }

            // Store best steps
            if (!empty($res['steps'])) {
                foreach ($res['steps'] as $k => $v) {
                    if ($v) $finalSteps[$k] = true;
                }
            }
            $usedPort = $port;
            $verdict = $res['verdict'];
            $reason  = $res['reason'] ?? '';

            smtp_log($email, 'RCPT_VERDICT', "Host:$host Port:$port Verdict:$verdict Reason:" . substr($reason, 0, 120));

            // ── Catch-all detection before accepting "valid" ───────────────────────────────
            if ($verdict === 'valid') {
                // Skip the second SMTP connection entirely for providers documented to never run
                // catch-all on consumer mailboxes (Gmail/Yahoo/Outlook/iCloud) — saves ~1.5-2s per
                // valid result (a real, measured second full connect+EHLO+MAIL FROM+RCPT cycle)
                // with no accuracy cost, since the answer for these providers is already known.
                $isCatchAll = is_known_non_catchall_provider($domain)
                    ? false
                    : smtp_detect_catchall($host, $port, $domain, $ssl);
                if ($isCatchAll === true) {
                    // Server accepts everything - use explicit catch_all status
                    $finalVerdict = 'catch_all';
                    $finalReason  = 'Accept-all (catch-all) server: accepts any address at this domain';
                    smtp_log($email, 'CATCHALL', "Catch-all detected on $host - marking catch_all");
                    // Cache and propagate immediately so peers skip SMTP entirely
                    domain_cache_set($conn, $domain, $finalVerdict, $finalReason, $host, $port);
                    propagate_domain_cache_to_peers($conn, $domain, $finalVerdict, $finalReason, $email_id);
                } elseif ($isCatchAll === false) {
                    // Confirmed valid: server explicitly rejected the bogus address
                    $finalVerdict = 'valid';
                    $finalReason  = $reason;
                    smtp_log($email, 'RESULT', "EMAIL VALID on $host:$port");
                    // valid results are per-email, do NOT cache at domain level
                } else {
                    // null = inconclusive (catch-all probe could not connect / IP blocked on second conn)
                    // Cannot confirm mailbox exists — mark risky to avoid false positives
                    $finalVerdict = 'risky';
                    $finalReason  = 'Catch-all status inconclusive: secondary SMTP probe blocked or unreachable';
                    smtp_log($email, 'CATCHALL_UNKNOWN', "Catch-all probe inconclusive on $host - marking risky");
                }
                $finalSteps = $res['steps'];
                return ['verdict' => $finalVerdict, 'reason' => $finalReason, 'steps' => $finalSteps, 'usedPort' => $usedPort]; // Stop all retries immediately
            }

            if ($verdict === 'invalid') {
                $finalVerdict = 'invalid';
                $finalReason  = $reason;
                $finalSteps   = $res['steps'];
                smtp_log($email, 'RESULT', "EMAIL INVALID on $host:$port - $reason");
                return ['verdict' => $finalVerdict, 'reason' => $finalReason, 'steps' => $finalSteps, 'usedPort' => $usedPort];
            }

            if ($verdict === 'spam_block') {
                $result['spam_blocked_count']++;
                smtp_log($email, 'SPAM_BLOCK', "Spam block on $host:$port - trying next");
                // Sender blocked = cannot verify address existence; treat as greylisted (unknown)
                $finalVerdict = 'greylisted';
                $finalReason  = 'Sender IP blocked by anti-spam policy; cannot verify address existence';
                continue;
            }

            if ($verdict === 'risky') {
                $finalVerdict = 'risky';
                $finalReason  = $reason;
                // Don't give up - try other hosts/ports for a better answer
                continue;
            }

            // 'unknown' → continue trying
            $finalReason = $reason;
        }
        // If we got a definitive valid/invalid already, break host loop too
        if ($finalVerdict === 'valid' || $finalVerdict === 'invalid') break;
    }

    return ['verdict' => $finalVerdict, 'reason' => $finalReason, 'steps' => $finalSteps, 'usedPort' => $usedPort];
}
