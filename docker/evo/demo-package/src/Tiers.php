<?php

namespace EvoSaasDemo;

/**
 * The tiers of Frame & Light in one place: prices, VAT, the EVO groups behind each tier, which
 * document groups each tier opens, and from which tier on the ads stop. The seed, the pricing page,
 * Membership and AdSlot all read this class.
 */
final class Tiers
{
    public const CURRENCY = 'EUR';

    /** Percent; one demo rate for every price, which includes it. */
    public const VAT_RATE = 20;

    /** Lowest first. `guest` is a visitor who is not signed in. */
    public const LEVELS = ['guest', 'free', 'silver', 'gold'];

    /** The lowest tier that sees no ads: any paid tier removes them all. */
    public const ADS_HIDDEN_FROM = 'silver';

    /**
     * The tiers offered on the pricing page. `group` is the EVO user group that grants the tier;
     * Free has none (a signed-in reader without a tier group). Yearly costs ten months.
     */
    public const PLANS = [
        'free' => ['name' => 'Free', 'group' => null, 'monthly' => '0.00', 'yearly' => '0.00',
            'benefits' => ['Free articles (Basics)', 'Course pages and syllabi', 'House ads on every page']],
        'silver' => ['name' => 'Silver', 'group' => 'Silver members', 'monthly' => '6.90', 'yearly' => '69.00',
            'benefits' => ['Everything in Free', 'Every article: Critiques and Techniques', 'No ads']],
        'gold' => ['name' => 'Gold', 'group' => 'Gold members', 'monthly' => '14.90', 'yearly' => '149.00',
            'benefits' => ['Everything in Silver', 'Every lesson of every video course', 'No ads']],
    ];

    /** EVO document groups each tier group may read (membergroup_access, web context). */
    public const ACCESS = [
        'Silver members' => ['Member articles'],
        'Gold members' => ['Member articles', 'Course: Night photography', 'Course: Portraits'],
    ];

    public static function rank(string $level): int
    {
        $rank = array_search($level, self::LEVELS, true);

        return $rank === false ? 0 : $rank;
    }

    /** @return list<string> the EVO user groups of all tiers, highest tier first */
    public static function groups(): array
    {
        $groups = [];
        foreach (array_reverse(self::PLANS) as $plan) {
            if ($plan['group'] !== null) {
                $groups[] = $plan['group'];
            }
        }

        return $groups;
    }

    public static function groupOf(string $tier): ?string
    {
        return self::PLANS[$tier]['group'] ?? null;
    }

    public static function seesAds(string $level): bool
    {
        return self::rank($level) < self::rank(self::ADS_HIDDEN_FROM);
    }

    /**
     * A reader's tier from the names of their EVO user groups: the highest tier group wins, any other
     * group is ignored; signed in without a tier group is `free`, not signed in is `guest`.
     *
     * @param list<string> $groupNames
     */
    public static function levelOf(bool $signedIn, array $groupNames): string
    {
        if (!$signedIn) {
            return 'guest';
        }
        foreach (array_reverse(self::PLANS, true) as $tier => $plan) {
            if ($plan['group'] !== null && in_array($plan['group'], $groupNames, true)) {
                return $tier;
            }
        }

        return 'free';
    }

    /**
     * The full group list to save for a tier change. \UserManager::setGroups replaces every group of
     * the user, so the groups that are not tier groups must be passed back in.
     *
     * @param list<int> $current      the user's group ids now
     * @param list<int> $tierGroupIds the ids of every tier group
     * @param int|null  $target       the id of the new tier's group; null for Free
     * @return list<int>
     */
    public static function mergeGroups(array $current, array $tierGroupIds, ?int $target): array
    {
        $keep = array_values(array_diff(array_map('intval', $current), array_map('intval', $tierGroupIds)));
        if ($target !== null) {
            $keep[] = $target;
        }

        return array_values(array_unique($keep));
    }

    public static function price(string $amount): string
    {
        return $amount === '0.00' ? '0' : number_format((float) $amount, 2, '.', ' ');
    }
}
