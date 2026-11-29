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
 * Decides which records of a newly exported GEDCOM are which of the people we
 * already know.
 *
 * The reason this exists at all is that a GEDCOM cross reference is not an
 * identity. Ancestry does not promise that `@I123@` means the same person in
 * the next export, and it carries no persistent per-person identifier that
 * would replace it. So the reconciler works in graded passes and only ever
 * merges when the evidence is clear:
 *
 *   1. a stable identifier the file itself provides (`_UID`, `RFN`, ...)
 *   2. the cross reference remembered from the previous import
 *   3. identity features: name, birth, death, place, sex
 *   4. the same again, now able to see which parents, partners and children
 *      were already matched, repeated until it settles
 *
 * Anything that stays unclear becomes a conflict for the user to decide. It
 * never becomes an automatic merge and never a deletion, because both of
 * those would cost a photo mapping that somebody built by hand.
 */
final class Reconciler
{
    /** Score at or above which two records are considered the same person. */
    public const AUTO_THRESHOLD = 0.86;

    /** The runner up must be this far behind for a match to be automatic. */
    public const AUTO_GAP = 0.10;

    /** Score at or above which a pair is worth asking the user about. */
    public const REVIEW_THRESHOLD = 0.55;

    /**
     * Evidence besides the name that an automatic match needs.
     *
     * Without this, two different people who happen to share a name would be
     * merged, which is the one mistake this whole design exists to avoid.
     */
    public const MIN_CORROBORATION = 2.0;

    /** Weights of the individual pieces of evidence. */
    private const W_NAME = 3.0;
    private const W_BIRTH = 2.5;
    private const W_DEATH = 2.0;
    private const W_PLACE = 1.0;
    private const W_SEX = 0.5;
    private const W_PARENTS = 2.5;
    private const W_CHILDREN = 2.0;
    private const W_SPOUSES = 1.5;

    /**
     * How often the feature pass is repeated.
     *
     * The first round has no relations to go on; each later one can see what
     * the round before it matched, so evidence travels one generation per
     * round along a branch. It stops as soon as a round finds nobody new.
     */
    private const MAX_ROUNDS = 4;

    /** A name this different is never the same person, whatever else agrees. */
    private const NAME_VETO = 0.34;

    /**
     * Score an otherwise good match is capped at when hard facts disagree.
     *
     * This sits deliberately between REVIEW_THRESHOLD and AUTO_THRESHOLD. A
     * contradiction in sex, or a birth year off by years, must never produce
     * an automatic merge; but it must not silently produce a duplicate
     * either, because the likeliest explanation is a correction the
     * researcher made and only a person can tell. So it lands in the band
     * that asks.
     */
    private const VETO_CAP = 0.70;

