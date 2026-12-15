<?php
/**
 * Stripe Billing in the Checkout mock, in the shapes aFinaStripe (F09) reads: the prices, a subscription Checkout
 * paid on the pay page, an upgrade with its prorated invoice, a downgrade through a schedule, the clock of the
 * Subscriptions page (renewal paid or declined, retries, cancel at the period end), cancel now, expiry, the webhook
 * queue of a subscription, a refund of an invoice payment and stripe-mock's check of the parameters.
 *
 *   php docker/stripe-checkout/tests/billing-test.php      (PHP 8.3+ with curl; no Docker)
 */

declare(strict_types=1);

require __DIR__ . '/harness.php';

/** A subscription Checkout Session as aFinaStripe opens it. */
function openCheckout(string $price, string $local, ?string $key = null): array
{
    return api('POST', '/v1/checkout/sessions', ['mode' => 'subscription', 'allowed_payment_method_types' => ['card'],
        'line_items' => [['price' => $price, 'quantity' => 1]], 'success_url' => 'http://site.test/account/?subscribed=1', 'cancel_url' => 'http://site.test/pricing/',
        'metadata' => ['afina_local_ref' => $local, 'afina_operation' => 'op-' . $local],
        'subscription_data' => ['metadata' => ['plan' => 'silver', 'afina_local_ref' => $local, 'afina_operation' => 'op-' . $local]]], $key);
}

/** @return array{0: string, 1: string} the session and the subscription paid on the pay page */
function subscribe(string $price, string $local): array
{
    [, $session] = openCheckout($price, $local);
    request('POST', "/pay/{$session['id']}", ['action' => 'pay']);
    return [$session['id'], (string) stored($session['id'])['subscription']];
}

/** @return array{0: int, 1: array, 2: array<string, string>} */
function sub(string $id, array $expand = []): array
{
    return api('GET', "/v1/subscriptions/$id" . ($expand !== [] ? '?' . http_build_query(['expand' => $expand]) : ''));
}

/** A button of the Subscriptions page. @return string the page */
function press(string $sub, string $action): string
{
    return request('POST', "/subscriptions/$sub", ['action' => $action])[2];
}

/** @return list<string> */
function types(array $hooks): array
{
    return array_column($hooks, 'type');
}

/** The one charged line of an invoice event: price, amount, period. */
function charged(array $invoice): array
{
    return array_values(array_filter($invoice['lines']['data'], static fn ($l) => $l['amount'] > 0))[0] ?? [];
}

echo "Prices:\n";
[$status, $price] = api('GET', '/v1/prices/price_gold_monthly');
check($status === 200 && $price['object'] === 'price' && $price['active'] === true && $price['type'] === 'recurring' && $price['currency'] === 'eur'
    && $price['unit_amount'] === 1490 && $price['recurring']['interval'] === 'month' && $price['lookup_key'] === 'gold-monthly', 'price_gold_monthly: 14.90 EUR a month, recurring');
[$status, $error] = api('GET', '/v1/prices/price_unknown');
check($status === 404 && ($error['error']['code'] ?? '') === 'resource_missing', 'an unknown price: 404 resource_missing');
[$status, $list] = api('GET', '/v1/prices?' . http_build_query(['lookup_keys' => ['silver-yearly']]));
check($status === 200 && array_column($list['data'], 'id') === ['price_silver_yearly'] && $list['data'][0]['unit_amount'] === 6900, 'lookup_keys finds silver-yearly (69.00)');
[$status] = api('GET', '/v1/prices/price_gold_monthly', auth: false);
check($status === 401, "no test key: HTTP $status");

echo "Checkout mode=subscription:\n";
[$status, $session] = openCheckout('price_silver_monthly', 'L1', 'co-1');
check($status === 200 && str_starts_with($session['id'], 'cs_test_local_') && $session['mode'] === 'subscription' && $session['status'] === 'open'
    && str_ends_with((string) $session['url'], "/pay/{$session['id']}") && $session['livemode'] === false && $session['expires_at'] > time()
    && $session['amount_total'] === 690 && $session['metadata']['afina_local_ref'] === 'L1', 'an open session for 6.90 EUR with its pay page and expiry');
[, $again] = openCheckout('price_silver_monthly', 'L1', 'co-1');
check($again['id'] === $session['id'], 'the same Idempotency-Key: the same session');
[$status, $read] = api('GET', "/v1/checkout/sessions/{$session['id']}");
check($status === 200 && $read['mode'] === 'subscription' && $read['status'] === 'open' && $read['subscription'] === null, 'GET reads it back open');
[$status, $error] = openCheckout('price_unknown', 'L0');
check($status === 404 && ($error['error']['param'] ?? '') === 'line_items[0][price]', 'an unknown price is refused');
[, , $page] = request('GET', "/pay/{$session['id']}");
check(str_contains($page, '6.90 EUR / month') && str_contains($page, 'id="pay"'), 'the pay page: 6.90 EUR / month and Subscribe');

