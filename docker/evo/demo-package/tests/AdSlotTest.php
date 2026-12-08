<?php

namespace EvoSaasDemo\Tests;

use EvoSaasDemo\AdSlot;
use EvoSaasDemo\Tiers;
use PHPUnit\Framework\TestCase;

final class AdSlotTest extends TestCase
{
    public function testVisitorsAndFreeReadersGetEverySlot(): void
    {
        foreach (['guest', 'free'] as $level) {
            foreach (array_keys(AdSlot::SLOTS) as $slot) {
                $html = AdSlot::render($level, $slot);
                self::assertStringContainsString('data-ad-slot="' . $slot . '"', $html, "$level/$slot");
                self::assertStringContainsString('src="/assets/site/ads/' . $slot . '.svg"', $html);
            }
        }
    }

    public function testPaidTiersGetNoMarkupAtAll(): void
    {
        foreach (['silver', 'gold'] as $level) {
            foreach (array_keys(AdSlot::SLOTS) as $slot) {
                self::assertSame('', AdSlot::render($level, $slot), "$level/$slot");
            }
        }
    }

    public function testUnknownSlotIsEmpty(): void
    {
        self::assertSame('', AdSlot::render('guest', 'footer'));
        self::assertSame('', AdSlot::render('free', ''));
    }

    public function testAdsLinkOnlyToTheSiteItself(): void
    {
        foreach (AdSlot::SLOTS as $slot => $ad) {
            self::assertMatchesRegularExpression('~^/(?!/)~', $ad['href'], $slot);
            self::assertMatchesRegularExpression('~^/(?!/)~', $ad['image'], $slot);
            self::assertDoesNotMatchRegularExpression('~(src|href)="(https?:)?//~', AdSlot::render('guest', $slot));
        }
    }

    public function testAnyPaidTierRemovesTheAds(): void
    {
        self::assertSame('silver', Tiers::ADS_HIDDEN_FROM);
        self::assertTrue(Tiers::seesAds('guest'));
        self::assertTrue(Tiers::seesAds('free'));
        self::assertFalse(Tiers::seesAds('silver'));
        self::assertFalse(Tiers::seesAds('gold'));
    }
}
