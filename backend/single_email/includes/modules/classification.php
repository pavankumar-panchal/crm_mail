<?php
// Email/domain classification: disposable providers, role-based accounts, free-email
// providers, known non-catch-all majors, MX-hostname-to-provider-name mapping, and the
// sub_status/confidence scoring that turns raw SMTP signals into the API's response fields.

// ─── Disposable email domain list ─────────────────────────────────────────────────────────────
// Loads from config/disposable_domains.txt (500+ domains) with hardcoded fallback
function is_disposable_domain($domain)
{
    static $list = null;
    if ($list === null) {
        $list = [];
        // Try loading from the large external list first
        $file = APP_ROOT_DIR . '/config/disposable_domains.txt';
        if (is_readable($file)) {
            $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            foreach ($lines as $line) {
                $line = strtolower(trim($line));
                if ($line !== '' && $line[0] !== '#') {
                    $list[$line] = 1;
                }
            }
        }
        // Hardcoded fallback (core list always present even if file missing)
        $fallback = [
            'mailinator.com','guerrillamail.com','guerrillamail.net','guerrillamail.org',
            'guerrillamail.de','guerrillamail.biz','guerrillamail.info','guerrillamailblock.com',
            'tempmail.com','temp-mail.org','temp-mail.io','trashmail.com','trashmail.at',
            'trashmail.io','trashmail.me','trashmail.net','dispostable.com','maildrop.cc',
            'yopmail.com','yopmail.fr','yopmail.net','getairmail.com','filzmail.com',
            'spamgourmet.com','mailnull.com','spamcowboy.com','spamcowboy.net','spamcowboy.org',
            'tempemail.net','tempinbox.com','spambox.us','spam4.me','fakeinbox.com',
            'discard.email','mailnesia.com','mailismagic.com','spam.la','spam.su',
            'sharklasers.com','grr.la','objectmail.com','jourrapide.com','dayrep.com',
            'rhyta.com','armyspy.com','cuvox.de','fleckens.hu','gustr.com',
            'dropmail.me','owlpic.com','mailexpire.com','anonbox.net','10minutemail.com',
            'guerrillamail.de','spamfree24.org','spamfree24.de','boun.cr','mailsac.com',
        ];
        foreach ($fallback as $d) $list[strtolower($d)] = 1;
    }
    return isset($list[strtolower($domain)]);
}

// ─── Role-based account detection ─────────────────────────────────────────────────────────────
function is_role_based_account($local)
{
    static $roles = null;
    if ($roles === null) {
        $roles = array_flip([
            'abuse','admin','administrator','billing','contact','compliance',
            'dns','domainadmin','domainmaster','email','ftp','help','helpdesk',
            'hostmaster','info','information','is','it','legal','marketing',
            'mailer-daemon','mailadmin','mailmaster','manager','media',
            'news','newsletter','no-reply','nobody','noc','noreply','no_reply',
            'operator','orders','phish','phishing','postmaster','press',
            'privacy','register','registration','remove','reply','reports',
            'root','sales','security','service','services','spam',
            'spamlover','support','sysadmin','tech','techsupport','test',
            'unsubscribe','usenet','user','users','uucp','verify',
            'webmaster','webpos','website','www','www-data',
        ]);
    }
    return isset($roles[strtolower($local)]);
}

// ─── Free email provider detection ────────────────────────────────────────────────────────────
function is_free_email_domain($domain)
{
    static $free = null;
    if ($free === null) {
        $free = array_flip([
            'gmail.com','googlemail.com','yahoo.com','yahoo.co.in','yahoo.co.uk',
            'yahoo.com.au','yahoo.ca','yahoo.es','yahoo.fr','yahoo.de',
            'hotmail.com','hotmail.co.uk','hotmail.fr','hotmail.de','hotmail.es',
            'hotmail.it','hotmail.co.in','hotmail.in',
            'outlook.com','outlook.in','outlook.co.uk',
            'live.com','live.co.uk','live.in',
            'msn.com','icloud.com','me.com','mac.com',
            'aol.com','protonmail.com','protonmail.ch','proton.me',
            'zoho.com','yandex.com','yandex.ru','mail.ru','inbox.ru',
            'rediffmail.com','rediff.com','sify.com',
            'gmx.com','gmx.de','gmx.net','gmx.at','gmx.us',
            'web.de','t-online.de','freenet.de','arcor.de',
            'libero.it','virgilio.it','alice.it','fastmail.com',
            'fastmail.fm','fastmail.net','hushmail.com',
        ]);
    }
    return isset($free[strtolower($domain)]);
}