[$status, $location] = request('POST', "/pay/{$session['id']}", ['action' => 'pay']);
$hooks = hooks();
check($status === 303 && $location === 'http://site.test/account/?subscribed=1', 'Subscribe returns to the success URL once the site took the webhooks');
check(types($hooks) === ['customer.subscription.created', 'invoice.paid', 'checkout.session.completed'], 'webhooks: ' . implode(', ', types($hooks)));
$subId = (string) stored($session['id'])['subscription'];
$created = $hooks[0]['data']['object'];
check(str_starts_with($subId, 'sub_local_') && $created['id'] === $subId && $created['status'] === 'active' && $created['metadata']['afina_local_ref'] === 'L1',
    'customer.subscription.created: active, with the metadata of subscription_data');
$paid = $hooks[1]['data']['object'];
check($paid['status'] === 'paid' && $paid['amount_paid'] === 690 && $paid['billing_reason'] === 'subscription_create' && $paid['attempt_count'] === 1
    && $paid['parent']['subscription_details']['subscription'] === $subId && $paid['parent']['subscription_details']['metadata']['afina_local_ref'] === 'L1'
    && $paid['lines']['has_more'] === false && !isset($paid['payments']) && is_int($paid['status_transitions']['paid_at']) && $paid['status_transitions']['paid_at'] <= time(),
    'invoice.paid: 6.90 paid now, linked to the subscription and its metadata, no payments list (as in Stripe events)');
check(charged($paid)['pricing']['price_details']['price'] === 'price_silver_monthly' && charged($paid)['parent']['subscription_item_details']['proration'] === false,
    'its line bills price_silver_monthly');
$completed = $hooks[2]['data']['object'];
check($completed['mode'] === 'subscription' && $completed['subscription'] === $subId && $completed['status'] === 'complete', 'checkout.session.completed names the subscription');

[$status, $sub, $headers] = sub($subId, ['schedule']);
$item = $sub['items']['data'][0] ?? [];
check($status === 200 && $sub['object'] === 'subscription' && $sub['livemode'] === false && count($sub['items']['data']) === 1 && $sub['items']['has_more'] === false
    && $item['price']['id'] === 'price_silver_monthly' && $item['price']['currency'] === 'eur' && $item['quantity'] === 1 && is_string($item['id'])
    && $item['current_period_start'] <= time() && $item['current_period_end'] > time() + 27 * 86400 && $sub['cancel_at_period_end'] === false
    && array_key_exists('pending_update', $sub) && $sub['pending_update'] === null && $sub['schedule'] === null && $sub['latest_invoice'] === $paid['id'],
    'GET /v1/subscriptions/{id}: one item with its price and the period on it, as API basil and later');
check(isset($headers['date']) && abs(strtotime($headers['date']) - time()) <= 2, 'the answer carries Stripe\'s clock: Date ' . ($headers['date'] ?? '-'));

[$status, $payments] = api('GET', '/v1/invoice_payments?' . http_build_query(['invoice' => $paid['id'], 'status' => 'paid', 'limit' => 100]));
$payment = $payments['data'][0] ?? [];
check($status === 200 && count($payments['data']) === 1 && $payments['has_more'] === false && $payment['payment']['type'] === 'payment_intent'
    && str_starts_with((string) $payment['payment']['payment_intent'], 'pi_local_') && $payment['amount_paid'] === 690 && $payment['currency'] === 'eur' && $payment['status'] === 'paid',
    'invoice_payments by invoice and status: the one paid PaymentIntent, 6.90 EUR');
$intent = $payment['payment']['payment_intent'];
[, $byIntent] = api('GET', '/v1/invoice_payments?' . http_build_query(['payment' => ['type' => 'payment_intent', 'payment_intent' => $intent], 'expand' => ['data.invoice'], 'limit' => 100]));
check(($byIntent['data'][0]['invoice']['id'] ?? '') === $paid['id'] && $byIntent['data'][0]['invoice']['parent']['subscription_details']['metadata']['afina_local_ref'] === 'L1',
    'invoice_payments by PaymentIntent with expand[]=data.invoice: the invoice of ours (a Dashboard refund links by it)');
[$status, $pi] = api('GET', "/v1/payment_intents/$intent");
check($status === 200 && $pi['status'] === 'succeeded' && $pi['amount_received'] === 690 && $pi['currency'] === 'eur' && $pi['metadata'] === [], 'its PaymentIntent: succeeded, no aFina metadata');

