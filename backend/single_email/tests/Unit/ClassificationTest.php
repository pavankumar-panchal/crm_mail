<?php

use PHPUnit\Framework\TestCase;

final class ClassificationTest extends TestCase
{
    public function testDisposableDomainDetection(): void
    {
        $this->assertTrue(is_disposable_domain('mailinator.com'));
        $this->assertTrue(is_disposable_domain('MAILINATOR.COM')); // case-insensitive
        $this->assertFalse(is_disposable_domain('gmail.com'));
        $this->assertFalse(is_disposable_domain('relyonsoft.com'));
    }

    // Regression test: is_disposable_domain() loads config/disposable_domains.txt via a path
    // built from APP_ROOT_DIR. When this function was moved from includes/single_email_processor
    // .php into includes/modules/classification.php, a leftover __DIR__-relative path silently
    // resolved one directory too deep and the file was never found — is_readable() just returned
    // false and the function quietly fell back to its ~60-domain hardcoded list, no error at all.
    // This domain exists ONLY in the full 8,574-domain file, not the hardcoded fallback, so this
    // test fails loudly if that path ever breaks again instead of degrading silently in production.
    public function testDisposableListFileIsActuallyLoaded(): void
    {
        $this->assertTrue(
            is_disposable_domain('0-mailer.dynv6.net'),
            'This domain is only in config/disposable_domains.txt, not the hardcoded fallback list — '
            . 'if this fails, the file path used to load it is broken (check APP_ROOT_DIR usage).'
        );
    }

    public function testFreeEmailDomainDetection(): void
    {
        $this->assertTrue(is_free_email_domain('gmail.com'));
        $this->assertTrue(is_free_email_domain('yahoo.com'));
        $this->assertFalse(is_free_email_domain('relyonsoft.com'));
    }

    public function testRoleBasedAccountDetection(): void
    {
        $this->assertTrue(is_role_based_account('admin'));
        $this->assertTrue(is_role_based_account('support'));
        $this->assertFalse(is_role_based_account('john.doe'));
    }

    public function testKnownNonCatchallProviderIsConservative(): void
    {
        // Only the well-documented majors should skip the catch-all probe.
        $this->assertTrue(is_known_non_catchall_provider('gmail.com'));
        $this->assertTrue(is_known_non_catchall_provider('outlook.com'));
        $this->assertTrue(is_known_non_catchall_provider('icloud.com'));
        // Smaller/regional free providers are NOT in this list even though they ARE in
        // is_free_email_domain() — deliberately more conservative, see the function's own comment.
        $this->assertFalse(is_known_non_catchall_provider('gmx.com'));
        $this->assertFalse(is_known_non_catchall_provider('yandex.com'));
        $this->assertFalse(is_known_non_catchall_provider('some-corporate-domain.com'));
        // Removed after direct reproduction against production: a random, never-issued local part
        // at yahoo.com came back RCPT_to=valid from mta*.am0.yahoodns.net — this MX tier does not
        // reliably reject unknown recipients, so it must go through the real catch-all probe.
        $this->assertFalse(is_known_non_catchall_provider('yahoo.com'));
    }

    public function testDetectSmtpProvider(): void
    {
        $this->assertSame('google', detect_smtp_provider('gmail-smtp-in.l.google.com'));
        $this->assertSame('microsoft', detect_smtp_provider('outlook-com.olc.protection.outlook.com'));
        // Yahoo/AOL's real MX hostname (mta*.am0.yahoodns.net) doesn't contain the literal
        // "yahoo.com"/"yahoo.net" substrings the original check looked for, so every real Yahoo
        // address was silently falling through to generic hostname extraction ('yahoodns') and
        // never getting provider-specific handling. Fixed to also match 'yahoodns.net'.
        $this->assertSame('yahoo', detect_smtp_provider('mta5.am0.yahoodns.net'));
        $this->assertSame('unknown', detect_smtp_provider(''));
    }
}
