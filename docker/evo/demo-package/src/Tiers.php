<?php

namespace EvoSaasDemo;

/**
 * What the stand sells per level: prices, VAT, benefits and the EVO document groups each level opens.
 * The levels themselves (codes, labels, ranks, user groups) are aPaywall's `levels` setting
 * (docker/evo/aPaywall.php); the helpers here take them as plain arrays, lowest first.
 */
final class Tiers
{
    public const CURRENCY = 'EUR';

    /** Percent (Slovak standard rate, an owner decision); one demo rate for every price, which includes it. */
    public const VAT_RATE = 23;

    /** Prices and benefits by level code. Yearly costs ten months. A level without an entry is not offered. */
    public const PLANS = [
        'free' => ['monthly' => '0.00', 'yearly' => '0.00',
            'benefits' => ['Free articles (Basics)', 'The first paragraph of every article', 'Course pages and syllabi', 'House ads on every page']],
        'silver' => ['monthly' => '6.90', 'yearly' => '69.00',
            'benefits' => ['Everything in Free', 'Every article: Critiques and Techniques', 'No ads']],
        'gold' => ['monthly' => '14.90', 'yearly' => '149.00',
            'benefits' => ['Everything in Silver', 'Every lesson of every video course', 'No ads']],
    ];

    /**
     * EVO document groups the user groups of a level read (membergroup_access, web context). Only the
     * Gold lessons are private documents; the members' articles are public and aPaywall shows a teaser.
     */
    public const ACCESS = [
        'gold' => ['Course: Night photography', 'Course: Portraits'],
    ];

    /**
     * The plans of the pricing page, in level order.
     *
     * @param list<array{code: string, label: string}> $levels lowest first
     * @return list<array{key: string, name: string, monthly: string, yearly: string, benefits: list<string>, lowest: bool}>
     */
    public static function plans(array $levels): array
    {
        $plans = [];
        foreach (array_values($levels) as $i => $level) {
            $plan = self::PLANS[$level['code']] ?? null;
            if ($plan !== null) {
                $plans[] = ['key' => $level['code'], 'name' => $level['label'], 'monthly' => self::price($plan['monthly']),
                    'yearly' => self::price($plan['yearly']), 'benefits' => $plan['benefits'], 'lowest' => $i === 0];
            }
        }

        return $plans;
    }

    /**
     * Who may read a page that needs `$code`, for its badge: "Free", "Silver and Gold", "Gold". An
     * unknown code names the highest level, as aPaywall resolves it.
     *
     * @param list<array{code: string, label: string}> $levels lowest first
     */
    public static function accessLabel(array $levels, string $code): string
    {
        $levels = array_values($levels);
        if ($levels === []) {
            return '';
        }
        $index = array_search($code, array_column($levels, 'code'), true);
        $index = $index === false ? count($levels) - 1 : $index;
        if ($index === 0) {
            return $levels[0]['label'];
        }
        $labels = array_column(array_slice($levels, $index), 'label');
        $last = array_pop($labels);

        return $labels === [] ? $last : implode(', ', $labels) . ' and ' . $last;
    }

    /**
     * The document groups each EVO user group reads, from ACCESS and the levels' groups.
     *
     * @param list<array{code: string, groups: list<string>}> $levels
     * @param array<string, list<string>> $access document groups by level code
     * @return array<string, list<string>> by user group name
     */
    public static function accessByGroup(array $levels, array $access = self::ACCESS): array
    {
        $out = [];
        foreach ($levels as $level) {
            foreach ($level['groups'] as $group) {
                if (($access[$level['code']] ?? []) !== []) {
                    $out[$group] = $access[$level['code']];
                }
            }
        }

        return $out;
    }

    /**
     * The full group list to save for a level change. \UserManager::setGroups replaces every group of
     * the user, so the groups that are not level groups must be passed back in.
     *
     * @param list<int> $current       the user's group ids now
     * @param list<int> $levelGroupIds the ids of every level group
     * @param int|null  $target        the id of the new level's group; null for the lowest level
     * @return list<int>
     */
    public static function mergeGroups(array $current, array $levelGroupIds, ?int $target): array
    {
        $keep = array_values(array_diff(array_map('intval', $current), array_map('intval', $levelGroupIds)));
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