echo "Upgrade now, the prorated difference invoiced:\n";
forgetHooks();
$upgrade = ['items' => [['id' => $item['id'], 'price' => 'price_gold_monthly', 'quantity' => 1]], 'proration_behavior' => 'always_invoice', 'payment_behavior' => 'pending_if_incomplete'];
[$status, $up] = api('POST', "/v1/subscriptions/$subId", $upgrade, 'up-1');
$hooks = hooksUntil(2);
check($status === 200 && $up['items']['data'][0]['price']['id'] === 'price_gold_monthly' && $up['items']['data'][0]['id'] === $item['id'] && $up['pending_update'] === null
    && $up['items']['data'][0]['current_period_end'] === $item['current_period_end'], 'Gold now, the same item and renewal date');
check(types($hooks) === ['invoice.paid', 'customer.subscription.updated'], 'webhooks: ' . implode(', ', types($hooks)));
$top = $hooks[0]['data']['object'];
$credit = array_values(array_filter($top['lines']['data'], static fn ($l) => $l['amount'] < 0))[0] ?? [];
check($top['billing_reason'] === 'subscription_update' && $top['amount_paid'] >= 795 && $top['amount_paid'] <= 800 && charged($top)['pricing']['price_details']['price'] === 'price_gold_monthly'
    && charged($top)['parent']['subscription_item_details']['proration'] === true && ($credit['pricing']['price_details']['price'] ?? '') === 'price_silver_monthly',
    "the top-up invoice: Gold for the rest of the period less the unused Silver, {$top['amount_paid']} cents");
[$status, $replay, $headers] = api('POST', "/v1/subscriptions/$subId", $upgrade, 'up-1');
usleep(300000);
check($status === 200 && $replay === $up && ($headers['idempotent-replayed'] ?? '') === 'true' && count(hooks()) === 2, 'the same key again: the first answer, no second invoice');
[$status, $error] = api('POST', "/v1/subscriptions/$subId", ['cancel_at_period_end' => 'true'], 'up-1');
check($status === 400 && ($error['error']['type'] ?? '') === 'idempotency_error', 'the same key with other parameters: idempotency_error');

echo "Downgrade at the period end through a schedule:\n";
forgetHooks();
[$status, $schedule] = api('POST', '/v1/subscription_schedules', ['from_subscription' => $subId], 'sch-1');
$phase = $schedule['phases'][0] ?? [];
check($status === 200 && str_starts_with($schedule['id'], 'sub_sched_local_') && $schedule['status'] === 'active' && $schedule['end_behavior'] === 'release'
    && $schedule['subscription'] === $subId && count($schedule['phases']) === 1 && $phase['start_date'] === $schedule['current_phase']['start_date']
    && $phase['end_date'] === $item['current_period_end'] && $phase['items'][0]['price'] === 'price_gold_monthly' && $phase['items'][0]['quantity'] === 1,
    'from_subscription: one phase, the current period at the current price');
$unexpected = array_keys(array_filter($phase, static fn ($v) => $v !== null && $v !== []));
check(array_diff($unexpected, ['add_invoice_items', 'application_fee_percent', 'automatic_tax', 'billing_cycle_anchor', 'billing_thresholds', 'collection_method', 'currency',
    'default_payment_method', 'default_tax_rates', 'description', 'discounts', 'end_date', 'invoice_settings', 'items', 'metadata', 'on_behalf_of', 'proration_behavior',
    'start_date', 'transfer_data', 'trial', 'trial_end']) === [], 'the phase sets only fields aFinaStripe carries: ' . implode(', ', $unexpected));
$end = $phase['end_date'];
[$status, $updated] = api('POST', "/v1/subscription_schedules/{$schedule['id']}", ['phases' => [
    ['currency' => 'eur', 'automatic_tax' => ['enabled' => 'false'], 'items' => [['price' => 'price_gold_monthly', 'quantity' => 1]], 'start_date' => $phase['start_date'], 'end_date' => $end],
    ['currency' => 'eur', 'automatic_tax' => ['enabled' => 'false'], 'items' => [['price' => 'price_silver_monthly', 'quantity' => 1]], 'duration' => ['interval' => 'month', 'interval_count' => 1]],
], 'end_behavior' => 'release', 'proration_behavior' => 'none'], 'sch-2');
check($status === 200 && count($updated['phases']) === 2 && $updated['phases'][1]['start_date'] === $end && $updated['phases'][1]['items'][0]['price'] === 'price_silver_monthly'
    && $updated['phases'][1]['end_date'] > $end + 27 * 86400, 'the phases: Gold until the period end, then Silver for a month');
