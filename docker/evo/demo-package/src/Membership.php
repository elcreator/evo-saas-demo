<?php

namespace EvoSaasDemo;

use Illuminate\Support\Facades\DB;

/**
 * The reader's tier, read straight from the EVO groups in the database on every call.
 *
 * Stand workaround until the aPaywall package: not the core's isMemberOfWebGroup(), which is fresh only
 * because of a session key mismatch in the core and, with a manager session open in the same
 * browser, answers with the manager's groups. A direct query also sees a tier changed by
 * `bin/demo.sh tier` at once, while the session's document groups stay as they were at sign-in.
 */
final class Membership
{
    public static function currentLevel(): string
    {
        return self::level((int) evo()->getLoginUserID('web'));
    }

    public static function level(int $userId): string
    {
        return Tiers::levelOf($userId > 0, $userId > 0 ? self::groupNames($userId) : []);
    }

    /** @return list<string> */
    public static function groupNames(int $userId): array
    {
        return DB::table('member_groups')
            ->join('membergroup_names', 'membergroup_names.id', '=', 'member_groups.user_group')
            ->where('member_groups.member', $userId)
            ->pluck('membergroup_names.name')->map(static fn ($name) => (string) $name)->all();
    }
}