    /**
     * Work out what a new GEDCOM means for the people we already have.
     *
     * @param list<ExistingPerson> $existing People currently stored for the tree, active and inactive
     */
    public static function reconcile(array $existing, GedcomDocument $doc): ReconcilePlan
    {
        $byId = [];
        foreach ($existing as $person) {
            $byId[$person->id] = $person;
        }

        /** @var array<string, int> $matched incoming xref => person id */
        $matched = [];

        /** @var array<string, string> $matchedBy incoming xref => rule name */
        $matchedBy = [];

        /** @var array<int, string> $takenBy person id => incoming xref */
        $takenBy = [];

        /** @var list<ReconcileConflict> $conflicts */
        $conflicts = [];

        $incoming = $doc->individuals;

        // Pass 1: identifiers the file itself carries. These survive a
        // re-export whatever happens to the cross references.
        self::matchByIdentifier($incoming, $existing, $matched, $matchedBy, $takenBy, $conflicts);

        // Pass 2: the cross reference remembered from the previous import.
        self::matchByXref($incoming, $existing, $matched, $matchedBy, $takenBy);

        // Pass 3 and following: identity features, then the same again with
        // the relations the earlier rounds resolved. Repeating it lets
        // evidence travel up a branch, which is what reaches the oldest
        // generation: a dated child identifies a parent, who then identifies
        // their own parent.
        $index = self::buildIndex($existing);
        for ($round = 1; $round <= self::MAX_ROUNDS; ++$round) {
            $before = \count($matched);

            self::matchByFeatures(
                $doc,
                $byId,
                $index,
                $matched,
                $matchedBy,
                $takenBy,
                $round,
            );

            if ($round > 1 && \count($matched) === $before) {
                break;
            }
        }

        // Whatever is still unmatched and looks close enough to something we
        // know becomes a question rather than a decision.
        [$added, $ambiguous, $protected] = self::classifyRemaining(
            $doc,
            $byId,
            $index,
            $matched,
            $takenBy,
        );
        $conflicts = array_merge($conflicts, $ambiguous);

        // Compare the matched pairs field by field
        $changes = [];
        $reactivated = [];
        foreach ($matched as $xref => $personId) {
            $person = $byId[$personId];
            $record = $incoming[$xref];

            $changes[$xref] = self::diff($person, $record);

            if (!$person->active) {
                // Fall E: someone who had been dropped is in the file again.
                // The mapping was kept all along and becomes live again.
                $reactivated[] = $personId;
            }

            if ($person->hasMapping && self::identityShifted($person, $record)) {
                $conflicts[] = new ReconcileConflict(
                    kind: ReconcileConflict::MAPPING_REVIEW,
                    xref: $xref,
                    personId: $personId,
                    detail: [
                        'was' => ['name' => $person->displayName(), 'life' => $person->lifespan()],
                        'now' => ['name' => $record->displayName(), 'life' => self::lifespan($record)],
                        'fields' => $changes[$xref],
                    ],
                );
            }
        }

        // People who are no longer in the file. They are switched off, never
        // deleted, so their mapping is still there if they come back.
        $deactivated = [];
        foreach ($existing as $person) {
            if (isset($takenBy[$person->id]) || !$person->active) {
                continue;
            }

            // Someone who is a candidate in an open question stays visible
            // until the user has answered it.
            if (isset($protected[$person->id])) {
                continue;
            }

            $deactivated[] = $person->id;

            if ($person->hasMapping) {
                $conflicts[] = new ReconcileConflict(
                    kind: ReconcileConflict::REMOVED_MAPPED,
                    personId: $person->id,
                    detail: [
                        'name' => $person->displayName(),
                        'life' => $person->lifespan(),
                    ],
                );
            }
        }

        return new ReconcilePlan(
            matched: $matched,
            matchedBy: $matchedBy,
            added: $added,
            deactivated: $deactivated,
            reactivated: $reactivated,
            changes: $changes,
            conflicts: $conflicts,
        );
    }

