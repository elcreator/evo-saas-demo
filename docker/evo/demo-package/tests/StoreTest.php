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

    public function testARefundedOrderStaysPaidOnEveryPage(): void
    {
        // Fully and partly refunded orders were captured in full: both pages say paid, the order page adds "Refunded".
        self::assertTrue(Store::isPaid(500, 500));
        self::assertFalse(Store::isPaid(2500, 1000), 'partly paid');
        self::assertFalse(Store::isPaid(900, 0), 'unpaid');
    }

    public function testAPartlyPaidOrderWithARefundStillShowsItsUnpaidRemainder(): void
    {
        // 25.00 total, 10.00 captured, 3.00 of it refunded: 15.00 was never paid.
        self::assertSame(1500, Store::dueMinor(2500, 1000));
    }

    /** Back from the payment page: the provider has the capture, the store's ledger does not yet. */
    public function testACaptureNotYetInTheLedgerIsInFlight(): void
    {
        $captured = static fn (array $ledger, string $status = 'captured') => [['status' => $status, 'stage' => null, 'at' => 1000, 'ledger' => $ledger]];
        self::assertSame('processing', Store::paymentStateOf($captured(['queued']), 1005, true));
        self::assertSame('processing', Store::paymentStateOf($captured(['retry']), 1005, false), 'the pay page waits too');
        self::assertSame('processing', Store::paymentStateOf($captured([]), 1005, false), 'no delivery yet');
        self::assertNull(Store::paymentStateOf($captured(['succeeded']), 1005, true), 'booked');
        self::assertNull(Store::paymentStateOf($captured(['ignored'], 'partially_captured'), 1005, true));
    }

    /** Review: the customer was charged but the ledger delivery died: no second payment, the shop checks it. */
    public function testACaptureTheLedgerNeverBookedIsHeldForTheShop(): void
    {
        $captured = static fn (array $ledger, string $status = 'captured') => [['status' => $status, 'stage' => null, 'at' => 1000, 'ledger' => $ledger]];
        self::assertSame('held', Store::paymentStateOf($captured(['dead']), 1005, false));
        self::assertSame('held', Store::paymentStateOf($captured(['cancelled'], 'partially_captured'), 99999, true));
        self::assertSame('held', Store::paymentStateOf($captured([]), 1000 + Store::IN_FLIGHT_SECONDS, false), 'never delivered');
        $both = [['status' => 'pending', 'stage' => 'processing', 'at' => 1000, 'ledger' => []], ...$captured(['dead'])];
        self::assertSame('held', Store::paymentStateOf($both, 1005, false), 'money held wins over money on its way');
    }

    public function testACheckoutStillOpenCountsOnlyAfterAReturnAndOnlyWhileRecent(): void
    {
        $open = [['status' => 'pending', 'stage' => 'awaiting_customer', 'at' => 1000, 'ledger' => []]];
        self::assertSame('processing', Store::paymentStateOf($open, 1010, true), 'returned as paid, webhook not in yet');
        self::assertSame('stale', Store::paymentStateOf($open, 1010, false), 'the pay page, where a cancelled checkout lands');
        self::assertSame('stale', Store::paymentStateOf($open, 1000 + Store::IN_FLIGHT_SECONDS, true), 'it stops refreshing');
    }

    /** Review: a checkout still open after the wait may yet be paid by a late webhook: no second payment until it fails. */
    public function testOnlyAFailedPaymentLetsTheReaderPayAgain(): void
    {
        foreach (['created', 'unknown', 'pending'] as $status) {
            self::assertSame('stale', Store::paymentStateOf([['status' => $status, 'stage' => null, 'at' => 1000, 'ledger' => []]], 99999, false), $status);
        }
        $failedThenOpen = [['status' => 'failed', 'stage' => null, 'at' => 0, 'ledger' => []],
            ['status' => 'pending', 'stage' => 'awaiting_customer', 'at' => 1000, 'ledger' => []]];
        self::assertSame('stale', Store::paymentStateOf($failedThenOpen, 99999, true));
        self::assertNull(Store::paymentStateOf([['status' => 'failed', 'stage' => null, 'at' => 1000, 'ledger' => []]], 99999, false));
    }

    public function testMoneyOnItsWayBlocksAnotherPaymentAndAFailureDoesNot(): void
    {
        self::assertSame('processing', Store::paymentStateOf([['status' => 'pending', 'stage' => 'processing', 'at' => 0, 'ledger' => []]], 99999, false));
        self::assertSame('processing', Store::paymentStateOf([['status' => 'unknown', 'stage' => null, 'at' => 1000, 'ledger' => []]], 1030, false));
        self::assertNull(Store::paymentStateOf([['status' => 'failed', 'stage' => null, 'at' => 1000, 'ledger' => []]], 1001, true));
        self::assertNull(Store::paymentStateOf([], 1000, true), 'no payment yet');
    }

    /** Review: a cancelled card checkout left the order unpayable; it stays open at Stripe and the pay page continues it. */
    public function testACancelledCheckoutIsContinuedWithTheSamePayMethod(): void
    {
        $card = ['key' => 'afina_ef55d9be-a36f-4332-a932-eb31757159d2_card', 'title' => 'Card'];
        $sepa = ['key' => 'afina_ef55d9be-a36f-4332-a932-eb31757159d2_sepa_debit', 'title' => 'SEPA'];
        $open = ['status' => 'pending', 'stage' => 'awaiting_customer', 'method' => 'card', 'amount' => 900, 'remote' => 'cs_test_1'];
        $failed = ['status' => 'failed', 'stage' => null, 'method' => 'card', 'amount' => 900, 'remote' => 'cs_test_0'];

        self::assertSame($card, Store::resumableOf([$failed, $open], 900, [$sepa, $card]));
        self::assertNull(Store::resumableOf([$open], 500, [$card]), 'another amount would open a second session');
        self::assertNull(Store::resumableOf([$open, ['remote' => 'cs_test_2'] + $open], 900, [$card]), 'two open sessions');
        self::assertNull(Store::resumableOf([['stage' => 'processing'] + $open], 900, [$card]), 'paid, the money is on its way');
        self::assertNull(Store::resumableOf([['status' => 'unknown'] + $open], 900, [$card]), 'not known to be open');
        self::assertNull(Store::resumableOf([['remote' => 'pi_1'] + $open], 900, [$card]), 'not a Checkout session');
        self::assertNull(Store::resumableOf([$open], 900, [$sepa]), 'its method is not offered');
        self::assertNull(Store::resumableOf([$open], 900, [$card, ['key' => 'afina_00000000-0000-0000-0000-000000000000_card']]), 'two card methods');
        self::assertNull(Store::resumableOf([$failed], 900, [$card]), 'nothing open: the usual buttons');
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
        self::assertSame('processing', Store::paymentStateOf([['status' => 'pending', 'stage' => 'awaiting_customer', 'at' => $at, 'ledger' => []]], 1180, true));
        self::assertSame(1180, Store::returnedAt($session, 'p1', 1000, 1250), 'a reload keeps the first return');
        $at = Store::returnedAt($session, 'p1', 1000, 1180 + Store::IN_FLIGHT_SECONDS);
        self::assertSame('stale', Store::paymentStateOf([['status' => 'pending', 'stage' => 'awaiting_customer', 'at' => $at, 'ledger' => []]], 1180 + Store::IN_FLIGHT_SECONDS, true));
        self::assertSame(1300, Store::returnedAt($session, 'p1', 1300, 1310), 'a later change of the payment counts');
    }
}