[, $withSchedule] = sub($subId, ['schedule']);
check(($withSchedule['schedule']['id'] ?? '') === $schedule['id'] && $withSchedule['items']['data'][0]['price']['id'] === 'price_gold_monthly', 'expand[]=schedule returns it; Gold until then');
[$status, $error] = api('POST', "/v1/subscription_schedules/{$schedule['id']}", ['phases' => [['items' => [['price' => 'price_gold_monthly']], 'start_date' => $end - 10, 'end_date' => $end]]]);
check($status === 400 && str_contains($error['error']['message'], 'start date of the current phase'), 'moving the start of the current phase is refused');
[$status, $error] = api('POST', "/v1/subscriptions/$subId", ['cancel_at_period_end' => 'true']);
check($status === 400 && str_contains($error['error']['message'], 'managed by the subscription schedule'), 'cancel_at_period_end on a scheduled subscription is refused, as at Stripe');
check(types(hooksUntil(1)) === ['customer.subscription.updated'], 'attaching the schedule: customer.subscription.updated');

echo "The clock:\n";
forgetHooks();
$page = press($subId, 'advance_paid');
$hooks = hooks();
[, $renewed] = sub($subId, ['schedule']);
$renewal = $hooks[1]['data']['object'] ?? [];
check(types($hooks) === ['customer.subscription.updated', 'invoice.paid'], 'Advance period: paid: ' . implode(', ', types($hooks)));
check($renewed['items']['data'][0]['current_period_start'] === $end && $renewed['items']['data'][0]['price']['id'] === 'price_silver_monthly'
    && ($renewed['schedule']['status'] ?? '') === 'active' && $renewed['status'] === 'active', 'the next period starts at the old end, at the scheduled Silver price');
check($renewal['billing_reason'] === 'subscription_cycle' && $renewal['amount_paid'] === 690 && charged($renewal)['period']['start'] === $end
    && $renewal['status_transitions']['paid_at'] <= time() && $hooks[0]['created'] <= time(), 'the renewal invoice: 6.90 for the new period, paid at the wall clock');
check(str_contains($page, 'Renewed: the new period is paid.'), 'the page says so');
$second = $renewed['items']['data'][0]['current_period_end'];
forgetHooks();
press($subId, 'advance_paid');
[, $released] = sub($subId, ['schedule']);
check($released['schedule'] === null && $released['items']['data'][0]['current_period_start'] === $second && $released['items']['data'][0]['price']['id'] === 'price_silver_monthly',
    'past its last phase the schedule is released; Silver goes on');

forgetHooks();
[$status, $canceling] = api('POST', "/v1/subscriptions/$subId", ['cancel_at_period_end' => 'true'], 'cancel-1');
check($status === 200 && $canceling['cancel_at_period_end'] === true && $canceling['cancel_at'] === $canceling['items']['data'][0]['current_period_end']
    && is_int($canceling['canceled_at']), 'cancel_at_period_end: cancel_at is the period end');
[$status, $resumed] = api('POST', "/v1/subscriptions/$subId", ['cancel_at_period_end' => 'false'], 'resume-1');
check($status === 200 && $resumed['cancel_at_period_end'] === false && $resumed['cancel_at'] === null && $resumed['canceled_at'] === null, 'and back: nothing set to cancel');
check(types(hooksUntil(2)) === ['customer.subscription.updated', 'customer.subscription.updated'], 'each one customer.subscription.updated');

forgetHooks();
press($subId, 'advance_fail');
$hooks = hooks();
[, $due] = sub($subId);
$failed = $hooks[1]['data']['object'] ?? [];
check(types($hooks) === ['customer.subscription.updated', 'invoice.payment_failed'] && $due['status'] === 'past_due', 'Advance period: fail: past_due, invoice.payment_failed');
check($failed['status'] === 'open' && $failed['attempt_count'] === 1 && $failed['amount_due'] === 690 && $failed['next_payment_attempt'] > time(), 'the invoice stays open, attempt 1, a retry planned');
$page = press($subId, 'advance_paid');
check(str_contains($page, 'only an active one moves'), 'a past_due subscription does not move on: retry first');
forgetHooks();
press($subId, 'retry_fail');
check(types(hooks()) === ['invoice.payment_failed'] && hooks()[0]['data']['object']['attempt_count'] === 2, 'Retry: fail: attempt 2 fails');
press($subId, 'retry_paid');
[, $back] = sub($subId);
check(types(hooks()) === ['invoice.payment_failed', 'invoice.paid', 'customer.subscription.updated'] && $back['status'] === 'active', 'Retry: paid: invoice.paid, active again');
[, $payments] = api('GET', '/v1/invoice_payments?' . http_build_query(['invoice' => $failed['id'], 'status' => 'paid']));
check(count($payments['data']) === 1 && $payments['data'][0]['amount_paid'] === 690, 'one paid payment of the retried invoice (its PaymentIntent tried three times)');

