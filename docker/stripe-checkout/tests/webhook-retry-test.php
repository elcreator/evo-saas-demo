<?php
/**
 * The Checkout mock keeps an undelivered webhook: while aFina answers 503 the customer stays on the pay
 * page with "Resend webhook", and the resend (same event) brings the customer back to the shop.
 *
 *   php docker/stripe-checkout/tests/webhook-retry-test.php      (PHP 8.3+ with curl; no Docker)
 */

declare(strict_types=1);

require __DIR__ . '/harness.php';

echo "Card, a stop during delivery:\n";
session('cs_crash', false);
request('POST', '/pay/cs_crash', ['action' => 'pay']);
$seen = storedAtDelivery('cs_crash');
check(($seen['status'] ?? '') === 'complete' && ($seen['webhook_ok'] ?? null) === false && ($seen['pending']['type'] ?? '') === 'checkout.session.completed',
    'while the event is delivered the session is stored with it pending, so a stop then leaves a resend');
forgetHooks();

echo "Card, stripe-mock refuses the intent:\n";
session('cs_refused', false);
file_put_contents("$work/stub/mock-status", '402');
[$status, $location, $body] = request('POST', '/pay/cs_refused', ['action' => 'pay']);
@unlink("$work/stub/mock-status");
check($status === 502 && str_contains($body, 'no payment was made'), "pay shows the provider's refusal (HTTP $status)");
check(stored('cs_refused')['status'] === 'open' && stored('cs_refused')['payment_intent'] === null && hooks() === [],
    'the session stays open with no intent, and the shop gets no webhook');

echo "SEPA session created with payment_method_types:\n";
request('POST', '/v1/checkout/sessions', ['payment_method_types' => ['sepa_debit'], 'success_url' => 'http://shop.test/ok',
    'line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'eur', 'unit_amount' => 500, 'product_data' => ['name' => 'Pack']]]]]);
check((stored('cs_created')['allowed_payment_method_types'] ?? []) === ['sepa_debit'], 'the session is a SEPA debit');

echo "Card, aFina answers 503:\n";
session('cs_card', false);
aFinaAnswers(503);
[$status, $location, $body] = request('POST', '/pay/cs_card', ['action' => 'pay']);
check($status === 200 && $location === '', "pay stays on the mock (HTTP $status" . ($location ? ", Location $location" : '') . ')');
check(str_contains($body, 'Resend webhook'), 'the page offers "Resend webhook"');
check(stored('cs_card')['webhook_ok'] === false && stored('cs_card')['payment_status'] === 'paid', 'the session is paid with webhook_ok false');
[$status, $location, $body] = request('GET', '/pay/cs_card');
check($status === 200 && str_contains($body, 'Resend webhook'), 'coming back to the page still offers the resend');
[$status, $location] = request('POST', '/pay/cs_card', ['action' => 'pay']);
check($location === '' && count(hooks()) === 1, 'pressing Pay again neither pays twice nor returns to the shop');
[$status, $location] = request('POST', '/pay/cs_card', ['action' => 'resend']);
check($status === 200 && $location === '' && count(hooks()) === 2, 'a resend while aFina still answers 503 stays on the mock');
aFinaAnswers(200);
[$status, $location] = request('POST', '/pay/cs_card', ['action' => 'resend']);
check($status === 303 && $location === 'http://shop.test/thank-you/?order=1', "the resend after aFina is back returns to the shop (HTTP $status)");
$hooks = hooks();
check(count($hooks) === 3 && count(array_unique(array_column($hooks, 'id'))) === 1 && $hooks[2]['type'] === 'checkout.session.completed',
    'all three posts carried the same checkout.session.completed event');
check(stored('cs_card')['webhook_ok'] === true && stored('cs_card')['pending'] === null, 'the session is delivered');
[$status, $location] = request('POST', '/pay/cs_card', ['action' => 'pay']);
check($status === 303 && count(hooks()) === 3, 'a delivered session sends the customer back without posting again');

echo "SEPA, both webhooks first answered 503:\n";
forgetHooks();
session('cs_sepa', true);
aFinaAnswers(503);
[, $location, $body] = request('POST', '/pay/cs_sepa', ['action' => 'pay']);
check($location === '' && str_contains($body, 'Resend webhook') && !str_contains($body, 'id="confirm"'), 'no bank confirmation before the shop has the completed event');
[, $location, $body] = request('POST', '/pay/cs_sepa', ['action' => 'confirm']);
check($location === '' && count(hooks()) === 1, 'confirm is refused while the completed event is undelivered');
aFinaAnswers(200);
[$status, $location, $body] = request('POST', '/pay/cs_sepa', ['action' => 'resend']);
check($status === 200 && $location === '' && str_contains($body, 'id="confirm"'), 'after the resend the debit waits for the bank');
aFinaAnswers(503);
[, $location, $body] = request('POST', '/pay/cs_sepa', ['action' => 'confirm']);
check($location === '' && str_contains($body, 'Resend webhook') && stored('cs_sepa')['pending']['type'] === 'checkout.session.async_payment_succeeded',
    'async_payment_succeeded answered 503: kept for the resend');
aFinaAnswers(200);
[$status, $location] = request('POST', '/pay/cs_sepa', ['action' => 'resend']);
check($status === 303 && $location === 'http://shop.test/thank-you/?order=1', 'its resend returns to the shop');
$types = array_column(hooks(), 'type');
check($types === ['checkout.session.completed', 'checkout.session.completed', 'checkout.session.async_payment_succeeded',
    'checkout.session.async_payment_succeeded'], 'events in order: ' . implode(', ', $types));

if (PHP_OS_FAMILY !== 'Windows') {
    echo "Two simultaneous Pay submits of one session:\n";
    forgetHooks();
    session('cs_double', false);
    aFinaAnswers(200, 0.5);
    $multi = curl_multi_init();
    $handles = [];
    for ($i = 0; $i < 2; $i++) {
        $ch = curl_init("http://127.0.0.1:$mockPort/pay/cs_double");
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => 'action=pay', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
        curl_multi_add_handle($multi, $ch);
        $handles[] = $ch;
    }
    do {
        curl_multi_exec($multi, $running);
        $running && curl_multi_select($multi);
    } while ($running);
    check(count(hooks()) === 1, 'one webhook, not one per submit (' . count(hooks()) . ')');
}

finish();