// ─── Known never-catch-all providers ──────────────────────────────────────────────────────────
// Deliberately a much smaller, more conservative list than is_free_email_domain() above — this
// gates SKIPPING a real verification step (the catch-all re-probe), so it only includes providers
// where "never runs catch-all on consumer mailboxes" is industry-standard, well-documented fact,
// not a probabilistic guess. Smaller/regional free providers in is_free_email_domain() (GMX,
// Yandex, Rediffmail, etc.) are deliberately excluded here — less certain, so still probed.
//
// Yahoo/AOL (yahoodns.net infra) removed from this list after direct reproduction: a
// deliberately-random, never-issued local part at yahoo.com (mta*.am0.yahoodns.net) came back
// RCPT_to=valid with the same confidence as a real mailbox — proof this MX tier does NOT reliably
// reject unknown recipients, so skipping the catch-all re-probe for it was producing false
// "valid" results. Now falls through to smtp_detect_catchall() like any untrusted domain.
function is_known_non_catchall_provider($domain)
{
    static $known = null;
    if ($known === null) {
        $known = array_flip([
            'gmail.com', 'googlemail.com',
            'hotmail.com', 'hotmail.co.uk', 'hotmail.fr', 'hotmail.de', 'hotmail.es', 'hotmail.it', 'hotmail.co.in', 'hotmail.in',
            'outlook.com', 'outlook.in', 'outlook.co.uk', 'live.com', 'live.co.uk', 'live.in', 'msn.com',
            'icloud.com', 'me.com', 'mac.com',
        ]);
    }
    return isset($known[strtolower($domain)]);
}

// ─── MX provider name detection ───────────────────────────────────────────────────────────────
function detect_smtp_provider($mxHost)
{
    $h = strtolower(trim($mxHost ?? ''));
    if (strpos($h, 'google.com') !== false || strpos($h, 'googlemail.com') !== false) return 'google';
    if (strpos($h, 'outlook.com') !== false || strpos($h, 'protection.outlook.com') !== false) return 'microsoft';
    // Real Yahoo/AOL mail infrastructure is mta*.am0.yahoodns.net — neither 'yahoo.com' nor
    // 'yahoo.net' ever appears in it, so those two checks alone never matched a real Yahoo MX
    // host; every Yahoo/AOL address was silently falling through to the generic label below
    // (e.g. 'yahoodns') and skipping all provider-specific handling.
    if (strpos($h, 'yahoo.com') !== false || strpos($h, 'yahoo.net') !== false || strpos($h, 'yahoodns.net') !== false) return 'yahoo';
    if (strpos($h, 'mimecast.com') !== false) return 'mimecast';
    if (strpos($h, 'proofpoint.com') !== false) return 'proofpoint';
    if (strpos($h, 'pphosted.com') !== false) return 'proofpoint';
    if (strpos($h, 'amazonses.com') !== false) return 'amazon_ses';
    if (strpos($h, 'messagelabs.com') !== false) return 'symantec';
    if (strpos($h, 'barracudanetworks.com') !== false) return 'barracuda';
    if (strpos($h, 'zoho.com') !== false) return 'zoho';
    if (strpos($h, 'namecheap.com') !== false) return 'namecheap';
    if ($h === '') return 'unknown';
    // Extract top-level company from hostname (e.g., mx1.relyonsoft.com → relyonsoft)
    $parts = explode('.', $h);
    $n = count($parts);
    if ($n >= 2) return $parts[$n - 2];
    return $h;
}