echo "Upgrade on a declining card waits for its invoice (pending_if_incomplete):\n";
press($subId, 'advance_fail');
press($subId, 'retry_fail');
forgetHooks();
$silverItem = $back['items']['data'][0]['id'];
[$status, $pending] = api('POST', "/v1/subscriptions/$subId", ['items' => [['id' => $silverItem, 'price' => 'price_gold_monthly', 'quantity' => 1]],
    'proration_behavior' => 'always_invoice', 'payment_behavior' => 'pending_if_incomplete'], 'up-2');
$hooks = hooksUntil(2);
check($status === 200 && $pending['items']['data'][0]['price']['id'] === 'price_silver_monthly' && ($pending['pending_update']['subscription_items'][0]['price']['id'] ?? '') === 'price_gold_monthly'
    && $pending['latest_invoice'] === ($hooks[0]['data']['object']['id'] ?? null), 'still Silver; the pending update names Gold, latest_invoice is its top-up');
check(types($hooks) === ['invoice.payment_failed', 'customer.subscription.updated'], 'webhooks: ' . implode(', ', types($hooks)));
forgetHooks();
press($subId, 'retry_paid');
[, $applied] = sub($subId);
check(types(hooks()) === ['invoice.paid', 'invoice.paid', 'customer.subscription.pending_update_applied', 'customer.subscription.updated'],
    'Retry: paid pays both open invoices, oldest first: ' . implode(', ', types(hooks())));
check($applied['items']['data'][0]['price']['id'] === 'price_gold_monthly' && $applied['pending_update'] === null && $applied['status'] === 'active', 'now Gold, active');

echo "Subscribe with 4000 0000 0000 0341: it attaches, its later charges are declined:\n";
[, $session0341] = openCheckout('price_silver_monthly', 'card-0341');
check(str_contains(request('GET', "/pay/{$session0341['id']}")[2], 'id="card-0341"'), 'the pay page offers both test cards');
request('POST', "/pay/{$session0341['id']}", ['action' => 'pay', 'card' => '0341']);
$sub0341 = (string) stored($session0341['id'])['subscription'];
[, $first] = sub($sub0341, ['latest_invoice']);
check($first['status'] === 'active' && $first['latest_invoice']['status'] === 'paid', 'Subscribe: active, the first invoice paid');
forgetHooks();
[$status, $declined] = api('POST', "/v1/subscriptions/$sub0341", ['items' => [['id' => $first['items']['data'][0]['id'], 'price' => 'price_gold_monthly', 'quantity' => 1]],
    'proration_behavior' => 'always_invoice', 'payment_behavior' => 'pending_if_incomplete'], 'up-0341');
check($status === 200 && $declined['items']['data'][0]['price']['id'] === 'price_silver_monthly' && $declined['pending_update'] !== null
    && types(hooksUntil(2)) === ['invoice.payment_failed', 'customer.subscription.updated'], 'an upgrade on it is declined and waits as a pending update');

echo "Cancel at the period end, then the period ends:\n";
forgetHooks();
press($subId, 'cancel_at_period_end');
press($subId, 'advance_paid');
[, $ended] = sub($subId);
check(types(hooks()) === ['customer.subscription.updated', 'customer.subscription.deleted'] && $ended['status'] === 'canceled' && is_int($ended['ended_at'])
    && $ended['ended_at'] <= time(), 'canceled at the period end: customer.subscription.deleted, no invoice');
[$status, $error] = api('POST', "/v1/subscriptions/$subId", ['cancel_at_period_end' => 'false']);
check($status === 400, 'a canceled subscription is not changed');

echo "Renewal declined until Stripe gives up:\n";
[, $giveUp] = subscribe('price_silver_monthly', 'L2');
press($giveUp, 'advance_fail');
press($giveUp, 'retry_fail');
press($giveUp, 'retry_fail');
forgetHooks();
press($giveUp, 'retry_fail');
[, $gone] = sub($giveUp);
check(types(hooks()) === ['invoice.payment_failed', 'customer.subscription.deleted'] && hooks()[0]['data']['object']['attempt_count'] === 4
    && hooks()[0]['data']['object']['next_payment_attempt'] === null && $gone['status'] === 'canceled', 'the 4th declined attempt: no further retry, canceled');

echo "Cancel now:\n";
[, $now] = subscribe('price_gold_yearly', 'L3');
forgetHooks();
[$status, $canceled] = api('DELETE', "/v1/subscriptions/$now?" . http_build_query(['invoice_now' => 'false', 'prorate' => 'false']), [], 'del-1');
check($status === 200 && $canceled['status'] === 'canceled' && is_int($canceled['ended_at']) && types(hooksUntil(1)) === ['customer.subscription.deleted'],
    'DELETE: canceled now, customer.subscription.deleted');
