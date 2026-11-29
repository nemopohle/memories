<?php

declare(strict_types=1);

/**
 * @copyright Copyright (c) 2026 Nemo Pohle
 * @license AGPL-3.0-or-later
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

namespace OCA\Memories\Genealogy;

/**
 * Suggests which Memories person a genealogical person could be.
 *
 * This is a much weaker problem than reconciling two GEDCOM exports: a
 * Memories person cluster is a name and a pile of photos, nothing else. So
 * the matcher is deliberately timid. It proposes, it explains why, and it
 * leaves the decision to a human unless the case is genuinely unambiguous on
 * both sides — one exact name in the photos, one person of that name in the
 * tree.
 */
final class MappingMatcher
{
    /** An exact, unique name on both sides. */
    public const HIGH = 'high';

    /** A good match that could still be somebody else. */
    public const MEDIUM = 'medium';

    /** Worth showing, not worth trusting. */
    public const LOW = 'low';

    /** Suggestions below this are not shown at all. */
    public const MIN_SCORE = 0.62;

    /**
     * Rank the Memories people that could be this genealogical person.
     *
     * @param array{given: string, surname: string}                                  $person
     * @param list<array{backend: string, id: int|string, name: string, count: int}> $clusters
     * @param array<string, int>                                                     $treeNameCounts How often each normalized name occurs in the tree
     * @param int                                                                    $limit          Maximum number of suggestions
     *
     * @return list<array{backend: string, id: int|string, name: string, count: int, score: float, confidence: string}>
     */
    public static function suggest(
        array $person,
        array $clusters,
        array $treeNameCounts = [],
        int $limit = 5,
    ): array {
        $personKey = self::key($person['given'] ?? '', $person['surname'] ?? '');
        if ('|' === $personKey) {
            return []; // no name to go on
        }

        $scored = [];
        foreach ($clusters as $cluster) {
            [$given, $surname] = GedcomIndividual::splitNameValue($cluster['name']);

            $score = Normalize::nameSimilarity(
                $person['given'] ?? '',
                $person['surname'] ?? '',
                $given,
                $surname,
            );

            if ($score < self::MIN_SCORE) {
                continue;
            }

            $scored[] = [
                'backend' => $cluster['backend'],
                'id' => $cluster['id'],
                'name' => $cluster['name'],
                'count' => $cluster['count'],
                'score' => round($score, 4),
                'exact' => self::key($given, $surname) === $personKey,
            ];
        }

        usort($scored, static fn (array $a, array $b) => [$b['score'], $b['count']] <=> [$a['score'], $a['count']]);

        // How many photo clusters carry exactly this name
        $exactCount = \count(array_filter($scored, static fn (array $s) => $s['exact']));

        // How many people in the tree carry exactly this name
        $treeCount = $treeNameCounts[$personKey] ?? 1;

        $out = [];
        foreach (\array_slice($scored, 0, $limit) as $index => $candidate) {
            $runnerUp = $scored[$index + 1]['score'] ?? 0.0;

            $out[] = [
                'backend' => $candidate['backend'],
                'id' => $candidate['id'],
                'name' => $candidate['name'],
                'count' => $candidate['count'],
                'score' => $candidate['score'],
                'confidence' => self::confidence(
                    $candidate,
                    exactCount: $exactCount,
                    treeCount: $treeCount,
                    isBest: 0 === $index,
                    gap: $candidate['score'] - $runnerUp,
                ),
            ];
        }

        return $out;
    }

    /**
     * Whether a suggestion may be applied without asking.
     *
     * Only ever true for a single exact name on both sides. Two people who
     * merely share a name are never connected automatically, however good
     * the string match looks.
     *
     * @param list<array{confidence: string, ...}> $suggestions
     */
    public static function isAutoApplicable(array $suggestions): bool
    {
        if (1 !== \count(array_filter(
            $suggestions,
            static fn (array $s) => self::HIGH === $s['confidence'],
        ))) {
            return false;
        }

        return self::HIGH === ($suggestions[0]['confidence'] ?? '');
    }

    /**
     * Count how often each normalized name occurs among a set of people.
     *
     * @param list<array{given: string, surname: string}> $people
     *
     * @return array<string, int>
     */
    public static function nameCounts(array $people): array
    {
        $counts = [];
        foreach ($people as $person) {
            $key = self::key($person['given'] ?? '', $person['surname'] ?? '');
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * @param array{score: float, exact: bool, ...} $candidate
     */
    private static function confidence(
        array $candidate,
        int $exactCount,
        int $treeCount,
        bool $isBest,
        float $gap,
    ): string {
        if (!$isBest) {
            return self::LOW;
        }

        // One person of this name in the photos, one in the tree: the only
        // situation where the name on its own is actually an identity.
        if ($candidate['exact'] && 1 === $exactCount && 1 === $treeCount) {
            return self::HIGH;
        }

        if ($candidate['score'] >= 0.9 && $gap >= 0.12) {
            return self::MEDIUM;
        }

        return self::LOW;
    }

    /**
     * Normalized comparison key of a name.
     */
    private static function key(string $given, string $surname): string
    {
        return Normalize::nameKey($given, $surname);
    }
}