    /**
     * Score how likely it is that a stored person and a GEDCOM record are the
     * same human being.
     *
     * @param array<int, ExistingPerson> $byId
     * @param array<string, int>         $matched
     *
     * @return array{score: float, corroboration: float, reasons: list<string>}
     */
    public static function score(
        ExistingPerson $person,
        GedcomIndividual $record,
        GedcomDocument $doc,
        array $byId,
        array $matched,
        bool $useRelations,
    ): array {
        $name = Normalize::nameSimilarity(
            $record->given,
            $record->surname,
            $person->given,
            $person->surname,
        );

        // Different names are never merged automatically, full stop.
        if ($name < self::NAME_VETO) {
            return ['score' => 0.0, 'corroboration' => 0.0, 'reasons' => []];
        }

        $weighted = self::W_NAME * $name;
        $total = self::W_NAME;
        $corroboration = 0.0;
        $reasons = [];
        $veto = false;

        $birth = GedcomDate::similarity($record->birth->date, $person->birth);
        if (null !== $birth) {
            $weighted += self::W_BIRTH * $birth;
            $total += self::W_BIRTH;

            if ($birth >= 0.6) {
                $corroboration += self::W_BIRTH;
                $reasons[] = 'birth';
            } elseif ($birth <= 0.0) {
                $veto = true;
            }
        }

        $death = GedcomDate::similarity($record->death->date, $person->death);
        if (null !== $death) {
            $weighted += self::W_DEATH * $death;
            $total += self::W_DEATH;

            if ($death >= 0.6) {
                $corroboration += self::W_DEATH;
                $reasons[] = 'death';
            } elseif ($death <= 0.0) {
                $veto = true;
            }
        }

        $place = self::placeSimilarity($record->birth->placeNorm(), Normalize::place($person->birthPlace));
        if (null !== $place) {
            $weighted += self::W_PLACE * $place;
            $total += self::W_PLACE;

            if ($place >= 0.8) {
                $corroboration += self::W_PLACE;
                $reasons[] = 'birth place';
            }
        }

        if ('' !== $record->sex && '' !== $person->sex) {
            $same = $record->sex === $person->sex;
            $weighted += self::W_SEX * ($same ? 1.0 : 0.0);
            $total += self::W_SEX;

            if (!$same) {
                $veto = true;
            }
        }

        if ($useRelations) {
            $parents = self::relationSimilarity(
                $doc->parentsOf($record->xref),
                $person->parentIds,
                $matched,
            );
            if (null !== $parents) {
                $weighted += self::W_PARENTS * $parents;
                $total += self::W_PARENTS;

                if ($parents >= 0.5) {
                    $corroboration += self::W_PARENTS;
                    $reasons[] = 'parents';
                }
            }

            // Children matter most for the oldest generation of a tree, who
            // typically have no dates, no parents, and a partner who is just
            // as bare. Their children are often the only thing that says who
            // they are, so leaving this out strands exactly the people at the
            // top of every family.
            $children = self::relationSimilarity(
                $doc->childrenOf($record->xref),
                $person->childIds,
                $matched,
            );
            if (null !== $children) {
                $weighted += self::W_CHILDREN * $children;
                $total += self::W_CHILDREN;

                if ($children >= 0.5) {
                    $corroboration += self::W_CHILDREN;
                    $reasons[] = 'children';
                }
            }

            $spouses = self::relationSimilarity(
                $doc->spousesOf($record->xref),
                $person->spouseIds,
                $matched,
            );
            if (null !== $spouses) {
                $weighted += self::W_SPOUSES * $spouses;
                $total += self::W_SPOUSES;

                if ($spouses >= 0.5) {
                    $corroboration += self::W_SPOUSES;
                    $reasons[] = 'partner';
                }
            }
        }

        $score = $total > 0.0 ? $weighted / $total : 0.0;

        // A hard disagreement keeps the pair out of automatic territory but
        // still lets it surface as a question.
        if ($veto) {
            $score = min($score, self::VETO_CAP);
        }

        return [
            'score' => round($score, 4),
            'corroboration' => $corroboration,
            'reasons' => $reasons,
        ];
    }

    /**
     * Pass 1: match on identifiers the file provides.
     *
     * @param array<string, GedcomIndividual> $incoming
     * @param list<ExistingPerson>            $existing
     * @param array<string, int>              $matched
     * @param array<string, string>           $matchedBy
     * @param array<int, string>              $takenBy
     * @param list<ReconcileConflict>         $conflicts
     */
    private static function matchByIdentifier(
        array $incoming,
        array $existing,
        array &$matched,
        array &$matchedBy,
        array &$takenBy,
        array &$conflicts,
    ): void {
        /** @var array<string, list<int>> $index */
        $index = [];
        foreach ($existing as $person) {
            foreach ($person->identifiers as $id) {
                $index[self::idKey($id)][] = $person->id;
            }
        }

        // A record may only claim an identifier that exactly one person holds
        /** @var array<string, list<string>> $claims */
        $claims = [];
        foreach ($incoming as $xref => $record) {
            foreach ($record->identifiers as $id) {
                $claims[self::idKey($id)][] = $xref;
            }
        }

        foreach ($claims as $key => $xrefs) {
            $xrefs = array_values(array_unique($xrefs));

            if (\count($xrefs) > 1) {
                // Two people in the file with the same identifier: the file is
                // wrong, so we trust none of them and fall through to features.
                $conflicts[] = new ReconcileConflict(
                    kind: ReconcileConflict::DUPLICATE_ID,
                    detail: ['identifier' => $key, 'xrefs' => $xrefs],
                );

                continue;
            }

            $candidates = array_values(array_unique($index[$key] ?? []));
            if (1 !== \count($candidates)) {
                continue;
            }

            $xref = $xrefs[0] ?? null;
            $personId = $candidates[0];
            if (null === $xref) {
                continue;
            }

            if (isset($matched[$xref]) || isset($takenBy[$personId])) {
                continue;
            }

            $matched[$xref] = $personId;
            $matchedBy[$xref] = 'identifier';
            $takenBy[$personId] = $xref;
        }
    }

