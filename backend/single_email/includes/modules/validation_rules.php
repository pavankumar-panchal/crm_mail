<?php
// Syntax-level email/account validation, Gmail dot/plus-tag normalization, the compact
// response builder, and the exclude-list lookups (accounts/domains skipped from SMTP probing).

// Helper: build the minimal compact response
function build_compact($email, $statusLabel, $domain, $resolved_ip, $smtp_status, $ehlo, $rcpt, $reason, $extra = [])
{
    // These early-exit paths are deterministic input-validation/error cases (bad syntax, missing
    // field, DB failure), not an inconclusive SMTP probe — so they default to high confidence
    // rather than reusing compute_confidence_score(), which is about SMTP-verdict uncertainty.
    $confidence = $extra['confidence'] ?? (($statusLabel === 'valid') ? 100 : 95);
    // production compact response: exclude client_ip and reason
    return array_merge([
        'email' => $email ?? '',
        'status' => $statusLabel ?? 'unknown',
        'sub_status' => $extra['sub_status'] ?? '',
        'confidence' => $confidence,
        'free_email' => $extra['free_email'] ?? false,
        'domain' => $domain ?? '',
        'account' => $extra['account'] ?? '',
        'resolved_ip' => $resolved_ip ?? '',
        'mx_found' => $extra['mx_found'] ?? false,
        'mx_record' => $extra['mx_record'] ?? '',
        'smtp_provider' => $extra['smtp_provider'] ?? '',
        'smtp_status' => $smtp_status ?? 'unknown',
        'EHLO' => $ehlo ? 'valid' : 'invalid',
        'RCPT_to' => $rcpt ? 'valid' : 'invalid',
    ], !empty($extra['did_you_mean']) ? ['did_you_mean' => $extra['did_you_mean']] : []);
}

// Helpers copied/condensed from existing code
function normalize_gmail_for_processor($email)
{
    $parts = explode('@', strtolower(trim($email)));
    if (count($parts) !== 2) return $email;
    if ($parts[1] !== 'gmail.com') return $email;
    $local = explode('+', $parts[0])[0];
    $local = str_replace('.', '', $local);
    return $local . '@gmail.com';
}

function is_valid_account_name($account)
{
    if (strlen($account) < 1 || strlen($account) > 64) return false;
    // Must contain at least one letter or digit
    if (!preg_match('/[a-z0-9]/i', $account)) return false;
    // Allow: letters, digits, dots, hyphens, underscores, plus
    if (!preg_match('/^[a-z0-9][a-z0-9._+\-]*[a-z0-9]$/i', $account) && strlen($account) > 1) return false;
    // Single-char accounts (rare but valid)
    if (strlen($account) === 1 && !preg_match('/^[a-z0-9]$/i', $account)) return false;
    // No consecutive special chars
    if (preg_match('/[._+\-]{2,}/', $account)) return false;
    // Not all digits
    if (preg_match('/^[0-9]+$/', $account)) return false;
    return true;
}

// Basic full-email validation including account checks and IDN-safe domain handling
function is_valid_email($email)
{
    $email = trim($email);
    if ($email === '') return false;
    // quick filter
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return false;
    // split and verify lengths
    $parts = explode('@', $email);
    if (count($parts) !== 2) return false;
    $local = $parts[0];
    $domain = $parts[1];
    if (strlen($local) < 1 || strlen($local) > 64) return false;
    if (strlen($domain) < 1 || strlen($domain) > 255) return false;
    // account name rules
    if (!is_valid_account_name($local)) return false;
    return true;
}

function get_excluded_accounts($conn)
{
    $out = [];
    $tbl = $conn->query("SELECT table_name FROM information_schema.tables WHERE table_name = 'exclude_accounts'");
    if (!$tbl || $tbl->num_rows === 0) return $out;
    $res = $conn->query("SELECT account FROM exclude_accounts");
    if (!$res) return $out;
    while ($r = $res->fetch_assoc()) $out[] = strtolower(trim($r['account']));
    return $out;
}

function get_excluded_domains_with_ips($conn)
{
    $out = [];
    $tbl = $conn->query("SELECT table_name FROM information_schema.tables WHERE table_name = 'exclude_domains'");
    if (!$tbl || $tbl->num_rows === 0) return $out;
    $res = $conn->query("SELECT domain, ip_address FROM exclude_domains");
    if (!$res) return $out;
    while ($r = $res->fetch_assoc()) {
        $d = strtolower(trim($r['domain']));
        $ip = trim($r['ip_address']);
        if ($d !== '') $out[$d] = $ip;
    }
    return $out;
}
