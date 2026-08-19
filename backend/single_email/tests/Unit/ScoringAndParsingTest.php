<?php

use PHPUnit\Framework\TestCase;

final class ScoringAndParsingTest extends TestCase
{
    public function testConfidenceScorePriorityOrder(): void
    {
        // excluded beats everything
        $this->assertSame(100, compute_confidence_score('valid', true, false, false, true));
        // no MX beats everything except excluded
        $this->assertSame(5, compute_confidence_score('valid', false, false, false, false));
        // disposable beats catch-all/verdict
        $this->assertSame(90, compute_confidence_score('valid', true, true, true, false));
        // catch-all beats raw verdict
        $this->assertSame(50, compute_confidence_score('valid', true, true, false, false));
    }

    // Regression test: confirmed live on a real Microsoft 365 tenant (texspin.com) that a
    // fabricated, never-could-be-real address (e.g. "32342js.makwana123@...") got a clean SMTP
    // 'valid' at the same 95 confidence as a genuinely-verified Gmail address. Exchange Online
    // Protection is well documented to sometimes accept any syntactically-plausible RCPT TO
    // regardless of real mailbox existence — a Microsoft 'valid' must not claim Gmail-level
    // certainty. Only 'valid' is affected; invalid/risky/etc are equally uncertain regardless
    // of provider, so they're intentionally left alone here.
    public function testMicrosoftValidGetsLowerConfidenceThanOtherProviders(): void
    {
        $microsoftConfidence = compute_confidence_score('valid', true, false, false, false, 'microsoft');
        $googleConfidence = compute_confidence_score('valid', true, false, false, false, 'google');
        $this->assertLessThan($googleConfidence, $microsoftConfidence);
        $this->assertSame(95, $googleConfidence);
        $this->assertSame(60, $microsoftConfidence);
    }

    public function testConfidenceScorePerVerdict(): void
    {
        $this->assertSame(95, compute_confidence_score('valid', true, false, false, false));
        $this->assertSame(92, compute_confidence_score('invalid', true, false, false, false));
        $this->assertSame(35, compute_confidence_score('risky', true, false, false, false));
        $this->assertSame(25, compute_confidence_score('greylisted', true, false, false, false));
        $this->assertSame(15, compute_confidence_score('unknown', true, false, false, false));
    }

    public function testSubStatusNoMxTakesPriority(): void
    {
        $this->assertSame('no_dns_entries', compute_sub_status('a', 'x.com', 'valid', '', false, false, false, false, false));
    }

    public function testSubStatusDisposable(): void
    {
        $this->assertSame('disposable', compute_sub_status('a', 'mailinator.com', 'invalid', '', false, true, false, false, true));
    }

    public function testSubStatusMailboxNotFound(): void
    {
        $reason = '550-5.1.1 The email account that you tried to reach does not exist';
        $this->assertSame('mailbox_not_found', compute_sub_status('a', 'gmail.com', 'invalid', $reason, false, false, false, true, true));
    }

    public function testSubStatusRoleBased(): void
    {
        $this->assertSame('role_based', compute_sub_status('admin', 'example.com', 'valid', '', false, false, true, false, true));
    }

    public function testRcptVerdict250IsValid(): void
    {
        $result = smtp_parse_rcpt_verdict('250', '250 2.1.5 OK');
        $this->assertSame('valid', $result['verdict']);
    }

    public function testRcptVerdict550WithMailboxTextIsInvalid(): void
    {
        $result = smtp_parse_rcpt_verdict('550', '550-5.1.1 The email account that you tried to reach does not exist');
        $this->assertSame('invalid', $result['verdict']);
    }

    public function testRcptVerdict550WithBlacklistTextIsSpamBlock(): void
    {
        $result = smtp_parse_rcpt_verdict('550', '550 5.7.1 Blocked - see https://example.com/blacklist');
        $this->assertSame('spam_block', $result['verdict']);
    }

    public function testRcptVerdict4xxIsGreylisted(): void
    {
        $result = smtp_parse_rcpt_verdict('450', '450 4.7.1 Temporary failure, try again later');
        $this->assertSame('greylisted', $result['verdict']);
    }

    public function testRcptVerdictEmptyIsUnknown(): void
    {
        $result = smtp_parse_rcpt_verdict('', '');
        $this->assertSame('unknown', $result['verdict']);
    }
}
