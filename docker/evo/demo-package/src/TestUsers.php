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
    /** Staff-made group of the throwaway buyers of `bin/demo.sh e2e`; readers cannot join it themselves. */
    public const E2E_GROUP = 'E2E test buyers';

    /** The e-mail of a trusted test reader, or null for everyone else (and for visitors). */
    public static function emailOf(int $userId): ?string
    {
        if ($userId < 1) {
            return null;
        }
        $email = DB::table('user_attributes')->where('internalKey', $userId)->value('email');
        $e2e = DB::table('member_groups')
            ->join('membergroup_names', 'membergroup_names.id', '=', 'member_groups.user_group')
            ->where('member_groups.member', $userId)->where('membergroup_names.name', self::E2E_GROUP)->exists();

        return self::trusted(is_string($email) ? $email : null, (array) config('cms.settings.demoStand.test_users', []), $e2e);
    }

    /**
     * @param list<string> $trusted
     * @return string|null the e-mail when it is on the list (case-insensitive) or the reader is an e2e buyer
     */
    public static function trusted(?string $email, array $trusted, bool $e2eBuyer = false): ?string
    {
        if ($email === null || trim($email) === '') {
            return null;
        }
        $trusted = array_map(static fn ($e) => strtolower(trim((string) $e)), $trusted);

        return $e2eBuyer || in_array(strtolower(trim($email)), $trusted, true) ? $email : null;
    }
}
