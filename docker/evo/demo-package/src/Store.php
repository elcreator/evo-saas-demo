<?php

namespace EvoSaasDemo;

use Elcreator\aFina\SCommerce\Payments\CheckoutPayments;
use Elcreator\aFina\SCommerce\Payments\LedgerSubscriber;
use Illuminate\Support\Facades\DB;
use Seiger\sCommerce\Facades\sCart;
use Seiger\sCommerce\Facades\sCheckout;
use Seiger\sCommerce\Models\sOrder;
use Seiger\sCommerce\Models\sPaymentMethod;
use Seiger\sCommerce\Models\sProduct;
use Seiger\sCommerce\Payment\PaymentFlow;
use Seiger\sCommerce\Services\OrderReferenceFormatter;

/**
 * Read model for the store templates (views/site-store.latte, s_commerce_product.latte, the cart,
 * checkout, pay and thank-you pages): plain arrays, so the templates hold markup only. Every call
 * goes through sCommerce's own services (catalogue, cart, checkout, payments ledger); nothing here
 * changes an order. Every store page is uncached: it depends on the reader's cart and session.
 */
final class Store
{
    /** @return list<array<string, mixed>> the published products, in catalogue order */
    public function products(): array
    {
        $order = array_flip(Catalogue::skus());

        return sProduct::query()->where('published', 1)->get()
            ->sortBy(static fn (sProduct $p) => $order[(string) $p->sku] ?? PHP_INT_MAX)
            ->map(fn (sProduct $p) => $this->card($p))->values()->all();
    }

    /** @return array<string, mixed>|null the product of the current product page */
    public function currentProduct(): ?array
    {
        $id = (int) evo()->getPlaceholder('product');
        $product = $id > 0 ? sProduct::query()->find($id) : null;

        return $product ? $this->card($product, true) : null;
    }

    /** @return array<string, mixed>|null a product by SKU (the course page's "Buy this course") */
    public function product(string $sku): ?array
    {
        $product = sProduct::query()->where('sku', $sku)->where('published', 1)->first();

        return $product ? $this->card($product) : null;
    }

    /** @return array<string, mixed> */
    private function card(sProduct $p, bool $full = false): array
    {
        $text = DB::table('s_product_translates')->where('product', $p->id)->whereIn('lang', ['base', 'en'])->first();
        $card = [
            'id' => (int) $p->id,
            'sku' => (string) $p->sku,
            'kind' => Catalogue::product((string) $p->sku)['kind'] ?? 'pack',
            'kindLabel' => Catalogue::kindLabel((string) $p->sku),
            'title' => (string) ($text->pagetitle ?? $p->sku),
            'intro' => (string) ($text->introtext ?? ''),
            'price' => $this->money((float) $p->price_regular),
            'url' => (string) $p->link,
            'cover' => self::localPath($p->cover ? (string) $p->coverSrc : ''),
        ];
        if ($full) {
            $card['content'] = (string) ($text->content ?? '');
        }

        return $card;
    }

    /**
     * A picture URL as a site path: sCommerce builds absolute URLs from the host the CMS knows, which
     * on the stand is not always the published one. Empty or foreign: the site's hero picture.
     */
    public static function localPath(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        return str_starts_with($path, '/assets/') && !str_contains($path, '..') ? $path : '/assets/site/hero.svg';
    }

    public function money(float $amount, string $currency = 'EUR'): string
    {
        return number_format($amount, 2, '.', ' ') . ' ' . ($currency === 'EUR' ? '€' : $currency);
    }

    /** @return array{items: list<array<string, mixed>>, count: int, total: string} */
    public function cart(): array
    {
        $cart = sCart::getMiniCart();
        $items = [];
        foreach ($cart['items'] ?? [] as $item) {
            $items[] = [
                'id' => (int) ($item['id'] ?? 0),
                'title' => (string) ($item['title'] ?? $item['sku'] ?? ''),
                'sku' => (string) ($item['sku'] ?? ''),
                'kindLabel' => Catalogue::kindLabel((string) ($item['sku'] ?? '')),
                'quantity' => (int) ($item['quantity'] ?? 1),
                'price' => $this->money((float) ($item['priceAsFloat'] ?? 0)),
                'sum' => $this->money((float) ($item['sumAsFloat'] ?? 0)),
                'cover' => self::localPath((string) ($item['coverSrc'] ?? '')),
                'link' => !empty($item['link']) ? (string) $item['link'] : '#',
            ];
        }

        return ['items' => $items, 'count' => array_sum(array_column($items, 'quantity')),
            'total' => $this->money((float) ($cart['totalSum'] ?? 0))];
    }

