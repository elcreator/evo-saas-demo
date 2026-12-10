<?php

namespace EvoSaasDemo;

use Illuminate\Support\Facades\DB;

/**
 * The stand's trusted test readers (`demoStand.test_users`, e-mail addresses). sCommerce asks
 * `sCommerce.ResolveCheckoutContext` listeners whether a checkout is live or test and no package
 * answers it, so the stand marks the orders of these readers as test orders, paid on the local
 * Stripe mock. Everyone else's order is live, and the stand's live Stripe key is fake.
 */
final class TestUsers
{
    /** The e-mail of a trusted test reader, or null for everyone else (and for visitors). */
    public static function emailOf(int $userId): ?string
    {
        if ($userId < 1) {
            return null;
        }
        $email = DB::table('user_attributes')->where('internalKey', $userId)->value('email');

        return self::trusted(is_string($email) ? $email : null, (array) config('cms.settings.demoStand.test_users', []));
    }

    /** @param list<string> $trusted @return string|null the e-mail when it is on the list (case-insensitive) */
    public static function trusted(?string $email, array $trusted): ?string
    {
        $trusted = array_map(static fn ($e) => strtolower(trim((string) $e)), $trusted);

        $listed = $email !== null && $email !== '' && in_array(strtolower(trim($email)), $trusted, true);

        // The throwaway buyers of `bin/demo.sh e2e` (e2e-<level>-<run>.test@example.test).
        return $listed || ($email !== null && preg_match('/^e2e-[a-z0-9-]+\.test@example\.test$/i', trim($email)) === 1) ? $email : null;
    }
}
