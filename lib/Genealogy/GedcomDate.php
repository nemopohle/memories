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
 * A GEDCOM DATE value, reduced to the parts we can compare.
 *
 * Genealogical dates are frequently approximate ("ABT 1924"), partial
 * ("MAR 1931") or a range ("BET 1930 AND 1935"). Matching therefore never
 * compares the raw string; it compares the year, and the month and day only
 * when both sides have them. The raw value is kept for display, so nothing
 * the researcher wrote is lost.
 */
final class GedcomDate
{
    /** Qualifiers that mark a date as approximate rather than exact. */
    public const APPROXIMATE = ['ABT', 'EST', 'CAL', 'BEF', 'AFT', 'BET', 'FROM', 'TO', 'INT'];

    private const MONTHS = [
        'JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6,
        'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12,
        // Written out, and the German forms some exporters produce
        'JANUARY' => 1, 'FEBRUARY' => 2, 'MARCH' => 3, 'APRIL' => 4, 'JUNE' => 6,
        'JULY' => 7, 'AUGUST' => 8, 'SEPTEMBER' => 9, 'OCTOBER' => 10,
        'NOVEMBER' => 11, 'DECEMBER' => 12,
        'JANUAR' => 1, 'FEBRUAR' => 2, 'MÄRZ' => 3, 'MAERZ' => 3, 'MAI' => 5,
        'JUNI' => 6, 'JULI' => 7, 'OKT' => 10, 'OKTOBER' => 10, 'DEZ' => 12,
        'DEZEMBER' => 12, 'MRZ' => 3,
    ];

    private function __construct(
        public readonly string $raw,
        public readonly ?int $year = null,
        public readonly ?int $month = null,
        public readonly ?int $day = null,
        public readonly string $modifier = '',
        public readonly ?int $yearEnd = null,
    ) {}

    /**
     * Parse a GEDCOM date value. Never throws; an unreadable value simply
     * yields a date with no parts, which matching then ignores.
     */
    public static function parse(?string $value): self
    {
        $raw = trim((string) $value);
        if ('' === $raw) {
            return new self('');
        }

        // Drop an explicit calendar escape, e.g. "@#DGREGORIAN@ 12 MAR 1931".
        // Non-Gregorian calendars are kept as raw text only.
        $work = trim((string) preg_replace('/@#D([A-Z_]+)@/u', '', $raw));

        $modifier = '';
        $yearEnd = null;

        // Interpreted dates carry the real value in parentheses
        if (preg_match('/^INT\s+(.*?)(?:\s*\((.*)\))?$/iu', $work, $m)) {
            $modifier = 'INT';
            $work = trim($m[1]);
        }

        // Ranges and periods: take the start for ordering, keep the end year
        if (preg_match('/^(BET|BTW)\s+(.+?)\s+AND\s+(.+)$/iu', $work, $m)) {
            $modifier = 'BET';
            $yearEnd = self::parse($m[3])->year;
            $work = trim($m[2]);
        } elseif (preg_match('/^FROM\s+(.+?)\s+TO\s+(.+)$/iu', $work, $m)) {
            $modifier = 'FROM';
            $yearEnd = self::parse($m[2])->year;
            $work = trim($m[1]);
        } elseif (preg_match('/^(ABT|EST|CAL|BEF|AFT|FROM|TO|ABOUT|CIRCA|CA)\.?\s+(.+)$/iu', $work, $m)) {
            $modifier = strtoupper($m[1]);
            $modifier = match ($modifier) {
                'ABOUT', 'CIRCA', 'CA' => 'ABT',
                default => $modifier,
            };
            $work = trim($m[2]);
        }

        // A purely textual date, e.g. "(vor dem Krieg)"
        if (str_starts_with($work, '(')) {
            return new self($raw, modifier: $modifier ?: 'TEXT');
        }

        [$year, $month, $day] = self::parseParts($work);

        return new self($raw, $year, $month, $day, $modifier, $yearEnd);
    }

    /**
     * Whether the date carries no usable parts at all.
     */
    public function isEmpty(): bool
    {
        return null === $this->year && '' === $this->raw;
    }

    /**
     * Whether the date is qualified as approximate or a range.
     */
    public function isApproximate(): bool
    {
        return '' !== $this->modifier && \in_array($this->modifier, self::APPROXIMATE, true);
    }

    /**
     * Sortable key of the date: YYYYMMDD with unknown parts as zero.
     */
    public function sortKey(): int
    {
        return ($this->year ?? 0) * 10000 + ($this->month ?? 0) * 100 + ($this->day ?? 0);
    }

    /**
     * The year for display, e.g. "1924" or "um 1924".
     */
    public function yearString(): string
    {
        return null !== $this->year ? (string) $this->year : '';
    }

    /**
     * Compare two dates for identity matching.
     *
     * The result is a similarity between 0 and 1, or null when either side has
     * no year at all and the comparison therefore says nothing.
     */
    public static function similarity(self $a, self $b): ?float
    {
        if (null === $a->year || null === $b->year) {
            return null;
        }

        $delta = abs($a->year - $b->year);

        // A corrected year (1923 -> 1924) must not break recognition, so a
        // small difference still counts as a good, if not perfect, match.
        $score = match (true) {
            0 === $delta => 1.0,
            1 === $delta => 0.85,
            2 === $delta => 0.6,
            $delta <= 5 => 0.25,
            default => 0.0,
        };

        // Day and month agreement is strong evidence; a full mismatch of an
        // otherwise complete date is strong evidence against.
        if (null !== $a->month && null !== $b->month) {
            if ($a->month === $b->month) {
                $score = min(1.0, $score + 0.05);

                if (null !== $a->day && null !== $b->day) {
                    $score = $a->day === $b->day
                        ? min(1.0, $score + 0.05)
                        : max(0.0, $score - 0.15);
                }
            } elseif (0 === $delta) {
                $score = 0.7; // same year, different month
            }
        }

        return $score;
    }

    /**
     * Split a plain date into year, month and day.
     *
     * @return array{0: null|int, 1: null|int, 2: null|int}
     */
    private static function parseParts(string $work): array
    {
        $year = null;
        $month = null;
        $day = null;

        // Dual years of the Julian/Gregorian transition: "1731/32"
        $work = (string) preg_replace('#^(.*?)(\d{4})/\d{1,4}(.*)$#u', '$1$2$3', $work);

        $tokens = preg_split('/[\s.,\-\/]+/u', $work, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($tokens as $token) {
            $upper = mb_strtoupper($token, 'UTF-8');

            if (isset(self::MONTHS[$upper])) {
                $month ??= self::MONTHS[$upper];

                continue;
            }

            if (!ctype_digit($token)) {
                continue;
            }

            $number = (int) $token;

            // Four digits is always the year; Ancestry writes DD MMM YYYY
            if (\strlen($token) >= 3 || $number > 31) {
                $year ??= $number;

                continue;
            }

            if (null === $day && $number >= 1 && $number <= 31) {
                $day = $number;

                continue;
            }

            if (null === $month && $number >= 1 && $number <= 12) {
                $month = $number;
            }
        }

        // A day without a month tells us nothing we can compare
        if (null === $month) {
            $day = null;
        }

        // Guard against nonsense that would poison the comparison
        if (null !== $year && ($year < 1 || $year > 2400)) {
            $year = null;
        }

        return [$year, $month, $day];
    }
}
