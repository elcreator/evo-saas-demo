<?php

namespace EvoSaasDemo\Tests;

use EvoSaasDemo\TestUsers;
use PHPUnit\Framework\TestCase;

/** Which readers' store orders are test orders (demoStand.test_users). */
final class TestUsersTest extends TestCase
{
    private const LIST = ['jana.test@example.test', ' Silvia.Test@example.test '];

    public function testAListedReaderIsTrusted(): void
    {
        self::assertSame('jana.test@example.test', TestUsers::trusted('jana.test@example.test', self::LIST));
    }

    public function testTheListIsCaseAndSpaceInsensitive(): void
    {
        self::assertSame('SILVIA.test@example.test', TestUsers::trusted('SILVIA.test@example.test', self::LIST));
    }

    public function testAnE2eBuyerIsTrustedOnlyByTheGroup(): void
    {
        self::assertSame('e2e-silver-m4x9.test@example.test', TestUsers::trusted('e2e-silver-m4x9.test@example.test', [], true));
        // A self-registered account with the same look is not trusted.
        self::assertNull(TestUsers::trusted('e2e-silver-m4x9.test@example.test', self::LIST));
        self::assertNull(TestUsers::trusted('', self::LIST, true));
    }

    public function testAnyoneElseIsLive(): void
    {
        self::assertNull(TestUsers::trusted('new.reader@example.test', self::LIST));
        self::assertNull(TestUsers::trusted('', self::LIST));
        self::assertNull(TestUsers::trusted(null, self::LIST));
        self::assertNull(TestUsers::trusted('jana.test@example.test', []));
    }
}
