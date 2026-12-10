<?php

namespace EvoSaasDemo\Tests;

use EvoSaasDemo\Catalogue;
use EvoSaasDemo\Tiers;
use PHPUnit\Framework\TestCase;

/** docker/evo/aPaywall.php: the stand's levels, upsell pages and house ads, consistent with the stand. */
final class PaywallSettingsTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../..';

    /** @return array<string, mixed> */
    private static function settings(): array
    {
        return require self::ROOT . '/docker/evo/aPaywall.php';
    }

    public function testLevelsFreeSilverGoldOnTheTierGroups(): void
    {
        $levels = self::settings()['levels'];
        self::assertSame(['free', 'silver', 'gold'], array_column($levels, 'code'));
        $ranks = array_column($levels, 'rank');
        self::assertSame($ranks, array_values(array_unique($ranks)));
        $sorted = $ranks;
        sort($sorted);
        self::assertSame($sorted, $ranks, 'lowest first');
        self::assertArrayNotHasKey('group', $levels[0], 'the lowest level is everyone\'s');
        self::assertSame(['Silver members', 'Gold members'], [$levels[1]['group'], $levels[2]['group']]);
        foreach ($levels as $level) {
            self::assertArrayHasKey($level['code'], Tiers::PLANS, 'every level has a price');
        }
        foreach (array_keys(Tiers::ACCESS) as $code) {
            self::assertContains($code, array_column($levels, 'code'));
        }
    }

    public function testAnyPaidLevelHidesTheAds(): void
    {
        self::assertSame(self::settings()['levels'][1]['code'], self::settings()['ads']['hide_from']);
    }

    public function testThreeLocalHouseAds(): void
    {
        $slots = self::settings()['ads']['slots'];
        self::assertSame(['top', 'inline', 'sidebar'], array_keys($slots));
        foreach ($slots as $slot => $ad) {
            self::assertMatchesRegularExpression('~^/(?!/)~', $ad['href'], "$slot links to the site");
            self::assertStringStartsWith('/assets/site/ads/', $ad['image']);
            self::assertFileExists(self::ROOT . '/docker/site/assets/ads/' . basename($ad['image']));
            self::assertNotSame('', $ad['alt']);
        }
    }

    public function testTestOrdersGrantRights(): void
    {
        // The stand's readers pay on the Stripe mock as test orders (TestUsers).
        self::assertSame(['live', 'test'], self::settings()['orders']['environments']);
    }

    public function testEveryDownloadAndCourseProductHasARight(): void
    {
        $products = self::settings()['products'];
        $sellable = array_keys(array_filter(Catalogue::PRODUCTS, static fn ($p) => $p['kind'] !== 'gift'));
        self::assertEqualsCanonicalizing($sellable, array_keys($products), 'a gift card grants no download');
        foreach ($products as $sku => $product) {
            self::assertTrue(isset($product['files']) xor isset($product['group']), "$sku: files or a group");
            foreach ($product['files'] ?? [] as $path) {
                self::assertMatchesRegularExpression('~^[a-z0-9-]+/[a-z0-9-]+\.zip$~', $path);
            }
        }
        $paths = array_merge(...array_values(array_map(static fn ($p) => array_values($p['files'] ?? []), $products)));
        self::assertSame($paths, array_values(array_unique($paths)));
    }

    public function testCourseProductGrantsTheGroupOfItsLessonsNotALevel(): void
    {
        $settings = self::settings();
        $levelGroups = array_filter(array_column($settings['levels'], 'group'));
        $sku = Catalogue::courseProduct('night-photography');
        self::assertSame('Course: Night photography', $settings['products'][$sku]['group']);
        self::assertNotContains($settings['products'][$sku]['group'], $levelGroups);
        self::assertNull(Catalogue::courseProduct('portraits'), 'the other course stays closed');
    }

    public function testTeaserIsShorterThanAnArticle(): void
    {
        $teaser = self::settings()['teaser'];
        self::assertSame('paragraphs', $teaser['mode']);
        self::assertSame(1, $teaser['paragraphs'], 'the articles have three paragraphs');
    }

    public function testUpsellLinksMatchTheStandPages(): void
    {
        self::assertSame(['pricing' => '/pricing/', 'login' => '/login/', 'return_param' => 'return'], self::settings()['pages']);
    }
}
