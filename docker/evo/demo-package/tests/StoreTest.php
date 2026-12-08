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

    public function testARefundedOrderIsNotDueAgain(): void
    {
        self::assertSame(900, Store::dueMinor(900, 0));
        self::assertSame(0, Store::dueMinor(0, 0));
        self::assertSame(0, Store::dueMinor(500, 500), 'sCommerce reports the refunded 5.00 as due again');
        self::assertSame(0, Store::dueMinor(200, 200), 'a partial refund settles the order too');
    }
}