[$status] = api('DELETE', "/v1/subscriptions/$now", [], 'del-2');
check($status === 400, 'a second cancel is refused');
[$status, $error] = sub('sub_local_0000');
check($status === 404 && ($error['error']['code'] ?? '') === 'resource_missing', 'an unknown subscription: 404 resource_missing');

echo "Expire an open session:\n";
forgetHooks();
[, $open] = openCheckout('price_gold_monthly', 'L4');
[$status, $expired] = api('POST', "/v1/checkout/sessions/{$open['id']}/expire", [], 'exp-1');
check($status === 200 && $expired['status'] === 'expired' && $expired['url'] === null && types(hooksUntil(1)) === ['checkout.session.expired'],
    'expired, no URL, checkout.session.expired');
[$status] = api('POST', "/v1/checkout/sessions/{$open['id']}/expire", [], 'exp-2');
check($status === 400, 'a second expire is refused (aFinaStripe reads the session again then)');
[, , $page] = request('GET', "/pay/{$open['id']}");
request('POST', "/pay/{$open['id']}", ['action' => 'pay']);
check(str_contains($page, 'id="expired"') && !str_contains($page, 'id="pay"') && stored($open['id'])['subscription'] === null, 'its pay page offers nothing to pay, and Pay starts nothing');
[, $done] = openCheckout('price_gold_monthly', 'L5');
request('POST', "/pay/{$done['id']}", ['action' => 'pay']);
[$status] = api('POST', "/v1/checkout/sessions/{$done['id']}/expire", []);
check($status === 400, 'a completed session cannot be expired');
// The expiry event is stored with the session before the answer, and a payment session's page can resend it.
session('cs_exp_resend', false, ['log' => []]);
aFinaAnswers(500);
forgetHooks();
api('POST', '/v1/checkout/sessions/cs_exp_resend/expire', [], 'exp-3');
$failed = hooksUntil(1);
$atDelivery = storedAtDelivery('cs_exp_resend');
[, , $page] = request('GET', '/pay/cs_exp_resend');
aFinaAnswers(200);
forgetHooks();
request('POST', '/pay/cs_exp_resend', ['action' => 'resend']);
$resent = hooksUntil(1);
check(($atDelivery['pending']['type'] ?? '') === 'checkout.session.expired' && str_contains($page, 'id="expired"') && str_contains($page, 'id="resend"')
    && ($resent[0]['id'] ?? '') === ($failed[0]['id'] ?? 'x') && ($resent[0]['type'] ?? '') === 'checkout.session.expired' && (stored('cs_exp_resend')['webhook_ok'] ?? null) === true,
    'an undelivered expiry is stored before the answer and its page resends the same event');

echo "Webhooks the site did not take:\n";
forgetHooks();
aFinaAnswers(503);
[, $late] = openCheckout('price_silver_yearly', 'L6');
[$status, $location, $page] = request('POST', "/pay/{$late['id']}", ['action' => 'pay']);
$lateSub = (string) stored($late['id'])['subscription'];
check($status === 200 && $location === '' && str_contains($page, 'id="resend"') && count(hooks()) === 1 && count(stored($lateSub)['_pending']) === 3,
    'the first answered 503: the page offers Resend, all three wait in order');
aFinaAnswers(200);
[$status, $location] = request('POST', "/pay/{$late['id']}", ['action' => 'resend']);
check($status === 303 && types(hooks()) === ['customer.subscription.created', 'customer.subscription.created', 'invoice.paid', 'checkout.session.completed'],
    'Resend posts them in order, then returns to the site: ' . implode(', ', types(hooks())));
forgetHooks();
$page = press($lateSub, 'replay');
check(types(hooks()) === ['checkout.session.completed'] && str_contains($page, 'HTTP 200'), 'Resend the last webhook: the same event again (a duplicate for the site)');
$log = stored($lateSub)['_log'];
check(json_decode($log[count($log) - 1]['body'], true)['id'] === json_decode($log[count($log) - 2]['body'], true)['id'], 'with the same event id');

echo "Refund of a subscription invoice:\n";
forgetHooks();
$invoiceIntent = api('GET', '/v1/invoice_payments?' . http_build_query(['invoice' => stored($lateSub)['latest_invoice'], 'status' => 'paid']))[1]['data'][0]['payment']['payment_intent'];
[$status, $refund] = api('POST', '/v1/refunds', ['payment_intent' => $invoiceIntent, 'amount' => 6900, 'metadata' => ['afina_refund' => 'r-inv']], 'ref-1');
$hooks = hooksUntil(2);
check($status === 200 && $refund['status'] === 'succeeded' && $refund['amount'] === 6900 && types($hooks) === ['refund.created', 'charge.refunded']
    && $hooks[1]['data']['object']['refunded'] === true && $hooks[1]['data']['object']['metadata'] === [], 'the yearly invoice refunded in full; the charge carries no aFina metadata');