    /** Prepares the checkout session (sCheckout::initCheckout) and returns what the form needs. */
    public function checkout(): array
    {
        $cart = sCart::getMiniCart();
        if (($cart['items'] ?? []) === []) {
            return ['empty' => true];
        }
        $data = sCheckout::initCheckout();
        // aFina marks a method whose connection cannot take payments as available: false; never offer it.
        $payments = array_values(array_filter(sCheckout::getPayments(), static fn ($p) => ($p['available'] ?? true) !== false));

        return ['empty' => false, 'user' => $data['user'], 'payments' => $payments, 'testMode' => $this->testMode()];
    }

    /** Whether the signed-in reader is a trusted test reader (their orders are test orders). */
    public function testMode(): bool
    {
        return TestUsers::emailOf((int) evo()->getLoginUserID('web')) !== null;
    }

    public function signedIn(): bool
    {
        return (int) evo()->getLoginUserID('web') > 0;
    }

    /**
     * The order this session just placed ($_SESSION['orderNumber'], set by sCheckout), or the one whose
     * identifier the payment return URL carries (status only: gift card codes stay with the session).
     */
    public function lastOrder(): ?array
    {
        $identifier = (string) ($_GET['order'] ?? '');
        if ($identifier !== '') {
            return $this->orderByIdentifier($identifier);
        }
        $id = (int) ($_SESSION['orderNumber'] ?? 0);
        $order = $id > 0 ? sOrder::query()->find($id) : null;

        return $order ? $this->order($order) : null;
    }

    /** @return list<array<string, mixed>> the signed-in reader's orders, newest first */
    public function orders(): array
    {
        $id = (int) evo()->getLoginUserID('web');

        return $id < 1 ? [] : sOrder::query()->where('user_id', $id)->whereNull('deleted_at')->orderByDesc('id')->limit(20)->get()
            ->map(fn (sOrder $o) => $this->order($o))->all();
    }

    /**
     * What the reader is asked to pay: the part of the total that was never paid. This is the same rule
     * sCommerce charges by (PaymentSchedule::nextPayment, refunds not deducted): money the shop gave back
     * is not asked for again. PaymentSummary::outstandingMinor() is a status balance, not the charge.
     */
    /** Paid by the same rule as dueMinor: a later refund does not make a paid order unpaid again. */
    public static function isPaid(int $totalMinor, int $capturedMinor): bool
    {
        return $capturedMinor > 0 && self::dueMinor($totalMinor, $capturedMinor) <= 0;
    }

    public static function dueMinor(int $totalMinor, int $capturedMinor): int
    {
        return max(0, $totalMinor - $capturedMinor);
    }

    /** @return array<string, mixed> */
    public function order(sOrder $order): array
    {
        $summary = (new PaymentFlow())->summary($order);
        $outstanding = self::dueMinor($summary->totalMinor, $summary->capturedMinor) / 100;
        $payments = DB::table('s_order_payments')->where('order_id', $order->id)->orderBy('id')->get()
            ->map(fn ($p) => ['provider' => (string) $p->provider, 'kind' => (string) $p->kind, 'status' => (string) $p->status,
                'amount' => $this->money((float) $p->amount, (string) ($p->currency ?: 'EUR'))])->all();
        $lines = array_map(fn ($l) => ['title' => (string) ($l['title'] ?? $l['sku'] ?? ''), 'sku' => (string) ($l['sku'] ?? ''),
            'quantity' => (int) ($l['quantity'] ?? 1), 'sum' => $this->money((float) ($l['sumAsFloat'] ?? 0))], (array) $order->products);

        return [
            'id' => (int) $order->id,
            'identifier' => (string) $order->identifier,
            'number' => OrderReferenceFormatter::referenceWithPrefix($order->reference) ?? ('#' . $order->id),
            'date' => (string) $order->created_at,
            'total' => $this->money((float) $order->cost, (string) $order->currency),
            'paid' => self::isPaid($summary->totalMinor, $summary->capturedMinor),
            'refunded' => $summary->refundedMinor > 0,
            'refundedText' => $this->money($summary->refundedMinor / 100, (string) $order->currency),
            'outstanding' => $outstanding,
            'outstandingText' => $this->money($outstanding, (string) $order->currency),
            'payments' => $payments,
            'lines' => $lines,
            'test' => ($order->meta['integration']['environment'] ?? 'live') === 'test',
            'paymentMessage' => (string) ($order->payment_info['message'] ?? ''),
            'paymentCode' => (string) ($order->payment_info['error_code'] ?? ''),
        ];
    }

    /**
     * The order's latest aFina payment for the thank-you page (status and pending_stage), or null.
     *
     * @return array{payment_id: string, method: string, kind: string, status: string, pending_stage: ?string}|null
     */
    public function payment(string $identifier): ?array
    {
        $payments = CheckoutPayments::class;

        return $identifier !== '' && app()->bound($payments) ? app($payments)->orderPayment($identifier) : null;
    }

