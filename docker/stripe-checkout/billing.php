<?php
/**
 * Stripe Billing in the Checkout mock (included by server.php). stripe-mock has no state, so the mock keeps it:
 *
 * - /v1/prices            the stand's recurring prices (prices.json: EUR, VAT included).
 * - /v1/checkout/sessions mode=subscription: a session for one price; Pay on /pay/{id} starts the subscription
 *                         with its first invoice paid. POST .../{id}/expire closes an open session of either mode.
 * - /v1/subscriptions     GET (expand[]=schedule, latest_invoice), POST (items with proration_behavior
 *                         always_invoice and payment_behavior pending_if_incomplete, cancel_at_period_end,
 *                         cancel_at) and DELETE (cancel now).
 * - /v1/subscription_schedules  create from_subscription, update phases, release.
 * - /v1/invoices/{id}, /v1/invoice_payments (by invoice and status, or by payment_intent, expand[]=data.invoice).
 * - /subscriptions        the page of the "clock": Advance period (paid or fail), Retry (paid or fail), Cancel at
 *                         period end, Resend webhook, Resend the last webhook again. GET /subscriptions/{id} is
 *                         the JSON state for scripts.
 *
 * Every write is first sent to stripe-mock, which checks the parameters against Stripe's OpenAPI spec (names,
 * types and enum values; it lets unknown keys inside a list item through); a 400 from it is the answer. The periods run on a clock per subscription, as test clocks do at Stripe: Advance
 * period moves it to the period end. Event times and payment times are the wall clock, so a receiver never
 * sees a time in its future. Each subscription's webhooks go out in order: one the shop did not take holds the
 * rest until Resend.
 */

declare(strict_types=1);

/** Failed attempts of a renewal after which Stripe stops retrying and cancels (its default setting). */
const BILLING_ATTEMPTS = 4;
/** Days from a failed attempt to the next one. */
const RETRY_DAYS = 3;
/** Stripe drops a pending update whose invoice stays unpaid this long. */
const PENDING_UPDATE_SECONDS = 23 * 3600;

final class BillingError extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly array $body)
    {
        parent::__construct((string) ($body['error']['message'] ?? 'error'));
    }

    public static function of(int $status, ?string $code, string $message, ?string $param = null, string $type = 'invalid_request_error'): self
    {
        return new self($status, ['error' => array_filter(['type' => $type, 'code' => $code, 'message' => $message, 'param' => $param],
            static fn ($v) => $v !== null)]);
    }

    public static function missing(string $what, string $id, string $param = 'id'): self
    {
        return self::of(404, 'resource_missing', "No such $what: '$id'", $param);
    }
}

/** Whether a request is one billing() answers; the rest goes on to the payment routes and the proxy. */
function billing(string $mock, string $public, string $path, string $method): bool
{
    $api = preg_match('~^/v1/(prices|subscriptions|subscription_schedules|invoices|invoice_payments)(/|$)~', $path)
        || ($method === 'GET' && preg_match('~^/v1/customers/cus_local_[a-f0-9]+$~', $path))
        || preg_match('~^/v1/checkout/sessions/cs_[A-Za-z0-9_]+/expire$~', $path)
        || ($method === 'POST' && $path === '/v1/checkout/sessions' && (formOf('POST')['mode'] ?? null) === 'subscription')
        || ($method === 'GET' && preg_match('~^/v1/checkout/sessions/(cs_[A-Za-z0-9_]+)$~', $path, $m) && (load($m[1])['mode'] ?? null) === 'subscription');

    if ($api) {
        billingApi($mock, $public, $path, $method);
        return true;
    }
    if ($path === '/subscriptions' && $method === 'GET') {
        subscriptionsPage();
        return true;
    }
    if (preg_match('~^/subscriptions/(sub_local_[a-f0-9]+)$~', $path, $m)) {
        $method === 'POST' ? subscriptionAction($m[1], (string) ($_POST['action'] ?? '')) : subscriptionJson($m[1]);
        return true;
    }
    return false;
}

/** @return array<string, mixed> the form of a POST, or the query of any other request */
function formOf(string $method): array
{
    parse_str($method === 'POST' ? (string) (file_get_contents('php://input') ?: '') : (string) ($_SERVER['QUERY_STRING'] ?? ''), $params);
    return $params;
}

function billingApi(string $mock, string $public, string $path, string $method): void
{
    if (!preg_match('~^Bearer [sr]k_test_~', (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''))) {
        stripeError(401, null, 'Invalid API Key provided: the local mock accepts test keys only.');
    }
    $params = formOf($method);
    if ($method === 'GET') {
        try {
            reply(200, billingRead($path, $params));
        } catch (BillingError $e) {
            reply($e->status, $e->body);
        }
        return;
    }

    $form = $method === 'POST' ? (string) (file_get_contents('php://input') ?: '') : (string) ($_SERVER['QUERY_STRING'] ?? '');
    [$status, $refusal] = validated($mock, $method, $path, $form);
    if ($status !== null) {
        replyBody($status, $refusal);
        return;
    }
    $key = trim((string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''));
    [$status, $body, $then, $headers] = idempotent($key, "$method $path $form", static fn () => billingWrite($public, $path, $method, $params));
    replyBody($status, $body, $headers);
    $then();
}

/**
 * stripe-mock's verdict on a write's parameters: a 400 or 401 of it, or nulls.
 *
 * @return array{0: ?int, 1: string}
 */
function validated(string $mock, string $method, string $path, string $form): array
{
    $key = 'Authorization: Bearer ' . (getenv('STRIPE_MOCK_KEY') ?: 'sk_test_localmock');
    [$status, $body] = http($method, $mock . $path . ($method !== 'POST' && $form !== '' ? "?$form" : ''),
        [$key, 'Content-Type: application/x-www-form-urlencoded'], $method === 'POST' ? $form : null);
    return in_array($status, [400, 401], true) ? [$status, $body] : [null, ''];
}

/**
 * Runs a write once per Idempotency-Key under the billing lock: a repeat with the same request gets the first
 * answer (Idempotent-Replayed), one with other parameters an idempotency_error, as at Stripe.
 *
 * @param callable(): array{0: int, 1: array, 2: ?string} $write status, JSON, the subscription whose webhooks follow
 * @return array{0: int, 1: string, 2: callable, 3: list<string>}
 */
function idempotent(string $key, string $request, callable $write): array
{
    $lock = billingLock();
    try {
        $file = $key !== '' ? STORE . '/idem_' . hash('sha256', $key) . '.json' : null;
        $headers = $key !== '' ? ["Idempotency-Key: $key"] : [];
        if ($file !== null && is_file($file)) {
            $first = json_decode((string) file_get_contents($file), true);
            if (!hash_equals((string) ($first['request'] ?? ''), hash('sha256', $request)) || !isset($first['body'])) {
                return [400, (string) json_encode(BillingError::of(400, null, "Keys for idempotent requests can only be used with the same parameters they were first used with. Try using a key other than '$key' if you meant to execute a different request.",
                    null, 'idempotency_error')->body), static fn () => null, $headers];
            }
            $sub = $first['subscription'] ?? null;
            return [(int) $first['status'], (string) $first['body'], static fn () => $sub !== null ? sendQueued($sub) : null, [...$headers, 'Idempotent-Replayed: true']];
        }
        try {
            [$status, $json, $then] = $write();
        } catch (BillingError $e) {
            [$status, $json, $then] = [$e->status, $e->body, null];
        }
        $body = (string) json_encode($json, JSON_UNESCAPED_SLASHES);
        if ($file !== null) {
            writeJson($file, ['request' => hash('sha256', $request), 'status' => $status, 'body' => $body, 'subscription' => is_string($then) ? $then : null]);
        }
        $after = match (true) {
            is_string($then) => static fn () => sendQueued($then),
            is_callable($then) => $then,
            default => static fn () => null,
        };
        return [$status, $body, $after, $headers];
    } finally {
        flock($lock, LOCK_UN);
    }
}

/** @return resource the billing lock, held while a write reads and saves state */
function billingLock()
{
    $lock = fopen(STORE . '/.billing.lock', 'c');
    flock($lock, LOCK_EX);
    return $lock;
}

// ------------------------------------------------------------------------------------------ reads

