<?php

namespace EvoSaasDemo\Tests;

use EvoSaasDemo\Tiers;
use PHPUnit\Framework\TestCase;

/** The tier Membership derives from a reader's EVO groups (Tiers::levelOf, without the database). */
final class MembershipTest extends TestCase
{
    public function testVisitorIsGuestWhateverTheGroups(): void
    {
        self::assertSame('guest', Tiers::levelOf(false, []));
        self::assertSame('guest', Tiers::levelOf(false, ['Gold members']));
    }

    public function testSignedInWithoutTierGroupIsFree(): void
    {
        self::assertSame('free', Tiers::levelOf(true, []));
    }

    public function testTierGroupsGiveTheirTier(): void
    {
        self::assertSame('silver', Tiers::levelOf(true, ['Silver members']));
        self::assertSame('gold', Tiers::levelOf(true, ['Gold members']));
    }

    public function testHighestTierWins(): void
    {
        self::assertSame('gold', Tiers::levelOf(true, ['Silver members', 'Gold members']));
        self::assertSame('gold', Tiers::levelOf(true, ['Gold members', 'Silver members']));
    }

    public function testUnknownGroupsAreIgnored(): void
    {
        self::assertSame('free', Tiers::levelOf(true, ['Press', 'gold members', 'Gold']));
        self::assertSame('silver', Tiers::levelOf(true, ['Press', 'Silver members']));
    }

    public function testOrderOfLevels(): void
    {
        self::assertGreaterThan(Tiers::rank('silver'), Tiers::rank('gold'));
        self::assertGreaterThan(Tiers::rank('free'), Tiers::rank('silver'));
        self::assertGreaterThan(Tiers::rank('guest'), Tiers::rank('free'));
        self::assertSame(0, Tiers::rank('nonsense'));
    }
}
