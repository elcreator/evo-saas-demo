<?php

namespace EvoSaasDemo;

/**
 * Retiring a document group of an earlier stand version (the private "Member articles" of SAAS01):
 * only the seed's own documents leave it. The group and its access rows go only when no other
 * document is left in it, so a document a site owner added stays private.
 */
final class RetiredGroup
{
    /**
     * @param list<int> $members the documents in the group now
     * @param list<int> $seeded  the seed's documents that must leave it
     * @return array{remove: list<int>, drop: bool} memberships to delete, and whether the group itself goes
     */
    public static function plan(array $members, array $seeded): array
    {
        $members = array_values(array_unique(array_map('intval', $members)));
        $seeded = array_map('intval', $seeded);
        $remove = array_values(array_intersect($members, $seeded));

        return ['remove' => $remove, 'drop' => array_diff($members, $remove) === []];
    }
}