function billingRead(string $path, array $params): array
{
    $expand = array_map('strval', (array) ($params['expand'] ?? []));
    if ($path === '/v1/prices') {
        $keys = (array) ($params['lookup_keys'] ?? []);
        $all = array_values(array_filter(array_keys(prices()), static fn ($id) => $keys === [] || in_array(prices()[$id]['lookup_key'], $keys, true)));
        return ['object' => 'list', 'data' => array_map('publicPrice', $all), 'has_more' => false, 'url' => '/v1/prices'];
    }
    if (preg_match('~^/v1/prices/([A-Za-z0-9_]+)$~', $path, $m)) {
        isset(prices()[$m[1]]) || throw BillingError::missing('price', $m[1]);
        return publicPrice($m[1]);
    }
    if (preg_match('~^/v1/subscriptions/([A-Za-z0-9_]+)$~', $path, $m)) {
        return publicSubscription(subscription($m[1]), $expand);
    }
    if (preg_match('~^/v1/subscription_schedules/([A-Za-z0-9_]+)$~', $path, $m)) {
        return publicSchedule(schedule($m[1]));
    }
    if (preg_match('~^/v1/customers/(cus_local_[a-f0-9]+)$~', $path, $m)) {
        $file = STORE . '/cbal_' . md5($m[1]) . '.json';
        return ['id' => $m[1], 'object' => 'customer', 'balance' => is_file($file) ? json_decode((string) file_get_contents($file), true)['balance'] : 0, 'livemode' => false];
    }
    if (preg_match('~^/v1/invoices/([A-Za-z0-9_]+)$~', $path, $m)) {
        return publicInvoice(invoice($m[1]), in_array('payments', $expand, true));
    }
    if ($path === '/v1/invoice_payments') {
        return invoicePayments($params, in_array('data.invoice', $expand, true));
    }
    if (preg_match('~^/v1/checkout/sessions/(cs_[A-Za-z0-9_]+)$~', $path, $m)) {
        return publicSession(load($m[1]) ?? throw BillingError::missing('checkout.session', $m[1]));
    }
    throw BillingError::of(404, null, "Unrecognized request URL (GET: $path).");
}

/** @param array<string, mixed> $params invoice, status, payment[type], payment[payment_intent], limit, starting_after */
function invoicePayments(array $params, bool $withInvoice): array
{
    $rows = [];
    foreach (allOf('in_local_') as $invoice) {
        foreach ($invoice['payments'] as $payment) {
            $rows[] = [$payment, $invoice];
        }
    }
    usort($rows, static fn ($a, $b) => $b[0]['_seq'] <=> $a[0]['_seq']);
    $intent = $params['payment']['payment_intent'] ?? null;
    $rows = array_values(array_filter($rows, static fn ($r) => (!isset($params['invoice']) || $r[1]['id'] === $params['invoice'])
        && (!isset($params['status']) || $r[0]['status'] === $params['status']) && ($intent === null || $r[0]['intent'] === $intent)));
    if (isset($params['starting_after'])) {
        $at = array_search((string) $params['starting_after'], array_map(static fn ($r) => $r[0]['id'], $rows), true);
        $rows = $at === false ? [] : array_slice($rows, $at + 1);
    }
    $limit = max(1, min(100, (int) ($params['limit'] ?? 10)));
    return ['object' => 'list', 'data' => array_map(static fn ($r) => publicInvoicePayment($r[0], $r[1], $withInvoice), array_slice($rows, 0, $limit)),
        'has_more' => count($rows) > $limit, 'url' => '/v1/invoice_payments'];
}

// ----------------------------------------------------------------------------------------- writes

/**
 * One write of the API, under the billing lock.
 *
 * @return array{0: int, 1: array, 2: string|callable|null} status, JSON, then: a subscription id whose webhooks go
 *         out after the answer, or a callable to run after it
 */
function billingWrite(string $public, string $path, string $method, array $params): array
{
    $expand = array_map('strval', (array) ($params['expand'] ?? []));
    if ($method === 'POST' && $path === '/v1/checkout/sessions') {
        return [200, publicSession(createSubscriptionSession($public, $params)), null];
    }
    if ($method === 'POST' && preg_match('~^/v1/checkout/sessions/(cs_[A-Za-z0-9_]+)/expire$~', $path, $m)) {
        $session = expireSession($m[1]);
        return [200, publicSession($session), static function () use ($session): void {
            post($session, $session['pending']);
        }];
    }
    if (preg_match('~^/v1/subscriptions/([A-Za-z0-9_]+)$~', $path, $m)) {
        $sub = subscription($m[1]);
        $sub = $method === 'DELETE' ? cancelNow($sub) : ($method === 'POST' ? editSubscription($sub, $params) : throw BillingError::of(404, null, "Unrecognized request URL ($method: $path)."));
        return [200, publicSubscription($sub, $expand), $sub['id']];
    }
    if ($method === 'POST' && $path === '/v1/subscription_schedules') {
        $schedule = createSchedule($params);
        return [200, publicSchedule($schedule), $schedule['subscription']];
    }
    if ($method === 'POST' && preg_match('~^/v1/subscription_schedules/([A-Za-z0-9_]+)(/release)?$~', $path, $m)) {
        $schedule = isset($m[2]) ? releaseSchedule(schedule($m[1])) : updateSchedule(schedule($m[1]), $params);
        return [200, publicSchedule($schedule), $schedule['subscription']];
    }
    throw BillingError::of(404, null, "Unrecognized request URL ($method: $path).");
}

function createSubscriptionSession(string $public, array $params): array
{
    $lines = array_values((array) ($params['line_items'] ?? []));
    count($lines) === 1 || throw BillingError::of(400, 'parameter_invalid', 'The mock sells one price per subscription Checkout Session.', 'line_items');
    $price = (string) ($lines[0]['price'] ?? '');
    isset(prices()[$price]) || throw BillingError::missing('price', $price, 'line_items[0][price]');
    $quantity = (int) ($lines[0]['quantity'] ?? 1);
    $quantity >= 1 || throw BillingError::of(400, 'parameter_invalid_integer', 'Invalid positive integer', 'line_items[0][quantity]');
    $customer = isset($params['customer']) ? (string) $params['customer'] : null;
    $id = 'cs_test_local_' . bin2hex(random_bytes(12));
    $session = [
        'id' => $id,
        'mode' => 'subscription',
        'success_url' => (string) ($params['success_url'] ?? ''),
        'cancel_url' => (string) ($params['cancel_url'] ?? ''),
        'client_reference_id' => $params['client_reference_id'] ?? null,
        'metadata' => (array) ($params['metadata'] ?? []),
        'subscription_metadata' => (array) ($params['subscription_data']['metadata'] ?? []),
        'price' => $price,
        'quantity' => $quantity,
        'currency' => prices()[$price]['currency'],
        'amount_total' => prices()[$price]['unit_amount'] * $quantity,
        'name' => priceName($price),
        'allowed_payment_method_types' => array_values((array) ($params['allowed_payment_method_types'] ?? $params['payment_method_types'] ?? ['card'])),
        'status' => 'open',
        'payment_status' => 'unpaid',
        'payment_intent' => null,
        'customer' => $customer,
        'subscription' => null,
        'invoice' => null,
        'created' => time(),
        'expires_at' => time() + 86400,
        'url' => "$public/pay/$id",
    ];
    save($session);
    return $session;
}

/** Closes an open session of either mode. The pay lock keeps a Pay running at the same time from completing it as well. */
function expireSession(string $id): array
{
    load($id) ?? throw BillingError::missing('checkout.session', $id);
    $lock = fopen(STORE . "/$id.pay.lock", 'c');
    flock($lock, LOCK_EX);
    try {
        $session = load($id);
        $session['status'] === 'open' || throw BillingError::of(400, null, "Only Checkout Sessions with a status of 'open' can be expired. This session has a status of '{$session['status']}'.");
        $session['status'] = 'expired';
        // Stored with the session before the answer, so a mock that stops before delivering can still resend it.
        $session['pending'] = sessionEvent('checkout.session.expired', $session);
        $session['webhook_ok'] = false;
        save($session);
        return $session;
    } finally {
        flock($lock, LOCK_UN);
    }
}

