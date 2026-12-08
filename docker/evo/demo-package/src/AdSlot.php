<?php

namespace EvoSaasDemo;

/**
 * House ads: local pictures that link to the site's own pricing page and courses. No ad network,
 * script, tracking or request to another host. Readers whose tier hides ads get an empty string,
 * so the HTML carries no ad markup at all (nothing is hidden with CSS).
 *
 * Stand workaround until the aPaywall package, which brings ad slots of its own. Templates call it only
 * through the uncached snippet `saasAdSlot` ({evoUncachedSnippet('saasAdSlot', ['slot' => 'top'])}),
 * so a cached page never carries one reader's variant to another.
 */
final class AdSlot
{
    public const SLOTS = [
        'top' => ['href' => '/pricing/', 'image' => '/assets/site/ads/top.svg', 'width' => 970, 'height' => 120,
            'alt' => 'Read without ads on any paid tier'],
        'inline' => ['href' => '/courses/night-photography/', 'image' => '/assets/site/ads/inline.svg', 'width' => 720, 'height' => 180,
            'alt' => 'Night photography, a video course included in Gold'],
        'sidebar' => ['href' => '/courses/', 'image' => '/assets/site/ads/sidebar.svg', 'width' => 300, 'height' => 300,
            'alt' => 'Video courses: night photography and portraits'],
    ];

    public static function render(string $level, string $slot): string
    {
        $ad = self::SLOTS[$slot] ?? null;
        if ($ad === null || !Tiers::seesAds($level)) {
            return '';
        }
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return '<aside class="ad ad--' . $e($slot) . '" data-ad-slot="' . $e($slot) . '">'
            . '<a href="' . $e($ad['href']) . '"><img src="' . $e($ad['image']) . '" alt="' . $e($ad['alt']) . '"'
            . ' width="' . $ad['width'] . '" height="' . $ad['height'] . '" loading="lazy"></a>'
            . '<small class="ad__label">House ad · <a href="/pricing/">no ads on any paid tier</a></small></aside>';
    }
}
