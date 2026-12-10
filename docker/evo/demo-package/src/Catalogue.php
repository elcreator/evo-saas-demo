<?php

namespace EvoSaasDemo;

/**
 * The one-off virtual goods of Frame & Light, sold as sCommerce Virtual products (no delivery, no
 * stock). The seed creates them from this list and the store templates label them by kind.
 *
 * Tiers are not here on purpose: Silver and Gold are subscriptions, never sCommerce products or
 * cart lines, so the gift card (a payment method of the sCommerce checkout) cannot pay them.
 */
final class Catalogue
{
    /** Prices in EUR, VAT included (Tiers::VAT_RATE). */
    public const PRODUCTS = [
        'PACK-GOLDEN-HOUR' => ['kind' => 'pack', 'title' => 'Golden hour presets', 'price' => '9.00',
            'intro' => '12 Lightroom presets for the warm, low light of the first and last hour of the day.'],
        'PACK-FILM-MONO' => ['kind' => 'pack', 'title' => 'Film mono presets', 'price' => '9.00',
            'intro' => '10 black and white presets with the grain and contrast of classic film stocks.'],
        'RAW-STREET-01' => ['kind' => 'raw', 'title' => 'Street, set 1 (RAW practice files)', 'price' => '5.00',
            'intro' => '20 RAW files from a city at dusk, to practise exposure, white balance and cropping.'],
        'COURSE-NIGHT' => ['kind' => 'course', 'title' => 'Night photography (course for life)', 'price' => '29.00',
            'intro' => 'The three lessons of the Night photography course, yours for good, without a Gold tier.'],
        'GIFT-25' => ['kind' => 'gift', 'title' => 'Gift card 25 EUR', 'price' => '25.00',
            'intro' => 'A code by email right after payment. Pays for presets, RAW sets and courses in the store.'],
    ];

    public const KINDS = [
        'pack' => 'Preset pack',
        'raw' => 'RAW practice set',
        'course' => 'Video course',
        'gift' => 'Gift card',
    ];

    /** The product a course page sells on its own, by the course page's alias. */
    public const COURSE_PRODUCTS = ['night-photography' => 'COURSE-NIGHT'];

    /** @return array{kind: string, title: string, price: string, intro: string}|null */
    public static function product(string $sku): ?array
    {
        return self::PRODUCTS[strtoupper(trim($sku))] ?? null;
    }

    public static function kindLabel(string $sku): string
    {
        return self::KINDS[self::product($sku)['kind'] ?? ''] ?? 'Download';
    }

    /** @return list<string> */
    public static function skus(): array
    {
        return array_keys(self::PRODUCTS);
    }

    /** The SKU a course page offers on its own, or null when the course is sold only with Gold. */
    public static function courseProduct(string $courseAlias): ?string
    {
        return self::COURSE_PRODUCTS[$courseAlias] ?? null;
    }
}