function editSubscription(array $sub, array $params): array
{
    $sub['status'] !== 'canceled' || throw BillingError::of(400, null, "A canceled subscription can only update its cancellation_details and metadata: {$sub['id']}.");
    $live = liveScheduleOf($sub);
    $events = [];
    $changed = false;

    if (array_key_exists('cancel_at_period_end', $params) || array_key_exists('cancel_at', $params)) {
        $live === null || throw BillingError::of(400, null, "The subscription is managed by the subscription schedule `{$live['id']}`, and updating any cancelation behavior directly is not allowed. Please update the schedule instead.");
    }
    if (array_key_exists('cancel_at_period_end', $params)) {
        $sub = withCancelAtPeriodEnd($sub, in_array($params['cancel_at_period_end'], ['true', '1', true], true));
        $changed = true;
    }
    if (array_key_exists('cancel_at', $params)) {
        $at = (string) $params['cancel_at'];
        ctype_digit($at) || $at === '' || throw BillingError::of(400, 'parameter_invalid_integer', 'Invalid integer', 'cancel_at');
        $sub['cancel_at'] = $at === '' ? null : (int) $at;
        $sub['canceled_at'] = $sub['cancel_at'] === null && !$sub['cancel_at_period_end'] ? null : ($sub['canceled_at'] ?? time());
        $changed = true;
    }
    if (isset($params['items'])) {
        $live === null || throw BillingError::of(400, null, "The subscription is managed by the subscription schedule `{$live['id']}`, and updating its items directly is not allowed. Please update the schedule instead.");
        $items = array_values((array) $params['items']);
        $item = $items[0] ?? [];
        count($items) === 1 && ($item['id'] ?? null) === $sub['item']['id']
            || throw BillingError::of(400, 'resource_missing', 'The mock changes the one item of a subscription: pass items[0][id] = ' . $sub['item']['id'] . '.', 'items[0][id]');
        $price = (string) ($item['price'] ?? $sub['item']['price']);
        isset(prices()[$price]) || throw BillingError::missing('price', $price, 'items[0][price]');
        prices()[$price]['currency'] === prices()[$sub['item']['price']]['currency']
            || throw BillingError::of(400, null, 'The price must be in the currency of the subscription.', 'items[0][price]');
        $quantity = (int) ($item['quantity'] ?? $sub['item']['quantity']);
        if ($price !== $sub['item']['price'] || $quantity !== $sub['item']['quantity']) {
            [$sub, $events] = changeItem($sub, $price, $quantity, (string) ($params['proration_behavior'] ?? 'create_prorations'),
                (string) ($params['payment_behavior'] ?? 'allow_incomplete'));
            $changed = true;
        }
    }

    if ($changed) {
        $events[] = event('customer.subscription.updated', publicSubscription($sub));
        saveSubscription($sub, $events);
    }
    return $sub;
}

/**
 * Moves the item to $price. With always_invoice the prorated difference for the rest of the period is invoiced and
 * charged at once; with pending_if_incomplete a declined charge leaves the old price and a pending update, which a
 * paid retry applies. Other proration behaviors change the price without an invoice (the mock keeps no invoice items).
 *
 * @return array{0: array, 1: list<array{type: string, body: string}>}
 */
function changeItem(array $sub, string $price, int $quantity, string $proration, string $payment): array
{
    if ($proration !== 'always_invoice') {
        $sub['item'] = ['price' => $price, 'quantity' => $quantity] + $sub['item'];
        return [$sub, []];
    }
    $now = clockOf($sub);
    $fraction = max(0.0, min(1.0, ($sub['period_end'] - $now) / max(1, $sub['period_end'] - $sub['period_start'])));
    $from = max($sub['period_start'], min($now, $sub['period_end']));
    $old = $sub['item'];
    // A change of interval resets the billing anchor, as at Stripe: the new price is charged in full for a new period.
    $period = prices()[$price]['interval'] === prices()[$old['price']]['interval'] ? null : ['start' => $from, 'end' => after($from, prices()[$price]['interval'], 1), 'anchor' => $from];
    $invoice = newInvoice($sub, 'subscription_update', [
        line($sub, $old['price'], $old['quantity'], -(int) round(unitOf($old['price']) * $old['quantity'] * $fraction), $from, $sub['period_end'], true),
        $period === null
            ? line($sub, $price, $quantity, (int) round(unitOf($price) * $quantity * $fraction), $from, $sub['period_end'], true)
            : line($sub, $price, $quantity, unitOf($price) * $quantity, $period['start'], $period['end'], false),
    ]);
    $paid = attempt($invoice, $sub['card'] === '4242');
    $sub['latest_invoice'] = $invoice['id'];
    if ($paid || $payment !== 'pending_if_incomplete') {
        $sub = withItem($sub, $price, $quantity, $period);
        $sub['status'] = $paid ? $sub['status'] : 'past_due';
    } else {
        $sub['pending_update'] = ['price' => $price, 'quantity' => $quantity, 'invoice' => $invoice['id'], 'expires_at' => $now + PENDING_UPDATE_SECONDS, 'period' => $period];
    }
    saveInvoice($invoice);
    return [$sub, [event($paid ? 'invoice.paid' : 'invoice.payment_failed', publicInvoice($invoice))]];
}

/** The item on $price; with $period (a changed interval) the subscription also moves to that period and anchor. */
function withItem(array $sub, string $price, int $quantity, ?array $period): array
{
    $sub['item'] = ['price' => $price, 'quantity' => $quantity] + $sub['item'];
    if ($period !== null) {
        $sub['period_start'] = $period['start'];
        $sub['period_end'] = $period['end'];
        $sub['anchor'] = $period['anchor'];
        $sub['cancel_at'] = $sub['cancel_at_period_end'] ? $period['end'] : $sub['cancel_at'];
    }
    return $sub;
}

function withCancelAtPeriodEnd(array $sub, bool $cancel): array
{
    $sub['cancel_at_period_end'] = $cancel;
    // Since API 2025-03-31 Stripe also sets cancel_at to the period end, and canceled_at to when it was asked.
    $sub['cancel_at'] = $cancel ? $sub['period_end'] : null;
    $sub['canceled_at'] = $cancel ? time() : null;
    return $sub;
}

function cancelNow(array $sub): array
{
    $sub['status'] !== 'canceled' || throw BillingError::of(400, null, "This subscription is already canceled: {$sub['id']}.");
    $sub = ended($sub);
    saveSubscription($sub, [event('customer.subscription.deleted', publicSubscription($sub))]);
    return $sub;
}

/** The subscription canceled now: its schedule canceled with it, a pending update dropped. */
function ended(array $sub): array
{
    if (($schedule = liveScheduleOf($sub)) !== null) {
        saveSchedule(['status' => 'canceled', 'canceled_at' => time(), 'current_phase' => null] + $schedule);
    }
    $sub['status'] = 'canceled';
    $sub['ended_at'] = time();
    $sub['canceled_at'] ??= time();
    $sub['pending_update'] = null;
    return $sub;
}

function createSchedule(array $params): array
{
    isset($params['from_subscription']) || throw BillingError::of(400, 'parameter_missing', 'The mock creates schedules from a subscription only: pass from_subscription.', 'from_subscription');
    $sub = subscription((string) $params['from_subscription'], 'from_subscription');
    $sub['status'] !== 'canceled' || throw BillingError::of(400, null, "You cannot create a schedule from a canceled subscription: {$sub['id']}.", 'from_subscription');
    liveScheduleOf($sub) === null || throw BillingError::of(400, null, "The subscription {$sub['id']} is already attached to the schedule {$sub['schedule']}.", 'from_subscription');
    $schedule = [
        'id' => 'sub_sched_local_' . bin2hex(random_bytes(12)),
        'subscription' => $sub['id'],
        'customer' => $sub['customer'],
        'status' => 'active',
        'end_behavior' => 'release',
        'phases' => [['start_date' => $sub['period_start'], 'end_date' => $sub['period_end'], 'items' => [$sub['item']['price'] => $sub['item']['quantity']],
            'currency' => currencyOf($sub), 'proration_behavior' => 'create_prorations']],
        'current_phase' => ['start_date' => $sub['period_start'], 'end_date' => $sub['period_end']],
        'created' => time(),
        'canceled_at' => null,
        'released_at' => null,
        'released_subscription' => null,
    ];
    saveSchedule($schedule);
    $sub['schedule'] = $schedule['id'];
    saveSubscription($sub, [event('customer.subscription.updated', publicSubscription($sub))]);
    return $schedule;
}

/** New phases: the first starts with the current phase; each later one where the previous ends, for an end_date or a duration. */
function updateSchedule(array $schedule, array $params): array
{
    in_array($schedule['status'], ['active', 'not_started'], true)
        || throw BillingError::of(400, null, "You cannot update a subscription schedule that is currently in the `{$schedule['status']}` status.");
    if (isset($params['phases'])) {
        $phases = [];
        $previous = null;
        foreach (array_values((array) $params['phases']) as $i => $p) {
            $start = isset($p['start_date']) ? (int) $p['start_date'] : $previous;
            $start !== null || throw BillingError::of(400, 'parameter_missing', 'The first phase needs a start_date.', "phases[$i][start_date]");
            $i > 0 || $start === $schedule['current_phase']['start_date']
                || throw BillingError::of(400, null, 'You can not modify the start date of the current phase.', 'phases[0][start_date]');
            $items = [];
            foreach (array_values((array) ($p['items'] ?? [])) as $j => $item) {
                $price = (string) ($item['price'] ?? '');
                isset(prices()[$price]) || throw BillingError::missing('price', $price, "phases[$i][items][$j][price]");
                $items[$price] = (int) ($item['quantity'] ?? 1);
            }
            $items !== [] || throw BillingError::of(400, 'parameter_missing', 'A phase needs items.', "phases[$i][items]");
            $end = isset($p['end_date']) ? (int) $p['end_date']
                : (isset($p['duration']['interval']) ? after($start, (string) $p['duration']['interval'], (int) ($p['duration']['interval_count'] ?? 1)) : after($start, prices()[array_key_first($items)]['interval'], 1));
            $end > $start || throw BillingError::of(400, null, 'A phase must end after it starts.', "phases[$i][end_date]");
            $phases[] = ['start_date' => $start, 'end_date' => $end, 'items' => $items, 'currency' => (string) ($p['currency'] ?? $schedule['phases'][0]['currency']),
                'proration_behavior' => (string) ($p['proration_behavior'] ?? $params['proration_behavior'] ?? 'create_prorations')];
            $previous = $end;
        }
        $schedule['phases'] = $phases;
    }
    $schedule['end_behavior'] = (string) ($params['end_behavior'] ?? $schedule['end_behavior']);
    saveSchedule($schedule);
    return $schedule;
}

