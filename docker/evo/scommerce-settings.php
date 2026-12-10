<?php
// Demo settings for sCommerce, applied by entrypoint.sh after `vendor:publish --force` resets them:
// EUR only, the Virtual type selectable in Commerce > Settings > Available types (every product of
// Frame & Light is Virtual: preset packs, RAW sets, a course, a gift card), no delivery step, order
// numbers LENS-1001, LENS-1002, ... (order id + 1000, with a prefix), and a higher storefront order
// limit for the stand's own walks.
$file = '/var/www/html/core/custom/config/seiger/settings/sCommerce.php';
$settings = require $file;
$settings['basic']['main_currency'] = 'EUR';
$settings['basic']['available_currencies'] = ['EUR'];
$settings['basic']['deliveries_on'] = 0;
$settings['product']['available_modes'] = array_values(array_unique(array_merge(
    array_map('intval', $settings['product']['available_modes'] ?? []), [0, 6])));
$settings['orders']['reference']['start_default'] = 1001;
$settings['orders']['reference']['prefix_default'] = 'LENS-';
// The seed and bin/demo.sh verify place their orders from one container address (default 10 per 10 minutes).
$settings['orders']['rate_limit'] = 100;
file_put_contents($file, '<?php return ' . var_export($settings, true) . ";\n");