    /** An order for its pay page, by its identifier (the capability sCommerce's own pay links use). */
    public function orderByIdentifier(string $identifier): ?array
    {
        $order = $identifier !== '' ? sOrder::query()->where('identifier', $identifier)->whereNull('deleted_at')->first() : null;

        return $order ? $this->order($order) : null;
    }

    /** Seconds a payment the provider has not settled counts as on its way: the reader may be back before its webhook. */
    public const IN_FLIGHT_SECONDS = 120;

    /**
     * Whether the page may ask for another payment of the order (null) or why not, see paymentStateOf().
     * $returned: the reader came back from the payment page as paid (the thank-you page), so a recent
     * checkout still open at the provider refreshes the page; on the pay page, where a cancelled checkout
     * lands, it waits without refreshing until the provider settles it.
     */
    public function paymentState(string $identifier, bool $returned): ?string
    {
        $order = $identifier !== '' ? sOrder::query()->where('identifier', $identifier)->first(['id']) : null;
        if ($order === null) {
            return null;
        }
        $payments = $this->afinaPayments((int) $order->id);
        $events = $payments->isEmpty() ? collect() : DB::table('afina_events')->where('event_type', 'PaymentCaptured')
            ->whereIn('source_entity_id', $payments->pluck('uuid')->all())->pluck('source_entity_id', 'event_id');
        $ledger = [];
        if ($events->isNotEmpty()) {
            foreach (DB::table('afina_deliveries')->whereIn('event_id', $events->keys()->all())->where('consumer_id', LedgerSubscriber::ID)
                ->get(['event_id', 'status']) as $d) {
                $ledger[(string) $events[$d->event_id]][] = (string) $d->status;
            }
        }

        $now = time();
        $rows = $payments->map(static function ($p) use ($returned, $now, $ledger): array {
            $at = max((int) strtotime((string) $p->created_at), (int) strtotime((string) $p->updated_at));
            if ($returned && isset($_SESSION) && in_array((string) $p->status, self::OPEN, true)) {
                $at = self::returnedAt($_SESSION, (string) $p->uuid, $at, $now);
            }

            return ['status' => (string) $p->status, 'stage' => $p->pending_stage, 'at' => $at, 'ledger' => $ledger[(string) $p->uuid] ?? []];
        })->all();

        return self::paymentStateOf($rows, $now, $returned);
    }

    private function afinaPayments(int $orderId): \Illuminate\Support\Collection
    {
        return DB::table('afina_payments')->where('commerce_source', 'scommerce')->where('order_local_id', (string) $orderId)
            ->get(['uuid', 'status', 'pending_stage', 'created_at', 'updated_at', 'method_code', 'amount_minor', 'remote_payment_id']);
    }

    /**
     * The pay method that sends the reader back to the checkout they left (cancelled) on the pay page, or null.
     * Asked again with the same order, method and amount, aFina answers with the same payment and its
     * Checkout URL: no second payment, so nothing could be charged twice.
     *
     * @param array{id: int, outstanding: float|int} $order
     * @return ?array<string, mixed> one of payMethods()
     */
    public function resumePayment(array $order): ?array
    {
        $rows = $this->afinaPayments((int) $order['id'])->map(static fn ($p) => ['status' => (string) $p->status,
            'stage' => $p->pending_stage, 'method' => (string) $p->method_code, 'amount' => (int) $p->amount_minor,
            'remote' => (string) $p->remote_payment_id])->all();

        return self::resumableOf($rows, (int) round($order['outstanding'] * 100), $this->payMethods());
    }

    /**
     * @param list<array{status: string, stage: ?string, method: string, amount: int, remote: string}> $payments
     * @param list<array<string, mixed>> $methods payMethods()
     * @return ?array<string, mixed> the only aFina pay method of the one open Checkout session, when its amount is
     *         what is due now (another amount would open a second session while the first can still be paid)
     */
    public static function resumableOf(array $payments, int $dueMinor, array $methods): ?array
    {
        $open = array_values(array_filter($payments, static fn ($p) => in_array($p['status'], self::OPEN, true)));
        $p = count($open) === 1 ? $open[0] : null;
        if ($p === null || $p['status'] !== 'pending' || $p['stage'] !== 'awaiting_customer'
            || !str_starts_with($p['remote'], 'cs_') || $p['amount'] !== $dueMinor || $p['method'] === '') {
            return null;
        }
        // aFina's sCommerce keys: `afina_<connection public id>_<method code>` (CheckoutPayments::parse()).
        $same = array_values(array_filter($methods, static fn ($m) => preg_match('/^afina_[0-9a-f-]{36}_([a-z][a-z0-9_]{0,31})$/D',
            (string) ($m['key'] ?? ''), $k) === 1 && $k[1] === $p['method']));

        return count($same) === 1 ? $same[0] : null;
    }