/** The subscription keeps its current price and drops the later phases. */
function releaseSchedule(array $schedule): array
{
    in_array($schedule['status'], ['active', 'not_started'], true)
        || throw BillingError::of(400, null, "You cannot release a subscription schedule that is currently in the `{$schedule['status']}` status.");
    $schedule = ['status' => 'released', 'released_at' => time(), 'released_subscription' => $schedule['subscription'], 'current_phase' => null] + $schedule;
    saveSchedule($schedule);
    $sub = subscription($schedule['subscription']);
    $sub['schedule'] = null;
    saveSubscription($sub, [event('customer.subscription.updated', publicSubscription($sub))]);
    return $schedule;
}

// ---------------------------------------------------------------------------------- pay page

/**
 * /pay/{id} of a subscription session: Subscribe starts the subscription with its first invoice paid, by either test card;
 * 4000 0000 0000 0341 attaches, but its later charges are declined.
 */
function subscriptionCheckout(array $session, string $method): void
{
    $action = (string) ($_POST['action'] ?? 'pay');
    if ($method !== 'POST') {
        subscriptionPage($session);
        return;
    }
    if ($action === 'cancel') {
        redirect($session['cancel_url']);
    }
    if ($action === 'resend') {
        if ($session['subscription'] === null) {
            // An expired session's own event.
            $result = delivered($session) ? null : post($session, $session['pending']);
            subscriptionPage($session, $result);
            return;
        }
        $result = sendQueued($session['subscription']);
        subscriptionDelivered($session['subscription']) ? redirect($session['success_url']) : subscriptionPage(load($session['id']), $result);
        return;
    }
    if ($action !== 'pay' || $session['status'] !== 'open') {
        subscriptionPage($session);
        return;
    }
    // Two submits of one session (or a Pay and an expire): the first completes it, the second sees it done.
    $lock = fopen(STORE . "/{$session['id']}.pay.lock", 'c');
    flock($lock, LOCK_EX);
    $session = load($session['id']);
    if ($session['status'] === 'open') {
        $session = startSubscription($session, ($_POST['card'] ?? '') === '0341' ? '0341' : '4242');
    }
    flock($lock, LOCK_UN);
    if ($session['subscription'] === null) {
        subscriptionPage($session);
        return;
    }
    $result = sendQueued($session['subscription']);
    subscriptionDelivered($session['subscription']) ? redirect($session['success_url']) : subscriptionPage($session, $result);
}

/** The subscription of a paid session, active with its first invoice paid; its webhooks wait in its queue. */
function startSubscription(array $session, string $card = '4242'): array
{
    $now = time();
    $sub = [
        'id' => 'sub_local_' . bin2hex(random_bytes(12)),
        'customer' => $session['customer'] ?? 'cus_local_' . bin2hex(random_bytes(12)),
        'status' => 'active',
        'metadata' => $session['subscription_metadata'],
        'item' => ['id' => 'si_local_' . bin2hex(random_bytes(12)), 'price' => $session['price'], 'quantity' => $session['quantity']],
        'start_date' => $now,
        'period_start' => $now,
        'period_end' => after($now, prices()[$session['price']]['interval'], 1),
        'cancel_at_period_end' => false,
        'cancel_at' => null,
        'canceled_at' => null,
        'ended_at' => null,
        'schedule' => null,
        'pending_update' => null,
        'latest_invoice' => null,
        // The card on file: 4242 pays, 0341 declines; "fail" on the clock puts 0341 on file, "paid" 4242.
        'card' => $card,
        'session' => $session['id'],
        'created' => $now,
        'clock' => $now,
        'clock_at' => $now,
        '_seq' => hrtime(true),
        '_log' => [],
        '_pending' => [],
    ];
    $invoice = newInvoice($sub, 'subscription_create', [line($sub, $sub['item']['price'], $sub['item']['quantity'],
        unitOf($sub['item']['price']) * $sub['item']['quantity'], $sub['period_start'], $sub['period_end'], false)]);
    attempt($invoice, true);
    saveInvoice($invoice);
    $sub['latest_invoice'] = $invoice['id'];
    $session = ['status' => 'complete', 'payment_status' => 'paid', 'subscription' => $sub['id'], 'customer' => $sub['customer'],
        'invoice' => $invoice['id'], 'webhook_ok' => true, 'pending' => null] + $session;
    // Saved with its events queued, so a stop before delivery leaves a resend, not a silent subscription. A new
    // subscription needs no billing lock (taken under the pay lock, it could deadlock with an expire).
    saveSubscription($sub, [
        event('customer.subscription.created', publicSubscription($sub)),
        event('invoice.paid', publicInvoice($invoice)),
        event('checkout.session.completed', publicSession($session)),
    ]);
    save($session);
    return $session;
}

function subscriptionPage(array $session, ?array $result = null): void
{
    $h = 'h';
    $price = prices()[$session['price']];
    $amount = euros($session['amount_total'], $session['currency']) . ' / ' . $price['interval'];
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo head('Subscribe ' . $amount . ' - Stripe Checkout (local mock)')
        . '<main class="box"><div class="mock">Stripe Checkout &middot; local mock</div>'
        . '<p class="note">Subscribe to ' . $h($session['name']) . '</p><h1>' . $h($amount) . '</h1>';
    if ($session['status'] === 'open') {
        echo '<form method="post"><input type="hidden" name="action" value="pay"><p>Card</p>'
            . '<label class="field"><input type="radio" name="card" value="4242" id="card-4242" checked> 4242 4242 4242 4242</label>'
            . '<label class="field"><input type="radio" name="card" value="0341" id="card-0341"> 4000 0000 0000 0341 <span class="note">(attaches; its renewals are declined)</span></label>'
            . '<div class="field">12 / ' . ((int) date('y') + 2) . ' &nbsp; CVC 123</div><button id="pay">Subscribe</button></form>'
            . '<form method="post"><input type="hidden" name="action" value="cancel"><button class="secondary" id="cancel">Cancel and return to the site</button></form>';
    } elseif ($session['status'] === 'expired') {
        echo '<div class="status" id="expired">This Checkout Session has expired. Nothing was charged.</div>';
        if (!delivered($session)) {
            echo '<form method="post"><input type="hidden" name="action" value="resend"><button id="resend">Resend webhook</button></form>';
        }
    } elseif (!subscriptionDelivered((string) $session['subscription'])) {
        $sub = loadSubscription((string) $session['subscription']);
        $last = end($sub['_log']) ?: ['status' => 0];
        echo '<div class="status error" id="undelivered">The site has not confirmed the webhook ' . $h(json_decode($sub['_pending'][0]['body'], true)['type'] ?? '')
            . ' (last answer HTTP ' . $h($last['status']) . '). Stripe would retry it; send it again once the site is reachable.</div>'
            . '<form method="post"><input type="hidden" name="action" value="resend"><button id="resend">Resend webhook</button></form>';
    } else {
        echo '<div class="status">Subscribed.</div><p><a href="' . $h($session['success_url']) . '">Back to the site</a> &middot; <a href="/subscriptions#'
            . $h($session['subscription']) . '">The subscription on the mock</a></p>';
    }
    if ($result !== null) {
        echo '<p class="note">Webhook ' . $h($result['event']) . ' signed and posted to the site: HTTP ' . $h($result['status']) . '</p>';
    }
    echo '<p class="note">Nothing here is real: the mock keeps the subscription, and signs its webhooks with the stand\'s own test secret.</p></main></body></html>';
}

// ------------------------------------------------------------------------- the clock and its page

