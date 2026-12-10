<?php

namespace EvoSaasDemo\Tests;

use EvoSaasDemo\DownloadFiles;
use PHPUnit\Framework\TestCase;

/** The zips of the download products and how they match aPaywall's `products` of the stand. */
final class DownloadFilesTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../..';

    public function testZipHasTheRecordsOfAStoredArchive(): void
    {
        $zip = DownloadFiles::zip(['a.txt' => 'one', 'b.txt' => 'two!']);
        self::assertStringStartsWith("PK\x03\x04", $zip);
        self::assertSame(2, unpack('v', substr($zip, -14, 2))[1], 'entries in the end record');
        self::assertStringContainsString('two!', $zip);
    }

    public function testZipOpensWithTheZipExtension(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            self::markTestSkipped('no zip extension');
        }
        $file = tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($file, DownloadFiles::zip(['a.txt' => 'one', 'dir/b.txt' => 'two!']));
        $archive = new \ZipArchive();
        self::assertTrue($archive->open($file));
        self::assertSame(2, $archive->numFiles);
        self::assertSame('two!', $archive->getFromName('dir/b.txt'));
        self::assertTrue($archive->locateName('a.txt') !== false && $archive->statName('a.txt')['crc'] === crc32('one'));
        $archive->close();
        unlink($file);
    }

    public function testOneBundlePerConfiguredFile(): void
    {
        $products = require self::ROOT . '/docker/evo/aPaywall.php';
        $bundles = DownloadFiles::bundles($products['products']);
        self::assertSame(['packs/golden-hour.zip', 'packs/film-mono.zip', 'raw/street-set-1.zip'], array_keys($bundles));
        foreach ($bundles as $zip) {
            self::assertStringStartsWith("PK\x03\x04", $zip);
        }
    }
}
