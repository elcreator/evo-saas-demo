<?php

namespace EvoSaasDemo\Tests;

use EvoSaasDemo\Store;
use PHPUnit\Framework\TestCase;

/** Store pictures are served as site paths, whatever host sCommerce put in front of them. */
final class StoreTest extends TestCase
{
    public function testAbsoluteUrlBecomesASitePath(): void
    {
        self::assertSame('/assets/sgallery/product/3/pack-golden-hour.jpg',
            Store::localPath('http://evo/assets/sgallery/product/3/pack-golden-hour.jpg'));
        self::assertSame('/assets/site/products/x.jpg', Store::localPath('/assets/site/products/x.jpg'));
    }

    public function testMissingOrForeignPicturesFallBackToTheHero(): void
    {
        self::assertSame('/assets/site/hero.svg', Store::localPath(''));
        self::assertSame('/assets/site/hero.svg', Store::localPath('https://cdn.example.com/x.jpg'));
        self::assertSame('/assets/site/hero.svg', Store::localPath('/assets/../core/config.php'));
    }
}