/** A button of the Subscriptions page, then the page again with what happened. */
function subscriptionAction(string $id, string $action): void
{
    $lock = billingLock();
    $sub = loadSubscription($id) ?? notFound();
    try {
        $note = match ($action) {
            'advance_paid', 'advance_fail' => advance($sub, $action === 'advance_paid'),
            'retry_paid', 'retry_fail' => retry($sub, $action === 'retry_paid'),
            'cancel_at_period_end', 'keep' => portalCancel($sub, $action === 'cancel_at_period_end'),
            'resend', 'replay' => '',
            default => 'Unknown action.',
        };
    } finally {
        flock($lock, LOCK_UN);
    }
    $result = $action === 'replay' ? replay($id) : sendQueued($id);
    subscriptionsPage($note, $id, $result);
}

/**
 * The clock moves to the period end. A subscription set to cancel ends; otherwise the next period starts (with the
 * price of the schedule phase that starts then) and its invoice is charged: paid, or declined as by the card
 * 4000 0000 0000 0341, which leaves it past_due with the invoice open.
 */
function advance(array $sub, bool $pays): string
{
    if ($sub['status'] !== 'active') {
        return "The subscription is {$sub['status']}: only an active one moves to its next period here. Settle an open invoice with Retry first.";
    }
    $events = [];
    $end = $sub['period_end'];
    $sub['clock'] = $end;
    $sub['clock_at'] = time();
    if ($sub['pending_update'] !== null) {
        $events[] = dropPendingUpdate($sub);
    }
    if ($sub['cancel_at_period_end'] || ($sub['cancel_at'] !== null && $sub['cancel_at'] <= $end)) {
        $sub = ended($sub);
        saveSubscription($sub, [...$events, event('customer.subscription.deleted', publicSubscription($sub))]);
        return 'The period ended and the subscription with it (it was set to cancel).';
    }

    if (($schedule = liveScheduleOf($sub)) !== null) {
        $phase = current(array_filter($schedule['phases'], static fn ($p) => $p['start_date'] <= $end && $end < $p['end_date']));
        if ($phase === false) {
            // Past its last phase: the schedule ends as its end_behavior says (release keeps the subscription).
            if ($schedule['end_behavior'] === 'cancel') {
                saveSchedule(['status' => 'completed', 'completed_at' => time(), 'current_phase' => null] + $schedule);
                $sub = ended($sub);
                saveSubscription($sub, [...$events, event('customer.subscription.deleted', publicSubscription($sub))]);
                return 'The schedule ended and the subscription with it (its end behavior is cancel).';
            }
            saveSchedule(['status' => 'released', 'released_at' => time(), 'released_subscription' => $sub['id'], 'current_phase' => null] + $schedule);
            $sub['schedule'] = null;
        } else {
            $price = array_key_first($phase['items']);
            $sub['item'] = ['price' => $price, 'quantity' => $phase['items'][$price]] + $sub['item'];
            saveSchedule(['current_phase' => ['start_date' => $phase['start_date'], 'end_date' => $phase['end_date']]] + $schedule);
        }
    }
    $sub['period_start'] = $end;
    $sub['period_end'] = nextEnd($sub, $end);
    if ($sub['cancel_at'] !== null && $sub['cancel_at'] < $sub['period_end']) {
        $sub['period_end'] = $sub['cancel_at'];
    }
    $invoice = newInvoice($sub, 'subscription_cycle', [line($sub, $sub['item']['price'], $sub['item']['quantity'],
        unitOf($sub['item']['price']) * $sub['item']['quantity'], $sub['period_start'], $sub['period_end'], false)]);
    $paid = attempt($invoice, $pays);
    saveInvoice($invoice);
    $sub['card'] = $pays ? '4242' : '0341';
    $sub['latest_invoice'] = $invoice['id'];
    $sub['status'] = $paid ? 'active' : 'past_due';
    saveSubscription($sub, [...$events, event('customer.subscription.updated', publicSubscription($sub)),
        event($paid ? 'invoice.paid' : 'invoice.payment_failed', publicInvoice($invoice))]);
    return $paid ? 'Renewed: the new period is paid.' : 'The renewal was declined: past_due, the invoice stays open.';
}

/** Its invoice was not paid in time: Stripe drops the update and voids the invoice. @return array{type: string, body: string} the event */
function dropPendingUpdate(array &$sub): array
{
    $stale = invoice($sub['pending_update']['invoice']);
    saveInvoice(['status' => 'void', 'voided_at' => time(), 'next_payment_attempt' => null] + $stale);
    // A voided invoice gives back the credit it used.
    if ($stale['total'] >= 0 && ($stale['ending_balance'] ?? 0) > ($stale['starting_balance'] ?? 0)) {
        moveBalance($stale['customer'], ($stale['starting_balance'] ?? 0) - $stale['ending_balance'], 'invoice_voided');
    }
    $sub['pending_update'] = null;
    return event('customer.subscription.pending_update_expired', publicSubscription($sub));
}

/**
 * Stripe tries the open invoices again, oldest first: "paid" as after the customer gave a working card (4242),
 * "fail" as the declining one. A paid update invoice applies its pending update; after BILLING_ATTEMPTS failed
 * attempts of a renewal Stripe gives up and cancels the subscription.
 */
function retry(array $sub, bool $pays): string
{
    $events = [];
    if ($sub['pending_update'] !== null && clockOf($sub) >= $sub['pending_update']['expires_at']) {
        $events[] = dropPendingUpdate($sub);
    }
    $open = array_values(array_filter(allOf('in_local_'), static fn ($i) => $i['subscription'] === $sub['id'] && $i['status'] === 'open'));
    usort($open, static fn ($a, $b) => $a['_seq'] <=> $b['_seq']);
    if ($open === [] || $sub['status'] === 'canceled') {
        $events === [] || saveSubscription($sub, $events);
        return 'No open invoice to retry.';
    }
    $sub['card'] = $pays ? '4242' : '0341';
    $gaveUp = false;
    foreach ($open as $invoice) {
        $paid = attempt($invoice, $pays);
        saveInvoice($invoice);
        $events[] = event($paid ? 'invoice.paid' : 'invoice.payment_failed', publicInvoice($invoice));
        if ($paid && ($sub['pending_update']['invoice'] ?? null) === $invoice['id']) {
            $sub = withItem($sub, $sub['pending_update']['price'], $sub['pending_update']['quantity'], $sub['pending_update']['period'] ?? null);
            $sub['pending_update'] = null;
            $events[] = event('customer.subscription.pending_update_applied', publicSubscription($sub));
        }
        $gaveUp = $gaveUp || (!$paid && $invoice['billing_reason'] !== 'subscription_update' && $invoice['attempt_count'] >= BILLING_ATTEMPTS);
    }
    if ($gaveUp) {
        $sub = ended($sub);
        saveSubscription($sub, [...$events, event('customer.subscription.deleted', publicSubscription($sub))]);
        return 'Declined again, the last attempt: Stripe gives up and cancels the subscription.';
    }
    $due = array_filter(allOf('in_local_'), static fn ($i) => $i['subscription'] === $sub['id'] && $i['status'] === 'open' && $i['billing_reason'] !== 'subscription_update');
    $status = $due === [] ? 'active' : 'past_due';
    if ($status !== $sub['status']) {
        $sub['status'] = $status;
        $events[] = event('customer.subscription.updated', publicSubscription($sub));
    }
    saveSubscription($sub, $events);
    return $pays ? 'Paid.' : 'Declined again.';
}

/** The customer cancels at the period end, or takes it back, as in Stripe's customer portal (a schedule is released first). */
function portalCancel(array $sub, bool $cancel): string
{
    if ($sub['status'] === 'canceled' || $sub['cancel_at_period_end'] === $cancel) {
        return 'Nothing to change.';
    }
    if ($cancel && ($schedule = liveScheduleOf($sub)) !== null) {
        saveSchedule(['status' => 'released', 'released_at' => time(), 'released_subscription' => $sub['id'], 'current_phase' => null] + $schedule);
        $sub['schedule'] = null;
    }
    $sub = withCancelAtPeriodEnd($sub, $cancel);
    saveSubscription($sub, [event('customer.subscription.updated', publicSubscription($sub))]);
    return $cancel ? 'Set to cancel at the period end.' : 'The cancellation is taken back.';
}

function subscriptionsPage(string $note = '', ?string $focus = null, ?array $result = null): void
{
    $h = 'h';
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $subs = allOf('sub_local_');
    usort($subs, static fn ($a, $b) => $b['_seq'] <=> $a['_seq']);
    echo head('Subscriptions - Stripe Billing (local mock)') . '<main class="box wide"><div class="mock">Stripe Billing &middot; local mock</div>'
        . '<h1>Subscriptions</h1><p class="note">The clock of each subscription moves only here: <strong>Advance period</strong> ends the period and bills the next one, '
        . 'as Stripe test clocks do. <a href="/">Refunds</a></p>';
    if ($note !== '') {
        echo '<div class="status" id="note">' . $h($note) . '</div>';
    }
    if ($result !== null) {
        echo '<p class="note">Webhook ' . $h($result['event']) . ' signed and posted to the site: HTTP ' . $h($result['status']) . '</p>';
    }
    if ($subs === []) {
        echo '<p class="note">No subscription yet. A reader subscribes from the pricing page of the site.</p>';
    }
    foreach ($subs as $sub) {
        echo subscriptionRow($sub, $sub['id'] === $focus);
    }
    echo '</main></body></html>';
}

