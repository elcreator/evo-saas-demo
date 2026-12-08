<?php

namespace EvoSaasDemo\Tests;

use EvoSaasDemo\Tiers;
use PHPUnit\Framework\TestCase;

/** The group list `bin/demo.sh tier` saves: \UserManager::setGroups replaces every group of the user. */
final class TiersTest extends TestCase
{
    private const SILVER = 2;
    private const GOLD = 3;
    private const PRESS = 7;

    public function testOtherGroupsAreKept(): void
    {
        self::assertSame([self::PRESS, self::GOLD], Tiers::mergeGroups([self::PRESS], [self::GOLD, self::SILVER], self::GOLD));
    }

    public function testTheOldTierGroupIsReplaced(): void
    {
        self::assertSame([self::PRESS, self::SILVER], Tiers::mergeGroups([self::GOLD, self::PRESS], [self::GOLD, self::SILVER], self::SILVER));
        self::assertSame([self::GOLD], Tiers::mergeGroups([self::SILVER, self::GOLD], [self::GOLD, self::SILVER], self::GOLD));
    }

    public function testFreeDropsEveryTierGroup(): void
    {
        self::assertSame([self::PRESS], Tiers::mergeGroups([self::SILVER, self::PRESS, self::GOLD], [self::GOLD, self::SILVER], null));
        self::assertSame([], Tiers::mergeGroups([], [self::GOLD, self::SILVER], null));
    }

    public function testIdsAsStringsFromTheDatabase(): void
    {
        self::assertSame([self::PRESS, self::GOLD], Tiers::mergeGroups(['7', '2'], ['3', '2'], self::GOLD));
    }

    public function testPlansAndGroups(): void
    {
        self::assertSame(['Gold members', 'Silver members'], Tiers::groups());
        self::assertNull(Tiers::groupOf('free'));
        self::assertSame('Gold members', Tiers::groupOf('gold'));
        self::assertSame(['6.90', '69.00'], [Tiers::PLANS['silver']['monthly'], Tiers::PLANS['silver']['yearly']]);
        self::assertSame(['14.90', '149.00'], [Tiers::PLANS['gold']['monthly'], Tiers::PLANS['gold']['yearly']]);
        self::assertSame(20, Tiers::VAT_RATE);
        foreach (Tiers::ACCESS as $group => $documentGroups) {
            self::assertContains($group, Tiers::groups());
            self::assertContains('Member articles', $documentGroups);
        }
    }

    public function testPriceFormat(): void
    {
        self::assertSame('0', Tiers::price('0.00'));
        self::assertSame('6.90', Tiers::price('6.90'));
        self::assertSame('149.00', Tiers::price('149.00'));
    }
}