    /** aFina payment statuses that are not final yet. */
    private const OPEN = ['created', 'unknown', 'pending'];

    /** aFina payment statuses holding the customer's money. */
    private const CAPTURED = ['captured', 'partially_captured'];

    /** Statuses of a delivery aFina is still working on. */
    private const DELIVERING = ['queued', 'running', 'retry', 'parked'];

    /**
     * When the wait for an open payment starts: its last change, or the reader's first return for it
     * if later, so time spent on the provider's page does not use up the wait. Kept in the session.
     */
    public static function returnedAt(array &$session, string $uuid, int $at, int $now): int
    {
        $session['saasDemoReturnedAt'][$uuid] ??= $now;

        return max($at, (int) $session['saasDemoReturnedAt'][$uuid]);
    }

    /**
     * @param list<array{status: string, stage: ?string, at: int, ledger: list<string>}> $payments the order's aFina
     *        payments (at: last change, Unix time; ledger: statuses of the store ledger's deliveries of its captures)
     * @return ?string null: another payment may be offered; 'processing': on its way, the page refreshes;
     *         'held': captured but not booked by the store's ledger, the shop has to check it;
     *         'stale': still open at the provider after the wait, it may still take the money (only a failed one is final)
     */
    public static function paymentStateOf(array $payments, int $now, bool $returned): ?string
    {
        $state = null;
        foreach ($payments as $p) {
            $recent = $now - $p['at'] < self::IN_FLIGHT_SECONDS;
            if (in_array($p['status'], self::CAPTURED, true)) {
                $unbooked = array_diff($p['ledger'], ['succeeded', 'ignored']);
                if (array_intersect($unbooked, self::DELIVERING) !== [] || ($p['ledger'] === [] && $recent)) {
                    $state ??= 'processing';
                } elseif ($unbooked !== [] || $p['ledger'] === []) {
                    return 'held'; // e.g. a dead delivery: charging again would take the money twice
                }
                continue;
            }
            if ($p['status'] === 'pending' && $p['stage'] === 'processing') {
                $state ??= 'processing'; // finished by the reader, the money is not there yet (e.g. SEPA)
            } elseif (in_array($p['status'], self::OPEN, true) && $recent && ($returned || $p['stage'] !== 'awaiting_customer')) {
                $state ??= 'processing';
            } elseif (in_array($p['status'], self::OPEN, true)) {
                $stale = true;
            }
        }

        return $state ?? (isset($stale) ? 'stale' : null);
    }

    /** @return list<array<string, mixed>> methods paying the rest of an order with one button (the gift card has its own form) */
    public function payMethods(): array
    {
        return array_values(array_filter(sCheckout::getPayments(), static fn ($p) => ($p['available'] ?? true) !== false
            && !self::isGiftCard($p)));
    }

    /** aVoucher's gift card method (`s_payment_methods` name `giftcard`): it pays with a code, never with one button. */
    public static function isGiftCard(array $payment): bool
    {
        return ($payment['name'] ?? '') === 'giftcard';
    }

    /**
     * aVoucher's form for paying what an order still owes with a gift card code (it posts to sCommerce's
     * pay link with the order), or ''. Store orders only: tiers are subscriptions, never store orders.
     */
    public function giftCardForm(string $identifier): string
    {
        foreach (sCheckout::getPayments() as $p) {
            $row = self::isGiftCard($p) ? sPaymentMethod::query()->find((int) ($p['id'] ?? 0)) : null;
            if ($row !== null && class_exists((string) $row->class)) {
                return (string) (new $row->class((string) $row->identifier))->payButton($identifier);
            }
        }

        return '';
    }

    /** sCommerce's answer to a pay form posted without script (it redirects back here), once. */
    public function payResponse(): ?array
    {
        $response = $_SESSION['payOrderResponse'] ?? null;
        unset($_SESSION['payOrderResponse']);

        return is_array($response) ? $response : null;
    }

    /** CSRF token of the session, for the store forms and script (uncached pages only). */
    public function token(): string
    {
        return function_exists('csrf_token') ? (string) csrf_token() : '';
    }

    /** Cart lines for the header link, or 0 (the snippet runs on every page, cached ones included). */
    public function cartCount(): int
    {
        return (int) array_sum(array_map(static fn ($i) => (int) ($i['quantity'] ?? 0), sCart::getMiniCart()['items'] ?? []));
    }
}