function subscriptionRow(array $sub, bool $focus): string
{
    $h = 'h';
    $id = $h($sub['id']);
    $button = static fn (string $action, string $label, bool $secondary = false) => '<form method="post" action="/subscriptions/' . $id . '" class="inline">'
        . '<input type="hidden" name="action" value="' . $action . '"><button id="' . str_replace('_', '-', $action) . '-' . $id . '"'
        . ($secondary ? ' class="secondary"' : '') . '>' . $label . '</button></form>';
    $invoice = $sub['latest_invoice'] !== null ? loadInvoice($sub['latest_invoice']) : null;
    $html = '<div class="refund" id="' . $id . '"' . ($focus ? ' data-focus="1"' : '') . '><p><strong>' . $h(priceName($sub['item']['price']))
        . '</strong> ' . $h(euros(unitOf($sub['item']['price']) * $sub['item']['quantity'], currencyOf($sub)))
        . ' <span class="badge ' . $h($sub['status'] === 'active' ? 'succeeded' : 'pending') . '">' . $h($sub['status']) . '</span><br><code>' . $id . '</code>'
        . ' &middot; ' . $h(day($sub['period_start'])) . ' &rarr; ' . $h(day($sub['period_end']))
        . ' &middot; card ' . ($sub['card'] === '4242' ? '4242 4242 4242 4242' : '4000 0000 0000 0341 (declines)') . '</p>';
    $facts = [];
    if ($sub['cancel_at_period_end']) {
        $facts[] = 'Cancels at the period end.';
    }
    if (($schedule = liveScheduleOf($sub)) !== null) {
        foreach ($schedule['phases'] as $phase) {
            if ($phase['start_date'] >= $sub['period_end']) {
                $facts[] = 'Scheduled: ' . priceName((string) array_key_first($phase['items'])) . ' from ' . day($phase['start_date']) . '.';
            }
        }
    }
    if ($sub['pending_update'] !== null) {
        $facts[] = 'Pending update to ' . priceName($sub['pending_update']['price']) . ', waits for invoice ' . $sub['pending_update']['invoice'] . '.';
    }
    if ($invoice !== null) {
        $facts[] = 'Latest invoice ' . $invoice['id'] . ' (' . $invoice['billing_reason'] . '): ' . euros($invoice['amount_due'], $invoice['currency']) . ', '
            . $invoice['status'] . ($invoice['attempt_count'] > 1 ? ", {$invoice['attempt_count']} attempts" : '') . '.';
    }
    foreach ($facts as $fact) {
        $html .= '<p class="note">' . $h($fact) . '</p>';
    }
    if ($sub['_pending'] !== []) {
        $last = end($sub['_log']) ?: ['status' => 0];
        $html .= '<div class="status error">The site has not confirmed ' . $h(json_decode($sub['_pending'][0]['body'], true)['type'] ?? '')
            . ' (last answer HTTP ' . $h($last['status']) . '); ' . count($sub['_pending']) . ' webhook(s) wait.</div>' . $button('resend', 'Resend webhook');
    } elseif ($sub['status'] !== 'canceled') {
        $html .= $sub['status'] === 'active' ? $button('advance_paid', 'Advance period: paid') . $button('advance_fail', 'Advance period: fail', true) : '';
        $html .= $invoice !== null && ($invoice['status'] === 'open' || $sub['status'] === 'past_due')
            ? $button('retry_paid', 'Retry: paid') . $button('retry_fail', 'Retry: fail', true) : '';
        $html .= $sub['cancel_at_period_end'] ? $button('keep', 'Don\'t cancel', true) : $button('cancel_at_period_end', 'Cancel at period end', true);
    }
    if ($sub['_pending'] === [] && $sub['_log'] !== []) {
        $html .= $button('replay', 'Resend the last webhook (a duplicate)', true);
    }
    $log = array_slice($sub['_log'], -4);
    if ($log !== []) {
        $html .= '<p class="note">' . implode('<br>', array_map(static fn ($r) => $h($r['event']) . ' &rarr; HTTP ' . $h($r['status']), $log)) . '</p>';
    }
    return $html . '</div>';
}

/** The stored subscription with its public form and its invoices, for scripts (bin/demo.sh, the seed). */
function subscriptionJson(string $id): void
{
    $sub = loadSubscription($id) ?? notFound();
    $invoices = array_values(array_filter(allOf('in_local_'), static fn ($i) => $i['subscription'] === $id));
    usort($invoices, static fn ($a, $b) => $a['_seq'] <=> $b['_seq']);
    header('Content-Type: application/json');
    echo json_encode(['subscription' => publicSubscription($sub, ['schedule']), 'card' => $sub['card'], 'log' => $sub['_log'],
        'undelivered' => count($sub['_pending']), 'invoices' => array_map(static fn ($i) => publicInvoice($i, true), $invoices)], JSON_UNESCAPED_SLASHES);
}

// -------------------------------------------------------------------------------------- webhooks

/**
 * Posts the waiting webhooks of a subscription in order, one delivery at a time per subscription; the first one the
 * site does not take stops the rest until the next flush. The stored state is never locked during a delivery: the
 * site reads the subscription back while it handles one.
 *
 * @return array{event: string, status: int, response: string, body: string}|null the last answer
 */
function sendQueued(string $id): ?array
{
    $hooks = fopen(STORE . "/$id.hooks.lock", 'c');
    flock($hooks, LOCK_EX);
    $last = null;
    while (($sub = loadSubscription($id)) !== null && $sub['_pending'] !== []) {
        $event = $sub['_pending'][0];
        $last = deliver($event);
        $result = $last;
        changeStored($id, static fn (array $s) => ['_log' => [...$s['_log'], $result],
            '_pending' => $result['status'] === 200 ? array_slice($s['_pending'], 1) : $s['_pending']] + $s);
        if ($result['status'] !== 200) {
            break;
        }
    }
    flock($hooks, LOCK_UN);
    return $last;
}

/** The last delivered webhook once more, the same event id (Stripe does this when an answer is lost). */
function replay(string $id): ?array
{
    $sub = loadSubscription($id);
    $last = $sub === null || $sub['_pending'] !== [] ? null : end($sub['_log']);
    if (!is_array($last)) {
        return null;
    }
    $result = deliver(['type' => $last['event'], 'body' => $last['body']]);
    changeStored($id, static fn (array $s) => ['_log' => [...$s['_log'], $result]] + $s);
    return $result;
}

function subscriptionDelivered(string $id): bool
{
    return (loadSubscription($id)['_pending'] ?? []) === [];
}

// --------------------------------------------------------------------------------- objects

function publicPrice(string $id): array
{
    $p = prices()[$id];
    return ['id' => $id, 'object' => 'price', 'active' => true, 'billing_scheme' => 'per_unit', 'created' => 1765152000, 'currency' => $p['currency'],
        'custom_unit_amount' => null, 'livemode' => false, 'lookup_key' => $p['lookup_key'], 'metadata' => (object) [], 'nickname' => priceName($id),
        'product' => $p['product'], 'recurring' => ['interval' => $p['interval'], 'interval_count' => 1, 'meter' => null, 'usage_type' => 'licensed'],
        'tax_behavior' => 'inclusive', 'tiers_mode' => null, 'transform_quantity' => null, 'type' => 'recurring', 'unit_amount' => $p['unit_amount'],
        'unit_amount_decimal' => (string) $p['unit_amount']];
}

