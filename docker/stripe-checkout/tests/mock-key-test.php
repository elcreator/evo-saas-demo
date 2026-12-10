<?php
/**
 * stripe-mock accepts only a key shaped sk_test_ plus letters and digits: an underscore in the Checkout
 * mock's own default key made every card payment on the stand fail with 401. Newer stripe-mock also
 * rejects payment_method_types on a confirmed PaymentIntent (400).
 *
 *   php docker/stripe-checkout/tests/mock-key-test.php
 */

declare(strict_types=1);

$source = (string) file_get_contents(__DIR__ . '/../server.php');
preg_match("~getenv\('STRIPE_MOCK_KEY'\) \?: '([^']+)'~", $source, $m);
echo (isset($m[1]) && preg_match('~^sk_test_[A-Za-z0-9]+$~', $m[1]) ? 'ok    ' : 'FAIL  ') . "default key for stripe-mock is valid-looking\n";
echo (!str_contains($source, '\'payment_method_types\' => [$sepa') ? 'ok    ' : 'FAIL  ') . "PaymentIntent create sends no payment_method_types\n";
exit(isset($m[1]) && preg_match('~^sk_test_[A-Za-z0-9]+$~', $m[1]) && !str_contains($source, '\'payment_method_types\' => [$sepa') ? 0 : 1);
