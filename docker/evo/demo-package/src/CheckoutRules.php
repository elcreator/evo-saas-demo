<?php

namespace EvoSaasDemo;

/**
 * Stand workaround for aPaywall 0.1.3: for an order without a product of its catalogue it makes the
 * withdrawal waiver field ['nullable', 'accepted'], but `accepted` is an implicit Laravel rule, so a
 * checkout form without the box (it is shown only for such products) fails validation. 'sometimes'
 * keeps the check for a box that is sent; the rules of an order that needs the waiver stay as they are.
 */
final class CheckoutRules
{
    /** @param array<string, mixed> $rules sCommerce's checkout rules */
    public static function optionalWaiver(array $rules, string $field): array
    {
        if (($rules[$field] ?? null) === ['nullable', 'accepted']) {
            $rules[$field] = ['sometimes', 'accepted'];
        }

        return $rules;
    }
}
