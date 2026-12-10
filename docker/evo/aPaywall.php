<?php
/**
 * The stand's aPaywall settings. The entrypoint copies this file to
 * core/custom/config/cms/settings/aPaywall.php. The package merges only top-level keys, so this file
 * starts from the package defaults and replaces whole sections.
 *
 * Free, Silver and Gold are this stand's seed data: aPaywall takes any number of levels with any codes.
 * The lowest level belongs to everyone: visitors and readers without a level group.
 */
$package = '/var/www/html/core/vendor/elcreator/apaywall/config/aPaywall.php';

return array_replace(is_file($package) ? require $package : [], [
    'levels' => [
        ['code' => 'free', 'label' => 'Free', 'rank' => 0],
        ['code' => 'silver', 'label' => 'Silver', 'rank' => 10, 'group' => 'Silver members'],
        ['code' => 'gold', 'label' => 'Gold', 'rank' => 20, 'group' => 'Gold members'],
    ],

    // The articles have three paragraphs; the teaser shows the first one.
    'teaser' => [
        'mode' => 'paragraphs',
        'paragraphs' => 1,
    ],

    // The stand's checkout takes test payments of its demo readers, so their orders count too (live stays).
    'orders' => [
        'environments' => ['live', 'test'],
    ],

    // One-off goods by sCommerce SKU (Catalogue). The files sit in core/storage/app/paywall (seed step downloads);
    // a course bought on its own adds the buyer to the user group that reads its lessons.
    'products' => [
        'PACK-GOLDEN-HOUR' => ['label' => 'Golden hour presets', 'files' => ['zip' => 'packs/golden-hour.zip']],
        'PACK-FILM-MONO' => ['label' => 'Film mono presets', 'files' => ['zip' => 'packs/film-mono.zip']],
        'RAW-STREET-01' => ['label' => 'Street, set 1 (RAW practice files)', 'files' => ['zip' => 'raw/street-set-1.zip']],
        'COURSE-NIGHT' => ['label' => 'Night photography', 'group' => 'Course: Night photography'],
    ],

    // The stand's sign-in page reads the page to return to from ?return=.
    'pages' => [
        'pricing' => '/pricing/',
        'login' => '/login/',
        'return_param' => 'return',
    ],

    // Owner decision: any paid level removes every ad.
    'ads' => [
        'hide_from' => 'silver',
        'slots' => [
            'top' => ['href' => '/pricing/', 'image' => '/assets/site/ads/top.svg', 'width' => 970, 'height' => 120,
                'alt' => 'Read without ads on any paid tier'],
            'inline' => ['href' => '/courses/night-photography/', 'image' => '/assets/site/ads/inline.svg', 'width' => 720, 'height' => 180,
                'alt' => 'Night photography, a video course included in Gold'],
            'sidebar' => ['href' => '/courses/', 'image' => '/assets/site/ads/sidebar.svg', 'width' => 300, 'height' => 300,
                'alt' => 'Video courses: night photography and portraits'],
        ],
    ],
]);