    /**
     * Pass 2: match on the cross reference remembered from last time.
     *
     * @param array<string, GedcomIndividual> $incoming
     * @param list<ExistingPerson>            $existing
     * @param array<string, int>              $matched
     * @param array<string, string>           $matchedBy
     * @param array<int, string>              $takenBy
     */
    private static function matchByXref(
        array $incoming,
        array $existing,
        array &$matched,
        array &$matchedBy,
        array &$takenBy,
    ): void {
        /** @var array<string, list<int>> $index */
        $index = [];
        foreach ($existing as $person) {
            if (null !== $person->xref) {
                $index[$person->xref][] = $person->id;
            }
        }

        foreach ($incoming as $xref => $record) {
            if (isset($matched[$xref])) {
                continue;
            }

            $candidates = array_values(array_filter(
                $index[$xref] ?? [],
                static fn (int $id) => !isset($takenBy[$id]),
            ));

            if (1 !== \count($candidates)) {
                continue;
            }

            $matched[$xref] = $candidates[0];
            $matchedBy[$xref] = 'xref';
            $takenBy[$candidates[0]] = $xref;
        }
    }

    /**
     * Passes 3 and 4: match on identity features.
     *
     * Pairs are scored, sorted by score and assigned greedily, so the best
     * evidence in the whole tree wins rather than whichever record happened
     * to be looked at first.
     *
     * @param array<int, ExistingPerson> $byId
     * @param array<string, list<int>>   $index
     * @param array<string, int>         $matched
     * @param array<string, string>      $matchedBy
     * @param array<int, string>         $takenBy
     */
    private static function matchByFeatures(
        GedcomDocument $doc,
        array $byId,
        array $index,
        array &$matched,
        array &$matchedBy,
        array &$takenBy,
        int $round,
    ): void {
        $pairs = self::candidatePairs($doc, $byId, $index, $matched, $takenBy, $round > 1);

        // Best evidence first
        usort($pairs, static fn (array $a, array $b) => $b['score'] <=> $a['score']);

        // Runner up per record and per person, for the gap rule
        $bestOtherForXref = [];
        $bestOtherForPerson = [];
        foreach ($pairs as $pair) {
            $bestOtherForXref[$pair['xref']][] = $pair['score'];
            $bestOtherForPerson[$pair['id']][] = $pair['score'];
        }

        foreach ($pairs as $pair) {
            $xref = $pair['xref'];
            $personId = $pair['id'];

            if (isset($matched[$xref]) || isset($takenBy[$personId])) {
                continue;
            }

            if ($pair['score'] < self::AUTO_THRESHOLD) {
                continue;
            }

            // The name alone is never enough
            if ($pair['corroboration'] < self::MIN_CORROBORATION) {
                continue;
            }

            $runnerUp = max(
                self::secondBest($bestOtherForXref[$xref] ?? [], $pair['score']),
                self::secondBest($bestOtherForPerson[$personId] ?? [], $pair['score']),
            );

            if ($pair['score'] - $runnerUp < self::AUTO_GAP) {
                continue; // two equally good readings: not our decision
            }

            $matched[$xref] = $personId;
            $matchedBy[$xref] = 1 === $round ? 'identity' : 'relations';
            $takenBy[$personId] = $xref;
        }
    }

