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

    /** Ledger figures in cents: total, captured (refunds not deducted); refunds never make money due again. */
    public function testDueIsWhatWasNeverPaid(): void
    {
        self::assertSame(900, Store::dueMinor(900, 0), 'unpaid');
        self::assertSame(0, Store::dueMinor(900, 900), 'paid');
    }

    public function testAPaidAndRefundedOrderHasNothingDue(): void
    {
        // 5.00 captured, 5.00 refunded: sCommerce's balance says 5.00 due.
        self::assertSame(0, Store::dueMinor(500, 500));
    }

    public function testAPartlyPaidOrderWithARefundStillShowsItsUnpaidRemainder(): void
    {
        // 25.00 total, 10.00 captured, 3.00 of it refunded: 15.00 was never paid.
        self::assertSame(1500, Store::dueMinor(2500, 1000));
    }
}
