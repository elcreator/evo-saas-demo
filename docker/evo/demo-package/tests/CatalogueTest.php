<?php

namespace EvoSaasDemo\Tests;

use EvoSaasDemo\Catalogue;
use EvoSaasDemo\Tiers;
use PHPUnit\Framework\TestCase;

/** The one-off goods the seed sells in sCommerce (PLAN: preset packs, a RAW set, a course, a gift card). */
final class CatalogueTest extends TestCase
{
    public function testSkusAndPricesOfTheStore(): void
    {
        $prices = array_map(static fn (array $p) => $p['price'], Catalogue::PRODUCTS);

        self::assertSame(['PACK-GOLDEN-HOUR' => '9.00', 'PACK-FILM-MONO' => '9.00', 'RAW-STREET-01' => '5.00',
            'COURSE-NIGHT' => '29.00', 'GIFT-25' => '25.00'], $prices);
    }

    public function testEveryProductHasAKnownKind(): void
    {
        foreach (Catalogue::PRODUCTS as $sku => $product) {
            self::assertArrayHasKey($product['kind'], Catalogue::KINDS, $sku);
            self::assertNotSame('', $product['title']);
        }
        self::assertSame('Gift card', Catalogue::kindLabel('GIFT-25'));
        self::assertSame('Preset pack', Catalogue::kindLabel(' pack-golden-hour '));
        self::assertSame('Download', Catalogue::kindLabel('UNKNOWN'));
        self::assertNull(Catalogue::product('UNKNOWN'));
    }

    /** Tiers are subscriptions: never a cart line, so the gift card (a checkout payment method) cannot pay one. */
    public function testNoTierIsAStoreProduct(): void
    {
        foreach (Catalogue::skus() as $sku) {
            self::assertStringStartsNotWith('SUB-', $sku);
        }
        foreach (array_keys(Tiers::PLANS) as $level) {
            foreach (Catalogue::skus() as $sku) {
                self::assertStringStartsNotWith(strtoupper($level) . '-', $sku);
            }
        }
        self::assertArrayNotHasKey('subscription', Catalogue::KINDS);
    }

    public function testOnlyNightPhotographyIsSoldOnItsOwn(): void
    {
        self::assertSame('COURSE-NIGHT', Catalogue::courseProduct('night-photography'));
        self::assertNull(Catalogue::courseProduct('portraits'));
        self::assertSame('course', Catalogue::product('COURSE-NIGHT')['kind']);
    }
}