/** @param list<string> $expand schedule, latest_invoice */
function publicSubscription(array $sub, array $expand = []): array
{
    $item = ['id' => $sub['item']['id'], 'object' => 'subscription_item', 'billing_thresholds' => null, 'created' => $sub['created'],
        'current_period_end' => $sub['period_end'], 'current_period_start' => $sub['period_start'], 'discounts' => [], 'metadata' => (object) [],
        'plan' => null, 'price' => publicPrice($sub['item']['price']), 'quantity' => $sub['item']['quantity'], 'subscription' => $sub['id'], 'tax_rates' => []];
    $pending = $sub['pending_update'];
    return [
        'id' => $sub['id'],
        'object' => 'subscription',
        'application' => null,
        'billing_cycle_anchor' => $sub['anchor'] ?? $sub['start_date'],
        'cancel_at' => $sub['cancel_at'],
        'cancel_at_period_end' => $sub['cancel_at_period_end'],
        'canceled_at' => $sub['canceled_at'],
        'collection_method' => 'charge_automatically',
        'created' => $sub['created'],
        'currency' => currencyOf($sub),
        'customer' => $sub['customer'],
        'default_payment_method' => null,
        'description' => null,
        'discounts' => [],
        'ended_at' => $sub['ended_at'],
        'items' => ['object' => 'list', 'data' => [$item], 'has_more' => false, 'total_count' => 1, 'url' => '/v1/subscription_items?subscription=' . $sub['id']],
        'latest_invoice' => in_array('latest_invoice', $expand, true) && $sub['latest_invoice'] !== null ? publicInvoice(invoice($sub['latest_invoice'])) : $sub['latest_invoice'],
        'livemode' => false,
        'metadata' => (object) $sub['metadata'],
        'pending_update' => $pending === null ? null : ['billing_cycle_anchor' => null, 'expires_at' => $pending['expires_at'],
            'subscription_items' => [['id' => $sub['item']['id'], 'object' => 'subscription_item', 'price' => publicPrice($pending['price']), 'quantity' => $pending['quantity']]],
            'trial_end' => null, 'trial_from_plan' => null],
        'schedule' => in_array('schedule', $expand, true) && $sub['schedule'] !== null ? publicSchedule(schedule($sub['schedule'])) : $sub['schedule'],
        'start_date' => $sub['start_date'],
        'status' => $sub['status'],
        'trial_end' => null,
        'trial_start' => null,
    ];
}

function publicSchedule(array $s): array
{
    return [
        'id' => $s['id'],
        'object' => 'subscription_schedule',
        'canceled_at' => $s['canceled_at'],
        'completed_at' => null,
        'created' => $s['created'],
        'current_phase' => $s['current_phase'],
        'customer' => $s['customer'],
        'default_settings' => ['billing_cycle_anchor' => 'automatic', 'collection_method' => 'charge_automatically', 'description' => null, 'invoice_settings' => ['issuer' => ['type' => 'self']]],
        'end_behavior' => $s['end_behavior'],
        'livemode' => false,
        'metadata' => (object) [],
        // As Stripe returns them: the settings a phase does not set are null or empty.
        'phases' => array_map(static fn (array $p) => ['add_invoice_items' => [], 'application_fee_percent' => null, 'automatic_tax' => ['enabled' => false, 'liability' => null],
            'billing_cycle_anchor' => null, 'billing_thresholds' => null, 'collection_method' => null, 'currency' => $p['currency'], 'default_payment_method' => null,
            'default_tax_rates' => [], 'description' => null, 'discounts' => [], 'end_date' => $p['end_date'], 'invoice_settings' => null,
            'items' => array_map(static fn ($price) => ['billing_thresholds' => null, 'discounts' => [], 'metadata' => (object) [], 'plan' => $price, 'price' => $price,
                'quantity' => $p['items'][$price], 'tax_rates' => []], array_keys($p['items'])),
            'metadata' => (object) [], 'on_behalf_of' => null, 'proration_behavior' => $p['proration_behavior'], 'start_date' => $p['start_date'],
            'transfer_data' => null, 'trial_end' => null], $s['phases']),
        'released_at' => $s['released_at'],
        'released_subscription' => $s['released_subscription'],
        'status' => $s['status'],
        'subscription' => $s['subscription'],
    ];
}

/** An invoice as Stripe sends it in events: without `payments`, which it includes only on request (expand[]=payments). */
function publicInvoice(array $i, bool $withPayments = false): array
{
    $paid = $i['status'] === 'paid';
    $invoice = [
        'id' => $i['id'],
        'object' => 'invoice',
        'account_country' => 'SK',
        'amount_due' => $i['amount_due'],
        'starting_balance' => $i['starting_balance'] ?? 0,
        'ending_balance' => $i['ending_balance'] ?? 0,
        'amount_paid' => $i['amount_paid'],
        'amount_remaining' => $paid || $i['status'] === 'void' ? 0 : $i['amount_due'],
        'attempt_count' => $i['attempt_count'],
        'attempted' => $i['attempt_count'] > 0,
        'auto_advance' => $i['status'] === 'open',
        'billing_reason' => $i['billing_reason'],
        'collection_method' => 'charge_automatically',
        'created' => $i['created'],
        'currency' => $i['currency'],
        'customer' => $i['customer'],
        'description' => null,
        'lines' => ['object' => 'list', 'data' => array_map(static fn (array $l) => [
            'id' => $l['id'], 'object' => 'line_item', 'amount' => $l['amount'], 'currency' => $i['currency'], 'description' => $l['description'],
            'invoice' => $i['id'], 'livemode' => false, 'metadata' => (object) [],
            'parent' => ['invoice_item_details' => null, 'subscription_item_details' => ['invoice_item' => null, 'proration' => $l['proration'],
                'proration_details' => ['credited_items' => null], 'subscription' => $i['subscription'], 'subscription_item' => $l['subscription_item']],
                'type' => 'subscription_item_details'],
            'period' => ['end' => $l['end'], 'start' => $l['start']],
            'pricing' => ['price_details' => ['price' => $l['price'], 'product' => prices()[$l['price']]['product']], 'type' => 'price_details',
                'unit_amount_decimal' => (string) unitOf($l['price'])],
            'quantity' => $l['quantity'],
        ], $i['lines']), 'has_more' => false, 'total_count' => count($i['lines']), 'url' => "/v1/invoices/{$i['id']}/lines"],
        'livemode' => false,
        'metadata' => (object) [],
        'next_payment_attempt' => $i['next_payment_attempt'],
        'number' => null,
        'parent' => ['quote_details' => null, 'subscription_details' => ['metadata' => (object) $i['subscription_metadata'], 'subscription' => $i['subscription']],
            'type' => 'subscription_details'],
        'period_end' => $i['period_end'],
        'period_start' => $i['period_start'],
        'status' => $i['status'],
        'status_transitions' => ['finalized_at' => $i['created'], 'marked_uncollectible_at' => null, 'paid_at' => $i['paid_at'], 'voided_at' => $i['voided_at'] ?? null],
        'subtotal' => $i['total'],
        'total' => $i['total'],
    ];
    if ($withPayments) {
        $invoice['payments'] = ['object' => 'list', 'data' => array_map(static fn ($p) => publicInvoicePayment($p, $i, false), $i['payments']), 'has_more' => false,
            'url' => '/v1/invoice_payments'];
    }
    return $invoice;
}

function publicInvoicePayment(array $p, array $invoice, bool $withInvoice): array
{
    $paid = $p['status'] === 'paid';
    return ['id' => $p['id'], 'object' => 'invoice_payment', 'amount_paid' => $paid ? $p['amount'] : null, 'amount_requested' => $p['amount'],
        'created' => $p['created'], 'currency' => $invoice['currency'], 'invoice' => $withInvoice ? publicInvoice($invoice) : $invoice['id'], 'is_default' => true,
        'livemode' => false, 'payment' => ['payment_intent' => $p['intent'], 'type' => 'payment_intent'], 'status' => $p['status'],
        'status_transitions' => ['canceled_at' => null, 'paid_at' => $paid ? $p['paid_at'] : null]];
}

function publicSession(array $s): array
{
    $open = $s['status'] === 'open';
    return ['id' => $s['id'], 'object' => 'checkout.session', 'allowed_payment_method_types' => $s['allowed_payment_method_types'],
        'amount_subtotal' => $s['amount_total'], 'amount_total' => $s['amount_total'], 'cancel_url' => $s['cancel_url'],
        'client_reference_id' => $s['client_reference_id'], 'created' => $s['created'] ?? time(), 'currency' => $s['currency'], 'customer' => $s['customer'] ?? null,
        'expires_at' => $s['expires_at'] ?? time() + 86400, 'invoice' => $s['invoice'] ?? null, 'livemode' => false, 'metadata' => (object) $s['metadata'],
        'mode' => $s['mode'] ?? 'payment', 'payment_intent' => $s['payment_intent'] ?? null, 'payment_status' => $s['payment_status'], 'status' => $s['status'],
        'subscription' => $s['subscription'] ?? null, 'success_url' => $s['success_url'], 'url' => $open ? $s['url'] : null];
}

// ------------------------------------------------------------------------------------- invoices

/** @param list<array> $lines */
function newInvoice(array $sub, string $reason, array $lines): array
{
    $total = array_sum(array_column($lines, 'amount'));
    [$start, $end, $due] = useBalance($sub['customer'], $total);
    return ['id' => 'in_local_' . bin2hex(random_bytes(12)), 'subscription' => $sub['id'], 'customer' => $sub['customer'],
        'subscription_metadata' => $sub['metadata'], 'billing_reason' => $reason, 'currency' => currencyOf($sub), 'lines' => $lines,
        'total' => $total, 'amount_due' => $due, 'starting_balance' => $start, 'ending_balance' => $end, 'amount_paid' => 0, 'attempt_count' => 0, 'status' => 'open',
        'next_payment_attempt' => null, 'paid_at' => null, 'voided_at' => null, 'created' => time(),
        'period_start' => min(array_column($lines, 'start')), 'period_end' => max(array_column($lines, 'end')),
        'intent' => null, 'payments' => [], '_seq' => hrtime(true)];
}