[, , $home] = request('GET', '/');
check(str_contains($home, $refund['id']) && str_contains($home, 'invoice ' . stored($lateSub)['latest_invoice']) && str_contains($home, 'href="/subscriptions"'),
    'the home page lists it with its invoice, and links the Subscriptions page');

echo "stripe-mock checks the parameters:\n";
[, $checked] = subscribe('price_silver_monthly', 'L7');
$item = sub($checked)[1]['items']['data'][0]['id'];
stripeMockRefuses('{"error":{"message":"Request validation error: object property \'proration_behavior\' validation failed: value is not in enumeration","type":"invalid_request_error"}}');
[$status, $error] = api('POST', "/v1/subscriptions/$checked", ['items' => [['id' => $item, 'price' => 'price_gold_monthly']], 'proration_behavior' => 'sometimes'], 'bad-1');
stripeMockRefuses(null);
[, $unchanged] = sub($checked);
check($status === 400 && str_contains($error['error']['message'] ?? '', 'proration_behavior') && $unchanged['items']['data'][0]['price']['id'] === 'price_silver_monthly',
    'its 400 is the answer and nothing changes');

[, , $page] = request('GET', '/subscriptions');
check(str_contains($page, "id=\"advance-paid-$checked\"") && str_contains($page, "id=\"cancel-at-period-end-$checked\"") && !str_contains($page, "id=\"advance-paid-$subId\""),
    'the Subscriptions page offers the clock of each live subscription');
[, $state] = api('GET', "/subscriptions/$checked");
check(($state['subscription']['id'] ?? '') === $checked && $state['undelivered'] === 0 && count($state['invoices']) === 1 && isset($state['invoices'][0]['payments']),
    'GET /subscriptions/{id}: the JSON state for scripts');

echo "Review fixes:\n";
/**
 * Edits the stored record of a subscription (the mock keeps no way to set its dates). The mock delivers webhooks
 * after its answer and then writes the whole record again, so wait until its queue is empty and hold its lock.
 */
function tweak(string $id, array $fields): void
{
    global $work;
    $file = "$work/store/$id.json";
    $deadline = microtime(true) + 10;
    while ((stored($id)['_pending'] ?? []) !== [] && microtime(true) < $deadline) {
        usleep(50000);
    }
    $lock = fopen("$work/store/$id.hooks.lock", 'c');
    flock($lock, LOCK_EX);
    file_put_contents($file, json_encode($fields + json_decode((string) file_get_contents($file), true)));
    flock($lock, LOCK_UN);
}

// A change between a monthly and a yearly price starts a new period at the new interval, charged in full.
[, $swap] = subscribe('price_silver_monthly', 'R1');
tweak($swap, ['start_date' => time() - 40 * 86400]);
[, $before] = sub($swap);
forgetHooks();
[$status, $swapped] = api('POST', "/v1/subscriptions/$swap", ['items' => [['id' => $before['items']['data'][0]['id'], 'price' => 'price_gold_yearly', 'quantity' => 1]],
    'proration_behavior' => 'always_invoice', 'payment_behavior' => 'pending_if_incomplete'], 'swap-1');
$invoice = hooksUntil(2)[0]['data']['object'] ?? [];
$swappedItem = $swapped['items']['data'][0];
check($status === 200 && $swappedItem['current_period_end'] > time() + 360 * 86400 && $swappedItem['current_period_start'] >= time() - 5
    && $invoice['amount_due'] === 14900 - 690 && charged($invoice)['amount'] === 14900 && charged($invoice)['period']['end'] === $swappedItem['current_period_end'],
    'monthly to yearly: a new yearly period, the full new price less the unused old time');
check($swapped['billing_cycle_anchor'] === $swappedItem['current_period_start'], 'the interval change moves billing_cycle_anchor to the new period start');

// A pending update that expired is dropped before a retry can pay it.
[, $late] = subscribe('price_silver_monthly', 'R2');
press($late, 'advance_fail');
press($late, 'retry_fail');
[, $lateItem] = sub($late);
api('POST', "/v1/subscriptions/$late", ['items' => [['id' => $lateItem['items']['data'][0]['id'], 'price' => 'price_gold_monthly', 'quantity' => 1]],
    'proration_behavior' => 'always_invoice', 'payment_behavior' => 'pending_if_incomplete'], 'late-1');