    /**
     * Turn everything still unmatched into new people and open questions.
     *
     * @param array<int, ExistingPerson> $byId
     * @param array<string, list<int>>   $index
     * @param array<string, int>         $matched
     * @param array<int, string>         $takenBy
     *
     * @return array{0: list<string>, 1: list<ReconcileConflict>, 2: array<int, true>}
     */
    private static function classifyRemaining(
        GedcomDocument $doc,
        array $byId,
        array $index,
        array $matched,
        array $takenBy,
    ): array {
        $pairs = self::candidatePairs($doc, $byId, $index, $matched, $takenBy, true);

        /** @var array<string, list<array{id: int, score: float, name: string}>> $near */
        $near = [];
        foreach ($pairs as $pair) {
            if ($pair['score'] < self::REVIEW_THRESHOLD) {
                continue;
            }

            $near[$pair['xref']][] = [
                'id' => $pair['id'],
                'score' => $pair['score'],
                'name' => $byId[$pair['id']]->displayName(),
            ];
        }

        $added = [];
        $conflicts = [];
        $protected = [];

        foreach ($doc->individuals as $xref => $record) {
            if (isset($matched[$xref])) {
                continue;
            }

            // The record is imported either way, so the tree is complete
            $added[] = $xref;

            $candidates = $near[$xref] ?? [];
            if ([] === $candidates) {
                continue;
            }

            usort($candidates, static fn (array $a, array $b) => $b['score'] <=> $a['score']);
            $candidates = \array_slice($candidates, 0, 5);

            foreach ($candidates as $candidate) {
                $protected[$candidate['id']] = true;
            }

            $conflicts[] = new ReconcileConflict(
                kind: ReconcileConflict::AMBIGUOUS,
                xref: $xref,
                candidates: $candidates,
                detail: [
                    'name' => $record->displayName(),
                    'life' => self::lifespan($record),
                    'mapped' => array_values(array_filter(
                        array_map(
                            static fn (array $c) => $byId[$c['id']]->hasMapping ? $c['id'] : null,
                            $candidates,
                        ),
                    )),
                ],
            );
        }

        return [$added, $conflicts, $protected];
    }

    /**
     * Score every plausible pair of an unmatched record and an unmatched person.
     *
     * Candidates come from buckets rather than from a full cross product, so
     * a tree with thousands of people stays cheap to import.
     *
     * @param array<int, ExistingPerson> $byId
     * @param array<string, list<int>>   $index
     * @param array<string, int>         $matched
     * @param array<int, string>         $takenBy
     *
     * @return list<array{xref: string, id: int, score: float, corroboration: float, reasons: list<string>}>
     */
    private static function candidatePairs(
        GedcomDocument $doc,
        array $byId,
        array $index,
        array $matched,
        array $takenBy,
        bool $useRelations,
    ): array {
        $pairs = [];

        foreach ($doc->individuals as $xref => $record) {
            if (isset($matched[$xref])) {
                continue;
            }

            $keys = [
                'name:'.$record->nameKey(),
                'sur:'.Normalize::cologne($record->surname),
            ];

            // Someone whose surname changed, e.g. by marriage, is still found
            // through the given name together with the birth year.
            if (null !== $record->birth->date->year) {
                $keys[] = 'gy:'.Normalize::cologne($record->given).':'.$record->birth->date->year;
            }

            $ids = [];
            foreach ($keys as $key) {
                foreach ($index[$key] ?? [] as $id) {
                    $ids[$id] = true;
                }
            }

            foreach (array_keys($ids) as $id) {
                if (isset($takenBy[$id])) {
                    continue;
                }

                $result = self::score($byId[$id], $record, $doc, $byId, $matched, $useRelations);
                if ($result['score'] < self::REVIEW_THRESHOLD) {
                    continue;
                }

                $pairs[] = [
                    'xref' => $xref,
                    'id' => $id,
                    'score' => $result['score'],
                    'corroboration' => $result['corroboration'],
                    'reasons' => $result['reasons'],
                ];
            }
        }

        return $pairs;
    }

    /**
     * Bucket the stored people by the keys a candidate search uses.
     *
     * @param list<ExistingPerson> $existing
     *
     * @return array<string, list<int>>
     */
    private static function buildIndex(array $existing): array
    {
        $index = [];

        foreach ($existing as $person) {
            $index['name:'.$person->nameKey()][] = $person->id;
            $index['sur:'.Normalize::cologne($person->surname)][] = $person->id;

            if (null !== $person->birth->year) {
                $index['gy:'.Normalize::cologne($person->given).':'.$person->birth->year][] = $person->id;

                // Also index the neighbouring years, so a corrected birth year
                // still lands in the same bucket.
                foreach ([-1, 1] as $offset) {
                    $index['gy:'.Normalize::cologne($person->given).':'.($person->birth->year + $offset)][] = $person->id;
                }
            }
        }

        return $index;
    }