/**
 * A credit larger than the charge goes to the customer balance (negative) at Stripe, and later invoices use it up
 * before anything is charged. @return array{0: int, 1: int, 2: int} starting balance, ending balance, amount due
 */
function useBalance(string $customer, int $total): array
{
    $start = moveBalance($customer, 0, '');
    $change = $total < 0 ? $total : min($total, max(0, -$start));
    if ($change !== 0) {
        moveBalance($customer, $change, $total < 0 ? 'adjustment' : 'applied_to_invoice');
    }
    return [$start, $start + $change, $total < 0 ? 0 : $total - $change];
}

/** Adds $amount to the customer balance as one balance transaction (none for 0). @return int the balance before */
function moveBalance(string $customer, int $amount, string $type): int
{
    $file = STORE . '/cbal_' . md5($customer) . '.json';
    $record = is_file($file) ? json_decode((string) file_get_contents($file), true) : ['customer' => $customer, 'balance' => 0, 'transactions' => []];
    $before = $record['balance'];
    if ($amount !== 0) {
        $record['balance'] = $before + $amount;
        $record['transactions'][] = ['id' => 'cbtxn_local_' . bin2hex(random_bytes(12)), 'object' => 'customer_balance_transaction', 'amount' => $amount,
            'ending_balance' => $record['balance'], 'type' => $type, 'created' => time()];
        writeJson($file, $record);
    }
    return $before;
}

function line(array $sub, string $price, int $quantity, int $amount, int $start, int $end, bool $proration): array
{
    $label = priceName($price);
    return ['id' => 'il_local_' . bin2hex(random_bytes(12)), 'amount' => $amount, 'price' => $price, 'quantity' => $quantity,
        'start' => $start, 'end' => $end, 'proration' => $proration, 'subscription_item' => $sub['item']['id'],
        'description' => $proration ? ($amount < 0 ? "Unused time on $label" : "Remaining time on $label") : "$quantity × $label"];
}

/**
 * Charges an open invoice once. The invoice's one PaymentIntent is attempted again on every retry; a paid one
 * becomes its paid invoice payment. Nothing is charged for an invoice with nothing due.
 */
function attempt(array &$invoice, bool $pays): bool
{
    $invoice['attempt_count']++;
    if ($invoice['amount_due'] === 0 || $pays) {
        $invoice['status'] = 'paid';
        $invoice['amount_paid'] = $invoice['amount_due'];
        $invoice['paid_at'] = time();
        $invoice['next_payment_attempt'] = null;
    } else {
        $invoice['next_payment_attempt'] = $invoice['attempt_count'] < BILLING_ATTEMPTS ? time() + RETRY_DAYS * 86400 : null;
    }
    if ($invoice['amount_due'] > 0) {
        $invoice['intent'] ??= 'pi_local_' . bin2hex(random_bytes(12));
        $payment = ['id' => $invoice['payments'][0]['id'] ?? 'inpay_local_' . bin2hex(random_bytes(12)), 'intent' => $invoice['intent'],
            'amount' => $invoice['amount_due'], 'status' => $invoice['status'] === 'paid' ? 'paid' : 'open', 'created' => $invoice['payments'][0]['created'] ?? time(),
            'paid_at' => $invoice['paid_at'], '_seq' => $invoice['payments'][0]['_seq'] ?? hrtime(true)];
        $invoice['payments'] = [$payment];
    }
    return $invoice['status'] === 'paid';
}

function invoiceByIntent(string $intent): ?array
{
    foreach (allOf('in_local_') as $invoice) {
        if ($invoice['intent'] === $intent) {
            return $invoice;
        }
    }
    return null;
}

// ------------------------------------------------------------------------------------- storage

function subscription(string $id, string $param = 'id'): array
{
    return loadSubscription($id) ?? throw BillingError::missing('subscription', $id, $param);
}

function schedule(string $id): array
{
    return loadRecord('sub_sched_local_', $id) ?? throw BillingError::missing('subscription_schedule', $id);
}

function invoice(string $id): array
{
    return loadInvoice($id) ?? throw BillingError::missing('invoice', $id);
}

function loadSubscription(string $id): ?array
{
    return loadRecord('sub_local_', $id);
}

function loadInvoice(string $id): ?array
{
    return loadRecord('in_local_', $id);
}

function loadRecord(string $prefix, string $id): ?array
{
    $file = STORE . "/$id.json";
    return str_starts_with($id, $prefix) && preg_match('~^[a-z_]+[a-f0-9]+$~', $id) && is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
}

/** @return list<array> the stored records whose ids start with $prefix */
function allOf(string $prefix): array
{
    return array_values(array_filter(array_map(static fn ($f) => json_decode((string) file_get_contents($f), true), glob(STORE . "/$prefix*.json") ?: []), 'is_array'));
}

/**
 * Saves a subscription with $events queued behind the ones still waiting; the caller holds the billing lock.
 *
 * @param list<array{type: string, body: string}> $events
 */
function saveSubscription(array $sub, array $events = []): void
{
    $stored = loadSubscription($sub['id']);
    // The queue and log as they are now: a flush may have moved them since $sub was read.
    $sub['_pending'] = [...($stored['_pending'] ?? $sub['_pending']), ...$events];
    $sub['_log'] = $stored['_log'] ?? $sub['_log'];
    writeJson(STORE . "/{$sub['id']}.json", $sub);
}

/** Read, change and write one subscription under the billing lock (a flush and a button may overlap). */
function changeStored(string $id, callable $change): void
{
    $lock = billingLock();
    writeJson(STORE . "/$id.json", $change(loadSubscription($id)));
    flock($lock, LOCK_UN);
}

function saveInvoice(array $invoice): void
{
    writeJson(STORE . "/{$invoice['id']}.json", $invoice);
}

function saveSchedule(array $schedule): void
{
    writeJson(STORE . "/{$schedule['id']}.json", $schedule);
}

/** Written whole and renamed into place: the site reads a subscription back while the mock delivers its webhooks. */
function writeJson(string $file, array $data): void
{
    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    rename($tmp, $file);
}

function liveScheduleOf(array $sub): ?array
{
    $schedule = $sub['schedule'] !== null ? loadRecord('sub_sched_local_', $sub['schedule']) : null;
    return $schedule !== null && in_array($schedule['status'], ['active', 'not_started'], true) ? $schedule : null;
}

// ---------------------------------------------------------------------------------------- helpers

/** The stand's prices: id => lookup_key, product, name, unit_amount (minor units, VAT included), currency, interval. */
function prices(): array
{
    static $prices = null;
    return $prices ??= json_decode((string) file_get_contents(getenv('PRICES_FILE') ?: __DIR__ . '/prices.json'), true, 8, JSON_THROW_ON_ERROR);
}

function priceName(string $price): string
{
    $p = prices()[$price];
    return $p['name'] . ' ' . ($p['interval'] === 'year' ? 'yearly' : 'monthly');
}

function unitOf(string $price): int
{
    return prices()[$price]['unit_amount'];
}

function currencyOf(array $sub): string
{
    return prices()[$sub['item']['price']]['currency'];
}

/** The subscription's clock: where Advance period last put it, running on with the wall clock since. */
function clockOf(array $sub): int
{
    return $sub['clock'] + max(0, time() - $sub['clock_at']);
}

/** $at plus $count intervals; months and years keep the day of $anchor (default: of $at), cut to the last day of a shorter month. */
function after(int $at, string $interval, int $count, ?int $anchor = null): int
{
    in_array($interval, ['day', 'week', 'month', 'year'], true) || throw BillingError::of(400, 'parameter_invalid', "Invalid interval: $interval");
    $date = new DateTimeImmutable("@$at");
    if ($interval === 'month' || $interval === 'year') {
        $months = $count * ($interval === 'year' ? 12 : 1);
        $first = $date->modify('first day of this month')->modify("+$months month");
        $day = min((int) (new DateTimeImmutable('@' . ($anchor ?? $at)))->format('j'), (int) $first->format('t'));
        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), $day)->getTimestamp();
    }
    return $date->modify("+$count $interval")->getTimestamp();
}

/** The next period end of a subscription, keeping its billing anchor. */
function nextEnd(array $sub, int $from): int
{
    return after($from, prices()[$sub['item']['price']]['interval'], 1, $sub['anchor'] ?? $sub['start_date']);
}

function day(int $at): string
{
    return gmdate('Y-m-d H:i', $at) . ' UTC';
}
