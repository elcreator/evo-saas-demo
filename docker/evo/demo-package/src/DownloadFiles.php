<?php

namespace EvoSaasDemo;

/**
 * The files behind the stand's download products (aPaywall `products`): one small stored zip per file key,
 * built in plain PHP so the seed needs no zip extension.
 */
final class DownloadFiles
{
    /**
     * @param array<string, mixed> $products aPaywall's `products`
     * @return array<string, string> path in the download store => zip bytes
     */
    public static function bundles(array $products): array
    {
        $bundles = [];
        foreach ($products as $sku => $product) {
            foreach ($product['files'] ?? [] as $path) {
                $title = (string) ($product['label'] ?? $sku);
                $bundles[(string) $path] = self::zip([
                    'README.txt' => "$title\nFrame & Light demo file for $sku.\nThe stand's test purchase, nothing more.\n",
                ]);
            }
        }
        return $bundles;
    }

    /** @param array<string, string> $entries name => content */
    public static function zip(array $entries): string
    {
        $data = $central = '';
        foreach ($entries as $name => $content) {
            $crc = crc32($content);
            $size = strlen($content);
            $head = pack('vvvvvVVVvv', 20, 0, 0, 0, 0x21, $crc, $size, $size, strlen($name), 0);
            $central .= "PK\x01\x02" . pack('v', 20) . $head . pack('vvvVV', 0, 0, 0, 0, strlen($data)) . $name;
            $data .= "PK\x03\x04" . $head . $name . $content;
        }
        $count = count($entries);
        return $data . $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, $count, $count, strlen($central), strlen($data), 0);
    }
}
