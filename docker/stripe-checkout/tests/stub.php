<?php
// Router of the test stub (php -S): stripe-mock's calls and aFina's webhook endpoint, which answers
// with the status in $STUB_DIR/status ("<status> <delay seconds>") and appends every webhook body to $STUB_DIR/hooks.
$dir = getenv('STUB_DIR');
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
header('Content-Type: application/json');
if ($path === '/v1/payment_methods') {
    echo '{"id":"pm_test"}';
} elseif ($path === '/v1/payment_intents') {
    // $STUB_DIR/mock-status makes stripe-mock refuse the intent with that status.
    $refuse = (int) @file_get_contents("$dir/mock-status");
    $refuse > 0 ? http_response_code($refuse) : null;
    echo $refuse > 0 ? '{"error":{"message":"refused"}}' : '{"id":"pi_test"}';
} elseif ($path === '/v1/checkout/sessions') {
    echo '{"id":"cs_created","object":"checkout.session"}';
} elseif (str_starts_with($path, '/v1/payment_intents/')) {
    echo '{"id":"pi_fixture","object":"payment_intent","amount":1099,"amount_received":0,"currency":"usd"}';
} elseif (str_starts_with($path, '/afina/finance/webhooks/')) {
    [$status, $delay] = explode(' ', trim((string) file_get_contents("$dir/status")) . ' 0');
    usleep((int) ((float) $delay * 1e6));
    $body = (string) file_get_contents('php://input');
    file_put_contents("$dir/hooks", $body . "\n", FILE_APPEND);
    // Snapshot of the mock's stored session while the event is being delivered (what a crash now would leave).
    $sid = basename((string) (json_decode($body, true)['data']['object']['id'] ?? ''));
    if ($sid !== '' && is_file(getenv('STORE_DIR') . "/$sid.json")) {
        copy(getenv('STORE_DIR') . "/$sid.json", "$dir/at-delivery-$sid.json");
    }
    http_response_code((int) $status);
    echo '{}';
} elseif (str_starts_with($path, '/v1/')) {
    // stripe-mock's check of a billing write: $STUB_DIR/validate-error makes it refuse with that body.
    $refusal = (string) @file_get_contents("$dir/validate-error");
    $refusal !== '' ? http_response_code(400) : null;
    echo $refusal !== '' ? $refusal : '{}';
} else {
    http_response_code(404);
}
