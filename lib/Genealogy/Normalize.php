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
 * Normalization helpers for names and places.
 *
 * Everything that is compared during reconciliation goes through here first,
 * so that spelling variants of the same name ("Müller", "Mueller", "MULLER")
 * and of the same place ("Hamburg, Deutschland", "Hamburg, Germany") do not
 * look like different people.
 */
final class Normalize
{
    /** Name prefixes and suffixes that carry no identity. */
    private const NOISE = [
        'dr', 'prof', 'jr', 'sr', 'ii', 'iii', 'iv', 'von', 'van', 'de', 'der',
        'den', 'zu', 'zum', 'la', 'le', 'du', 'di', 'da', 'dos', 'mr', 'mrs',
        'ms', 'herr', 'frau', 'geb',
    ];

    /** Country names that are dropped from places before comparing. */
    private const COUNTRIES = [
        'deutschland', 'germany', 'brd', 'ddr', 'oesterreich', 'austria',
        'schweiz', 'switzerland', 'usa', 'united states', 'polen', 'poland',
    ];

    /**
     * Fold a string for comparison: lower case, umlauts written out, accents
     * removed, punctuation dropped, whitespace collapsed.
     */
    public static function text(?string $value): string
    {
        $value = trim((string) $value);
        if ('' === $value) {
            return '';
        }

        $value = mb_strtolower($value, 'UTF-8');

        // German transliteration has to happen before accents are stripped,
        // otherwise "ü" would become "u" and no longer match "ue".
        $value = strtr($value, [
            'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss',
            'æ' => 'ae', 'ø' => 'oe', 'å' => 'aa', 'œ' => 'oe',
        ]);

        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($value, \Normalizer::FORM_D);
            if (\is_string($decomposed)) {
                $value = (string) preg_replace('/\p{Mn}+/u', '', $decomposed);
            }
        }