$stored = stored($late);
tweak($late, ['pending_update' => ['expires_at' => time() - 60] + $stored['pending_update']]);
forgetHooks();
press($late, 'retry_paid');
[, $after] = sub($late);
check($after['items']['data'][0]['price']['id'] === 'price_silver_monthly' && $after['pending_update'] === null
    && in_array('customer.subscription.pending_update_expired', types(hooks()), true) && !in_array('customer.subscription.pending_update_applied', types(hooks()), true),
    'a retry after the pending update expired does not apply it');

// Renewals of a subscription started on the 31st keep its day: the last day of a short month, then the 31st again.
[, $month] = subscribe('price_silver_monthly', 'R3');
$jan31 = gmmktime(10, 0, 0, 1, 31, 2030);
tweak($month, ['start_date' => $jan31, 'period_start' => $jan31 - 31 * 86400, 'period_end' => $jan31]);
press($month, 'advance_paid');
[, $feb] = sub($month);
press($month, 'advance_paid');
[, $mar] = sub($month);
check(gmdate('Y-m-d', $feb['items']['data'][0]['current_period_end']) === '2030-02-28' && gmdate('Y-m-d', $mar['items']['data'][0]['current_period_end']) === '2030-03-31',
    'a subscription anchored on the 31st renews on Feb 28 and then on Mar 31');

// A schedule that ends with end_behavior=cancel cancels the subscription instead of renewing it.
[, $sched] = subscribe('price_silver_monthly', 'R4');
[, $sch] = api('POST', '/v1/subscription_schedules', ['from_subscription' => $sched], 'sch-r4');
api('POST', "/v1/subscription_schedules/{$sch['id']}", ['end_behavior' => 'cancel'], 'sch-r4b');
forgetHooks();
press($sched, 'advance_paid');
[, $cut] = sub($sched);
$kinds = types(hooks());
check($cut['status'] === 'canceled' && in_array('customer.subscription.deleted', $kinds, true) && !in_array('invoice.paid', $kinds, true),
    'end_behavior cancel: the subscription is canceled at the end of the schedule, no renewal invoice');

// An immediate change with a negative total leaves a credit on the customer balance; the next invoices use it up.
[, $yearly] = subscribe('price_gold_yearly', 'R5');
[, $y0] = sub($yearly);
$customer = $y0['customer'];
forgetHooks();
api('POST', "/v1/subscriptions/$yearly", ['items' => [['id' => $y0['items']['data'][0]['id'], 'price' => 'price_silver_monthly', 'quantity' => 1]],
    'proration_behavior' => 'always_invoice', 'payment_behavior' => 'pending_if_incomplete'], 'swap-r5');
$change = hooksUntil(1)[0]['data']['object'] ?? [];
[, $cus] = api('GET', "/v1/customers/$customer");
$credit = -$cus['balance'];
check($change['amount_due'] === 0 && $change['status'] === 'paid' && $change['total'] < 0 && $change['ending_balance'] === -$credit && $credit === -$change['total'] && $credit > 690, 'yearly to monthly: the change invoice is 0 and the credit stays on the customer balance');
forgetHooks();
press($yearly, 'advance_paid');
$renewal = hooksUntil(2);
$renewed = array_values(array_filter($renewal, static fn ($h) => $h['type'] === 'invoice.paid'))[0]['data']['object'] ?? [];
[, $cus2] = api('GET', "/v1/customers/$customer");
check($renewed['amount_due'] === 0 && $renewed['starting_balance'] === -$credit && $renewed['ending_balance'] === -$credit + 690 && $cus2['balance'] === -$credit + 690,
    'the next renewal uses the credit: amount due 0, the rest carries on');

// A declined update invoice that used credit gives it back when the update expires and the invoice is voided.
[, $back] = subscribe('price_silver_monthly', 'R6');
press($back, 'advance_fail');
press($back, 'retry_fail');
[, $b0] = sub($back);
file_put_contents("$work/store/cbal_" . md5($b0['customer']) . '.json', json_encode(['customer' => $b0['customer'], 'balance' => -100, 'transactions' => []]));
forgetHooks();
api('POST', "/v1/subscriptions/$back", ['items' => [['id' => $b0['items']['data'][0]['id'], 'price' => 'price_gold_monthly', 'quantity' => 1]],
    'proration_behavior' => 'always_invoice', 'payment_behavior' => 'pending_if_incomplete'], 'back-1');
[, $mid] = api('GET', "/v1/customers/{$b0['customer']}");
$stored = stored($back);
tweak($back, ['pending_update' => ['expires_at' => time() - 60] + $stored['pending_update']]);
press($back, 'retry_paid');
[, $end] = api('GET', "/v1/customers/{$b0['customer']}");
check($mid['balance'] === 0 && $end['balance'] === -100, 'a voided update invoice returns the credit it used');

finish();