    /**
     * Overlap of two sets of relatives, one given as GEDCOM cross references
     * and one as stored person ids, joined through the matches so far.
     *
     * @param list<string>       $recordXrefs
     * @param list<int>          $personIds
     * @param array<string, int> $matched
     */
    private static function relationSimilarity(array $recordXrefs, array $personIds, array $matched): ?float
    {
        if ([] === $recordXrefs || [] === $personIds) {
            return null;
        }

        $mapped = [];
        foreach ($recordXrefs as $xref) {
            if (isset($matched[$xref])) {
                $mapped[] = $matched[$xref];
            }
        }

        if ([] === $mapped) {
            return null; // none of the relatives is known yet: says nothing
        }

        $common = \count(array_intersect($mapped, $personIds));

        return $common / min(\count($mapped), \count($personIds));
    }

    /**
     * Similarity of two normalized place names, or null if either is missing.
     */
    private static function placeSimilarity(string $a, string $b): ?float
    {
        if ('' === $a || '' === $b) {
            return null;
        }

        if ($a === $b) {
            return 1.0;
        }

        // "Hamburg" against "Hamburg Altona": the same place, told in more
        // or less detail.
        if (str_contains($a, $b) || str_contains($b, $a)) {
            return 0.8;
        }

        $tokensA = explode(' ', $a);
        $tokensB = explode(' ', $b);
        $common = \count(array_intersect($tokensA, $tokensB));

        return $common > 0 ? 0.5 : 0.0;
    }

    /**
     * The best score in the list that is not the pair being considered.
     *
     * @param list<float> $scores
     */
    private static function secondBest(array $scores, float $own): float
    {
        rsort($scores);

        foreach ($scores as $score) {
            if ($score < $own) {
                return $score;
            }
        }

        // Several pairs share the top score, which is exactly the situation
        // the gap rule has to catch.
        return \count($scores) > 1 ? $own : 0.0;
    }

    /**
     * Which stored fields a matched record would change.
     *
     * @return list<string>
     */
    private static function diff(ExistingPerson $person, GedcomIndividual $record): array
    {
        $changed = [];

        $compare = [
            'given_name' => [$person->given, $record->given],
            'surname' => [$person->surname, $record->surname],
            'sex' => [$person->sex, $record->sex],
            'birth_date' => [$person->birth->raw, $record->birth->date->raw],
            'birth_place' => [$person->birthPlace, $record->birth->place],
            'death_date' => [$person->death->raw, $record->death->date->raw],
            'death_place' => [$person->deathPlace, $record->death->place],
        ];

        foreach ($compare as $field => [$before, $after]) {
            if (trim($before) !== trim($after)) {
                $changed[] = $field;
            }
        }

        if ($person->xref !== $record->xref) {
            $changed[] = 'xref';
        }

        return $changed;
    }

    /**
     * Whether a matched person changed enough to be worth a second look at
     * its photo mapping.
     *
     * Adding a middle name or correcting a year by one does not qualify; that
     * is normal upkeep of a tree and is exactly what must *not* disturb an
     * existing mapping.
     */
    private static function identityShifted(ExistingPerson $person, GedcomIndividual $record): bool
    {
        // A different surname is worth a look, unless it is only a spelling
        // variant of the same name.
        $surname = Normalize::tokenSetSimilarity(
            Normalize::nameTokens($person->surname),
            Normalize::nameTokens($record->surname),
            true,
        );
        if (null !== $surname && $surname < 0.8) {
            return true;
        }

        // A different first given name means a different person to a reader,
        // even when everything else lines up.
        $first = static fn (string $value) => Normalize::nameTokens($value)[0] ?? '';
        if ('' !== $first($person->given) && '' !== $first($record->given)
            && $first($person->given) !== $first($record->given)) {
            return true;
        }

        // More than a small correction of the birth year
        $before = $person->birth->year;
        $after = $record->birth->date->year;

        return null !== $before && null !== $after && abs($before - $after) > 2;
    }

    /**
     * Life span of an incoming record, for conflict messages.
     */
    private static function lifespan(GedcomIndividual $record): string
    {
        $birth = $record->birth->date->yearString();
        $death = $record->death->date->yearString();

        return ('' === $birth && '' === $death) ? '' : trim("{$birth} – {$death}");
    }

    /**
     * Comparison key of an identifier.
     *
     * @param array{kind: string, value: string} $id
     */
    private static function idKey(array $id): string
    {
        return strtoupper($id['kind']).'|'.mb_strtolower(trim($id['value']));
    }
}