        $value = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value);

        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    /**
     * Normalize a personal name to its identity carrying tokens.
     *
     * @return string[]
     */
    public static function nameTokens(?string $value): array
    {
        $tokens = explode(' ', self::text($value));

        $tokens = array_values(array_filter(
            $tokens,
            static fn (string $token) => '' !== $token && !\in_array($token, self::NOISE, true),
        ));

        // A name that is nothing but noise words keeps them, so that "von" as
        // a surname does not disappear entirely.
        if ([] === $tokens) {
            $tokens = array_values(array_filter(explode(' ', self::text($value))));
        }

        return $tokens;
    }

    /**
     * A stable comparison key for a full name, e.g. "pohle|karl friedrich".
     */
    public static function nameKey(?string $given, ?string $surname): string
    {
        return implode(' ', self::nameTokens($surname)).'|'.implode(' ', self::nameTokens($given));
    }

    /**
     * Normalize a place name: fold it and drop the country part.
     */
    public static function place(?string $value): string
    {
        $parts = array_map(self::text(...), explode(',', (string) $value));

        $parts = array_values(array_filter(
            $parts,
            static fn (string $part) => '' !== $part && !\in_array($part, self::COUNTRIES, true),
        ));

        return implode(' ', $parts);
    }

    /**
     * Kölner Phonetik of a token.
     *
     * This is the German counterpart of Soundex and is what makes "Meier",
     * "Meyer" and "Maier" hash alike. It is only ever used as a tie breaker,
     * never on its own, because it is far too coarse to identify a person.
     */
    public static function cologne(string $token): string
    {
        $token = self::text($token);
        if ('' === $token) {
            return '';
        }

        $chars = preg_split('//u', $token, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $length = \count($chars);

        $codes = '';
        for ($i = 0; $i < $length; ++$i) {
            $c = $chars[$i];
            $prev = $chars[$i - 1] ?? '';
            $next = $chars[$i + 1] ?? '';

            $code = match (true) {
                \in_array($c, ['a', 'e', 'i', 'j', 'o', 'u', 'y'], true) => '0',
                'b' === $c => '1',
                'p' === $c => 'h' === $next ? '3' : '1',
                \in_array($c, ['d', 't'], true) => \in_array($next, ['c', 's', 'z'], true) ? '8' : '2',
                \in_array($c, ['f', 'v', 'w'], true) => '3',
                \in_array($c, ['g', 'k', 'q'], true) => '4',
                'c' === $c => self::codeForC($prev, $next, 0 === $i),
                'x' === $c => \in_array($prev, ['c', 'k', 'q'], true) ? '8' : '48',
                'l' === $c => '5',
                \in_array($c, ['m', 'n'], true) => '6',
                'r' === $c => '7',
                \in_array($c, ['s', 'z'], true) => '8',
                'h' === $c => '',
                default => '',
            };

            $codes .= $code;
        }

        // Collapse repeats, then drop the zeros except a leading one
        $codes = (string) preg_replace('/(.)\1+/', '$1', $codes);
        $head = substr($codes, 0, 1);
        $tail = str_replace('0', '', substr($codes, 1));

        return $head.$tail;
    }

    /**
     * Similarity of two personal names between 0 and 1.
     *
     * The surname dominates; given names are compared as sets so that adding
     * a middle name ("Karl" -> "Karl Friedrich") stays a very good match,
     * which is exactly what an updated GEDCOM tends to bring.
     */
    public static function nameSimilarity(
        ?string $givenA,
        ?string $surnameA,
        ?string $givenB,
        ?string $surnameB,
    ): float {
        $surname = self::tokenSetSimilarity(self::nameTokens($surnameA), self::nameTokens($surnameB), true);
        $given = self::tokenSetSimilarity(self::nameTokens($givenA), self::nameTokens($givenB), false);

        // No surname on either side: fall back to the given names alone
        if (null === $surname) {
            return $given ?? 0.0;
        }

        if (null === $given) {
            return $surname;
        }

        return 0.55 * $surname + 0.45 * $given;
    }

    /**
     * Compare two token sets, returning null if either side is empty.
     *
     * @param string[] $a
     * @param string[] $b
     * @param bool     $phonetic Allow a phonetic match as a partial hit
     */
    public static function tokenSetSimilarity(array $a, array $b, bool $phonetic): ?float
    {
        if ([] === $a || [] === $b) {
            return null;
        }

        $matched = 0.0;
        $remaining = $b;

        foreach ($a as $token) {
            $best = 0.0;
            $bestKey = null;

            foreach ($remaining as $key => $other) {
                $score = match (true) {
                    $token === $other => 1.0,
                    // An initial standing in for a full given name
                    1 === \strlen($token) && str_starts_with($other, $token) => 0.8,
                    1 === \strlen($other) && str_starts_with($token, $other) => 0.8,
                    $phonetic && '' !== self::cologne($token)
                        && self::cologne($token) === self::cologne($other) => 0.85,
                    default => 0.0,
                };

                if ($score > $best) {
                    $best = $score;
                    $bestKey = $key;
                }
            }

            if (null !== $bestKey && $best > 0.0) {
                $matched += $best;
                unset($remaining[$bestKey]);
            }
        }

        // Divide by the smaller set, so that extra tokens on one side lower
        // the score only mildly: "Karl" against "Karl Friedrich" is 1.0 here
        // and is then damped by the length penalty below.
        $base = $matched / (float) min(\count($a), \count($b));

        $extra = abs(\count($a) - \count($b));
        $penalty = min(0.15, 0.075 * (float) $extra);

        return max(0.0, min(1.0, $base - $penalty));
    }

    /**
     * Kölner Phonetik code for "c", which depends on its neighbours.
     */
    private static function codeForC(string $prev, string $next, bool $first): string
    {
        $frontVowel = \in_array($next, ['a', 'h', 'k', 'o', 'q', 'u', 'x'], true);

        if ($first) {
            return $frontVowel || 'l' === $next || 'r' === $next ? '4' : '8';
        }

        if (\in_array($prev, ['s', 'z'], true)) {
            return '8';
        }

        return $frontVowel ? '4' : '8';
    }
}