// ─── Compute ZeroBounce-style sub_status ──────────────────────────────────────────────────────
function compute_sub_status($local, $domain, $smtpVerdict, $smtpReason, $isCatchAll, $isDisposable, $isRole, $isFree, $hasMX)
{
    if (!$hasMX) return 'no_dns_entries';
    if ($isDisposable) return 'disposable';
    if ($smtpVerdict === 'greylisted') return 'greylisted'; // 4xx temp defer
    if ($smtpVerdict === 'catch_all' || $isCatchAll) return 'catch_all';
    if ($smtpVerdict === 'invalid') {
        $r = strtolower($smtpReason ?? '');
        if (strpos($r, 'mailbox') !== false || strpos($r, 'user unknown') !== false || strpos($r, '5.1.1') !== false) return 'mailbox_not_found';
        if (strpos($r, 'quota') !== false) return 'mailbox_quota_exceeded';
        if (strpos($r, 'syntax') !== false) return 'failed_syntax_check';
        return 'mailbox_not_found';
    }
    if ($isRole) return 'role_based';
    if ($smtpVerdict === 'risky') {
        $r = strtolower($smtpReason ?? '');
        if (strpos($r, 'spam') !== false || strpos($r, 'blocked') !== false || strpos($r, 'blacklist') !== false) return 'antispam_system';
        if (strpos($r, 'unreachable') !== false || strpos($r, 'port blocked') !== false) return 'mail_server_did_not_respond';
        if (strpos($r, 'temporary') !== false) return 'mail_server_temporary_error';
        return 'mail_server_did_not_respond';
    }
    if ($smtpVerdict === 'unknown') return 'mail_server_did_not_respond';
    return ''; // valid, no sub_status
}

// ─── Confidence score (0-100) ──────────────────────────────────────────────────────────────────
// A single verdict label (valid/invalid/risky/...) hides how sure we actually are. A live SMTP
// mailbox-not-found (550 5.1.1) and an unreachable-server heuristic both currently render as
// distinct labels already, but 'risky'/'catch_all'/'unknown' collapse several very different
// confidence levels into one word. This gives callers a number to threshold on instead of having
// to special-case every sub_status string themselves.
//
// $smtpProvider matters specifically for the 'valid' case: confirmed live (texspin.com, a
// Microsoft 365 tenant) that Exchange Online Protection can return a clean 250 for a
// syntactically-plausible address regardless of whether the mailbox exists — a well-documented,
// tenant-configuration-dependent unreliability that Gmail/Yahoo don't share. A Microsoft 'valid'
// isn't given the same 95 as everyone else's; multi-probe catch-all detection (see
// smtp_detect_catchall()) catches some of these, but not all, so the confidence itself reflects
// the residual uncertainty rather than asserting false certainty.
function compute_confidence_score($smtpVerdict, $hasMX, $isCatchAll, $isDisposable, $excluded = false, $smtpProvider = null)
{
    if ($excluded) return 100; // explicit allow/deny-list entry — not a guess
    if (!$hasMX) return 5;     // no mail server at all — confidently undeliverable
    if ($isDisposable) return 90; // confident about the disposable classification itself
    if ($isCatchAll) return 50;   // domain accepts everything — mailbox existence unconfirmable

    switch ($smtpVerdict) {
        case 'valid':
            return ($smtpProvider === 'microsoft') ? 60 : 95; // see function doc above
        case 'invalid':     return 92; // definitive 550 reject
        case 'do_not_mail': return 90; // spamtrap/disposable short-circuit
        case 'risky':       return 35; // some signal, but inconclusive by definition
        case 'greylisted':  return 25; // transient 4xx defer, no real answer yet
        case 'unknown':     return 15; // no usable SMTP signal at all
        default:            return 20;
    }
}
