<?php

namespace EvoSaasDemo\Tests;

use EvoSaasDemo\Tiers;
use PHPUnit\Framework\TestCase;

/** Plans, badges and document access per level, and the group list `bin/demo.sh tier` saves. */
final class TiersTest extends TestCase
{
    private const SILVER = 2;
    private const GOLD = 3;
    private const PRESS = 7;

    private const LEVELS = [
        ['code' => 'free', 'label' => 'Free', 'groups' => []],
        ['code' => 'silver', 'label' => 'Silver', 'groups' => ['Silver members']],
        ['code' => 'gold', 'label' => 'Gold', 'groups' => ['Gold members']],
    ];

    public function testOtherGroupsAreKept(): void
    {
        self::assertSame([self::PRESS, self::GOLD], Tiers::mergeGroups([self::PRESS], [self::GOLD, self::SILVER], self::GOLD));
    }

    public function testTheOldLevelGroupIsReplaced(): void
    {
        self::assertSame([self::PRESS, self::SILVER], Tiers::mergeGroups([self::GOLD, self::PRESS], [self::GOLD, self::SILVER], self::SILVER));
        self::assertSame([self::GOLD], Tiers::mergeGroups([self::SILVER, self::GOLD], [self::GOLD, self::SILVER], self::GOLD));
    }

    public function testTheLowestLevelDropsEveryLevelGroup(): void
    {
        self::assertSame([self::PRESS], Tiers::mergeGroups([self::SILVER, self::PRESS, self::GOLD], [self::GOLD, self::SILVER], null));
        self::assertSame([], Tiers::mergeGroups([], [self::GOLD, self::SILVER], null));
    }

    public function testIdsAsStringsFromTheDatabase(): void
    {
        self::assertSame([self::PRESS, self::GOLD], Tiers::mergeGroups(['7', '2'], ['3', '2'], self::GOLD));
    }

    public function testPlansFollowTheConfiguredLevels(): void
    {
        $plans = Tiers::plans(self::LEVELS);
        self::assertSame(['free', 'silver', 'gold'], array_column($plans, 'key'));
        self::assertSame(['Free', 'Silver', 'Gold'], array_column($plans, 'name'));
        self::assertSame([true, false, false], array_column($plans, 'lowest'));
        self::assertSame(['0', '6.90', '14.90'], array_column($plans, 'monthly'));
        self::assertSame(['0', '69.00', '149.00'], array_column($plans, 'yearly'));
        self::assertSame(23, Tiers::VAT_RATE);
    }

    public function testLabelsComeFromTheLevelsAndUnpricedLevelsAreNotOffered(): void
    {
        $plans = Tiers::plans([
            ['code' => 'free', 'label' => 'Reader'],
            ['code' => 'bronze', 'label' => 'Bronze'],
            ['code' => 'gold', 'label' => 'Patron'],
        ]);
        self::assertSame(['Reader', 'Patron'], array_column($plans, 'name'));
    }

    public function testAccessLabels(): void
    {
        self::assertSame('Free', Tiers::accessLabel(self::LEVELS, 'free'));
        self::assertSame('Silver and Gold', Tiers::accessLabel(self::LEVELS, 'silver'));
        self::assertSame('Gold', Tiers::accessLabel(self::LEVELS, 'gold'));
        self::assertSame('Gold', Tiers::accessLabel(self::LEVELS, 'platinum'), 'an unknown code names the highest level');
        self::assertSame('B, C and D', Tiers::accessLabel([
            ['code' => 'a', 'label' => 'A'], ['code' => 'b', 'label' => 'B'], ['code' => 'c', 'label' => 'C'], ['code' => 'd', 'label' => 'D'],
        ], 'b'));
        self::assertSame('', Tiers::accessLabel([], 'free'));
    }

    public function testOnlyGoldReadsPrivateDocumentGroups(): void
    {
        self::assertSame(['Gold members' => ['Course: Night photography', 'Course: Portraits']], Tiers::accessByGroup(self::LEVELS));
        self::assertSame(['Pro' => ['X'], 'Pro trial' => ['X']],
            Tiers::accessByGroup([['code' => 'pro', 'groups' => ['Pro', 'Pro trial']]], ['pro' => ['X']]));
    }

    public function testPriceFormat(): void
    {
        self::assertSame('0', Tiers::price('0.00'));
        self::assertSame('6.90', Tiers::price('6.90'));
        self::assertSame('149.00', Tiers::price('149.00'));
    }
}
