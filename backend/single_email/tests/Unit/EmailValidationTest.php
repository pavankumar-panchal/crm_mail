<?php

use PHPUnit\Framework\TestCase;

final class EmailValidationTest extends TestCase
{
    public function testValidEmailsPass(): void
    {
        $this->assertTrue(is_valid_email('user@example.com'));
        $this->assertTrue(is_valid_email('first.last@example.com'));
        $this->assertTrue(is_valid_email('user+tag@example.com'));
        $this->assertTrue(is_valid_email('a@example.com'));
    }

    public function testInvalidEmailsFail(): void
    {
        $this->assertFalse(is_valid_email(''));
        $this->assertFalse(is_valid_email('not-an-email'));
        $this->assertFalse(is_valid_email('@example.com'));
        $this->assertFalse(is_valid_email('user@'));
        $this->assertFalse(is_valid_email('user@@example.com'));
    }

    public function testAccountNameRules(): void
    {
        $this->assertTrue(is_valid_account_name('john.doe'));
        $this->assertTrue(is_valid_account_name('john_doe-99'));
        $this->assertFalse(is_valid_account_name('12345')); // all-digit rejected
        $this->assertFalse(is_valid_account_name('a..b'));  // consecutive specials rejected
        $this->assertFalse(is_valid_account_name(''));
    }

    public function testGmailNormalizationStripsDotsAndPlusTags(): void
    {
        $this->assertSame('johndoe@gmail.com', normalize_gmail_for_processor('john.doe@gmail.com'));
        $this->assertSame('johndoe@gmail.com', normalize_gmail_for_processor('johndoe+work@gmail.com'));
        $this->assertSame('johndoe@gmail.com', normalize_gmail_for_processor('John.Doe@gmail.com'));
    }

    public function testGmailNormalizationLeavesOtherDomainsAlone(): void
    {
        $this->assertSame('john.doe@example.com', normalize_gmail_for_processor('john.doe@example.com'));
    }
}
