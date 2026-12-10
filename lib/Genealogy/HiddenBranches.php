<?php

declare(strict_types=1);

namespace OCA\Memories\Genealogy;

use OCA\Memories\Db\GenealogyQuery;

/**
 * Which people a hidden branch takes out of a tree.
 *
 * An admin hides one person, the anchor. With them go everybody beside and
 * above them: their partners, their parents and further ancestors, and
 * everybody reachable from there, such as siblings, aunts and the other
 * families of a partner. Only the anchor's own descendants stay, because
 * that is the line the tree is usually looked at from.
 *
 * This is a pure function of the family memberships, so the rule can be
 * tested without a database.
 */
final class HiddenBranches
{
    /**
     * @param int[]                                                                 $anchors  Ids of the hidden people
     * @param array<int, list<array{family_id: int, person_id: int, role: string}>> $byFamily Members per family
     * @param array<int, list<array{family_id: int, person_id: int, role: string}>> $byPerson Memberships per person
     *
     * @return array<int, true> Ids of every person to hide
     */
    public static function compute(array $anchors, array $byFamily, array $byPerson): array
    {
        $hidden = [];

        foreach ($anchors as $anchor) {
            foreach (self::branch($anchor, $byFamily, $byPerson) as $id => $_) {
                $hidden[$id] = true;
            }
        }

        return $hidden;
    }

    /**
     * The people one anchor takes with it.
     *
     * @return array<int, true>
     */
    private static function branch(int $anchor, array $byFamily, array $byPerson): array
    {
        // The anchor's descendants are never part of the branch, even when
        // a marriage between cousins would otherwise lead back to them.
        $keep = self::descendants($anchor, $byFamily, $byPerson);

        // Families in which the anchor is a partner lead to their children,
        // so they are never entered; partners are added separately below.
        $blocked = [];
        foreach ($byPerson[$anchor] ?? [] as $member) {
            if (\in_array($member['role'], GenealogyQuery::SPOUSE_ROLES, true)) {
                $blocked[$member['family_id']] = true;
            }
        }

        $hidden = [$anchor => true];
        $queue = [];

        foreach ($byPerson[$anchor] ?? [] as $member) {
            foreach ($byFamily[$member['family_id']] ?? [] as $other) {
                $id = $other['person_id'];
                $partner = isset($blocked[$member['family_id']]) && \in_array($other['role'], GenealogyQuery::SPOUSE_ROLES, true);
                $parentSide = !isset($blocked[$member['family_id']]);

                if (($partner || $parentSide) && !isset($hidden[$id]) && !isset($keep[$id])) {
                    $hidden[$id] = true;
                    $queue[] = $id;
                }
            }
        }

        // Walk on from partners and parents through every family
        while ([] !== $queue) {
            $personId = array_pop($queue);

            foreach ($byPerson[$personId] ?? [] as $member) {
                if (isset($blocked[$member['family_id']])) {
                    continue;
                }

                foreach ($byFamily[$member['family_id']] ?? [] as $other) {
                    $id = $other['person_id'];
                    if (!isset($hidden[$id]) && !isset($keep[$id])) {
                        $hidden[$id] = true;
                        $queue[] = $id;
                    }
                }
            }
        }

        return $hidden;
    }

    /**
     * Children, grandchildren and so on of a person.
     *
     * @return array<int, true>
     */
    private static function descendants(int $personId, array $byFamily, array $byPerson): array
    {
        $found = [];
        $queue = [$personId];

        while ([] !== $queue) {
            $current = array_pop($queue);

            foreach ($byPerson[$current] ?? [] as $member) {
                if (!\in_array($member['role'], GenealogyQuery::SPOUSE_ROLES, true)) {
                    continue;
                }

                foreach ($byFamily[$member['family_id']] ?? [] as $other) {
                    if ('CHIL' === $other['role'] && !isset($found[$other['person_id']])) {
                        $found[$other['person_id']] = true;
                        $queue[] = $other['person_id'];
                    }
                }
            }
        }

        return $found;
    }
}
