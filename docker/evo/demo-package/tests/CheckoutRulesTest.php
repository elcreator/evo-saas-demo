<?php

namespace EvoSaasDemo\Tests;

use EvoSaasDemo\CheckoutRules;
use PHPUnit\Framework\TestCase;

final class CheckoutRulesTest extends TestCase
{
    public function testAnOptionalWaiverMayBeAbsent(): void
    {
        self::assertSame(['email' => ['required'], 'waiver' => ['sometimes', 'accepted']],
            CheckoutRules::optionalWaiver(['email' => ['required'], 'waiver' => ['nullable', 'accepted']], 'waiver'));
    }

    public function testARequiredWaiverStaysRequired(): void
    {
        self::assertSame(['waiver' => ['required', 'accepted']], CheckoutRules::optionalWaiver(['waiver' => ['required', 'accepted']], 'waiver'));
        self::assertSame(['email' => ['required']], CheckoutRules::optionalWaiver(['email' => ['required']], 'waiver'));
    }
}
