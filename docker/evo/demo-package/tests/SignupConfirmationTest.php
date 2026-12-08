<?php

namespace EvoSaasDemo\Tests;

use EvoSaasDemo\SignupConfirmation;
use PHPUnit\Framework\TestCase;

final class SignupConfirmationTest extends TestCase
{
    public function testOnlyNewAccountsOfTheSignUpForm(): void
    {
        self::assertTrue(SignupConfirmation::applies('new', 'asocialauth/credentials/register'));
        self::assertTrue(SignupConfirmation::applies('new', '/asocialauth/credentials/register/'));
        self::assertFalse(SignupConfirmation::applies('upd', 'asocialauth/credentials/register'));
        self::assertFalse(SignupConfirmation::applies('new', 'manager'));
        self::assertFalse(SignupConfirmation::applies('new', ''));
    }

    public function testLinkCarriesUserAndKeyEncoded(): void
    {
        self::assertSame('http://localhost:8631/saas/confirm?user=lena+new&key=abc%26d',
            SignupConfirmation::link('http://localhost:8631/', 'lena new', 'abc&d'));
    }

    public function testMailEscapesTheLink(): void
    {
        $mail = SignupConfirmation::mail('Frame & Light', 'http://localhost/saas/confirm?user=a&key=b');
        self::assertSame('Confirm your Frame & Light account', $mail['subject']);
        self::assertStringContainsString('href="http://localhost/saas/confirm?user=a&amp;key=b"', $mail['body']);
        self::assertStringContainsString('Frame &amp; Light', $mail['body']);
    }
}
