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
 * Minimal ANSEL to UTF-8 conversion.
 *
 * ANSEL is the default character set of GEDCOM 5.5 and is still emitted by
 * older desktop programs. PHP has no iconv converter for it, so the small
 * part that actually matters for European names is implemented here: the
 * single byte letters above 0x7F and the combining diacritics, which ANSEL
 * writes *before* the letter they belong to.
 */
final class Ansel
{
    /** Standalone characters in the upper half of the ANSEL table. */
    private const CHARS = [
        0xA1 => 'Ł', 0xA2 => 'Ø', 0xA3 => 'Đ', 0xA4 => 'Þ', 0xA5 => 'Æ',
        0xA6 => 'Œ', 0xA7 => 'ʹ', 0xA8 => '·', 0xA9 => '♭', 0xAA => '®',
        0xAB => '±', 0xAC => 'Ơ', 0xAD => 'Ư', 0xAE => 'ʼ', 0xB0 => 'ʻ',
        0xB1 => 'ł', 0xB2 => 'ø', 0xB3 => 'đ', 0xB4 => 'þ', 0xB5 => 'æ',
        0xB6 => 'œ', 0xB7 => 'ʺ', 0xB8 => 'ı', 0xB9 => '£', 0xBA => 'ð',
        0xBC => 'ơ', 0xBD => 'ư', 0xC0 => '°', 0xC1 => 'ℓ', 0xC2 => '℗',
        0xC3 => '©', 0xC4 => '♯', 0xC5 => '¿', 0xC6 => '¡',
    ];

    /** Combining marks; in ANSEL these precede their base letter. */
    private const COMBINING = [
        0xE0 => "\u{0309}", 0xE1 => "\u{0300}", 0xE2 => "\u{0301}", 0xE3 => "\u{0302}",
        0xE4 => "\u{0303}", 0xE5 => "\u{0304}", 0xE6 => "\u{0306}", 0xE7 => "\u{0307}",
        0xE8 => "\u{0308}", 0xE9 => "\u{030C}", 0xEA => "\u{030A}", 0xEB => "\u{FE20}",
        0xEC => "\u{FE21}", 0xED => "\u{0315}", 0xEE => "\u{030B}", 0xEF => "\u{0310}",
        0xF0 => "\u{0327}", 0xF1 => "\u{0328}", 0xF2 => "\u{0323}", 0xF3 => "\u{0324}",
        0xF4 => "\u{0325}", 0xF5 => "\u{0333}", 0xF6 => "\u{0332}", 0xF7 => "\u{0326}",
        0xF8 => "\u{031C}", 0xF9 => "\u{032E}", 0xFA => "\u{FE22}", 0xFB => "\u{FE23}",
        0xFE => "\u{0313}",
    ];

    /**
     * Convert an ANSEL encoded string to UTF-8 (NFC where possible).
     */
    public static function toUtf8(string $input): string
    {
        $out = '';
        $marks = '';
        $length = \strlen($input);

        for ($i = 0; $i < $length; ++$i) {
            $byte = \ord($input[$i]);

            if ($byte < 0x80) {
                $out .= $input[$i].$marks;
                $marks = '';

                continue;
            }

            if (isset(self::COMBINING[$byte])) {
                // Marks are emitted after the base letter in Unicode
                $marks = self::COMBINING[$byte].$marks;

                continue;
            }

            $out .= (self::CHARS[$byte] ?? '?').$marks;
            $marks = '';
        }

        $out .= $marks;

        // Compose the combining marks into precomposed characters, so that
        // "Müller" compares equal however it was written.
        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($out, \Normalizer::FORM_C);
            if (\is_string($normalized)) {
                return $normalized;
            }
        }

        return $out;
    }
}
