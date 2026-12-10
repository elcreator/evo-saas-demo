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

    /** Back from the payment page: the provider has the capture, the store's ledger does not yet. */
    public function testACaptureNotYetInTheLedgerIsInFlight(): void
    {
        $captured = [['status' => 'captured', 'stage' => null, 'at' => 1000]];
        self::assertTrue(Store::inFlight($captured, ['queued', 'queued'], 1005, true));
        self::assertTrue(Store::inFlight($captured, ['succeeded', 'retry'], 1005, false), 'the pay page waits too');
        self::assertFalse(Store::inFlight($captured, ['succeeded', 'ignored'], 1005, true), 'booked');
        self::assertFalse(Store::inFlight($captured, ['dead'], 1005, true), 'a dead delivery waits for the owner');
    }

    public function testACheckoutStillOpenCountsOnlyAfterAReturnAndOnlyWhileRecent(): void
    {
        $open = [['status' => 'pending', 'stage' => 'awaiting_customer', 'at' => 1000]];
        self::assertTrue(Store::inFlight($open, [], 1010, true), 'returned as paid, webhook not in yet');
        self::assertFalse(Store::inFlight($open, [], 1010, false), 'the pay page, where a cancelled checkout lands');
        self::assertFalse(Store::inFlight($open, [], 1000 + Store::IN_FLIGHT_SECONDS, true), 'an abandoned checkout stops waiting');
    }

    public function testMoneyOnItsWayBlocksAnotherPaymentAndAFailureDoesNot(): void
    {
        self::assertTrue(Store::inFlight([['status' => 'pending', 'stage' => 'processing', 'at' => 0]], [], 99999, false));
        self::assertTrue(Store::inFlight([['status' => 'unknown', 'stage' => null, 'at' => 1000]], [], 1030, false));
        self::assertFalse(Store::inFlight([['status' => 'failed', 'stage' => null, 'at' => 1000]], [], 1001, true));
        self::assertFalse(Store::inFlight([], [], 1000, true), 'no payment yet');
    }

    public function testOnlyAVouchersGiftCardMethodIsLeftToItsOwnForm(): void
    {
        self::assertTrue(Store::isGiftCard(['name' => 'giftcard', 'key' => 'giftcard']));
        self::assertFalse(Store::isGiftCard(['name' => 'stripe_card', 'key' => 'stripe_card']));
        self::assertFalse(Store::isGiftCard(['key' => 'giftcard']), 'by its method name, not its key');
    }

    /** A pay form posted without script: sCommerce leaves its answer in the session for one page. */
    public function testThePayAnswerIsShownOnce(): void
    {
        $_SESSION['payOrderResponse'] = ['success' => false, 'message' => 'No balance left'];
        $store = new Store();
        self::assertSame('No balance left', $store->payResponse()['message'] ?? null);
        self::assertNull($store->payResponse());
    }

    /** Three minutes on the provider's page, back before the webhook: the wait starts at the return. */
    public function testTheWaitStartsWhenTheReaderReturns(): void
    {
        $session = [];
        $at = Store::returnedAt($session, 'p1', 1000, 1180);
        self::assertSame(1180, $at);
        self::assertTrue(Store::inFlight([['status' => 'pending', 'stage' => 'awaiting_customer', 'at' => $at]], [], 1180, true));
        self::assertSame(1180, Store::returnedAt($session, 'p1', 1000, 1250), 'a reload keeps the first return');
        $at = Store::returnedAt($session, 'p1', 1000, 1180 + Store::IN_FLIGHT_SECONDS);
        self::assertFalse(Store::inFlight([['status' => 'pending', 'stage' => 'awaiting_customer', 'at' => $at]], [], 1180 + Store::IN_FLIGHT_SECONDS, true));
        self::assertSame(1300, Store::returnedAt($session, 'p1', 1300, 1310), 'a later change of the payment counts');
    }
}
