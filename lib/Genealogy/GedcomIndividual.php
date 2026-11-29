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
 * One INDI record, reduced to what the tree and the matching need.
 */
final class GedcomIndividual
{
    /**
     * Identifier tags that are stable enough to match on directly.
     *
     * `_APID` is deliberately absent: it identifies an Ancestry *source
     * citation*, not a person, and two people can cite the same record, so
     * matching on it would merge unrelated people.
     */
    public const ID_TAGS = ['_UID', 'UID', 'RFN', 'AFN', '_FID', 'RIN', 'REFN'];

    /**
     * @param string                                   $xref        Cross reference in this file, e.g. "I123"
     * @param list<array{kind: string, value: string}> $identifiers Stable identifiers found in the record
     * @param list<array{xref: string, pedi: string}>  $famc        Families this person is a child of
     * @param list<string>                             $fams        Families this person is a spouse in
     * @param array<string, mixed>                     $extra       Everything else worth showing in the UI
     */
    public function __construct(
        public readonly string $xref,
        public readonly string $given,
        public readonly string $surname,
        public readonly string $nameFull,
        public readonly string $sex,
        public readonly GedcomEvent $birth,
        public readonly GedcomEvent $death,
        public readonly array $identifiers = [],
        public readonly array $famc = [],
        public readonly array $fams = [],
        public readonly array $extra = [],
    ) {}

    /**
     * Build an individual from its record node.
     */
    public static function from(GedcomNode $record): self
    {
        [$given, $surname, $full, $aka] = self::readNames($record);

        $birth = GedcomEvent::from($record->child('BIRT'));
        $death = GedcomEvent::from($record->child('DEAT'));

        // Fall back to the christening and burial when birth and death are
        // not recorded; for older generations these are often all there is.
        if ($birth->isEmpty()) {
            $birth = GedcomEvent::from($record->child('CHR') ?? $record->child('BAPM'));
        }
        if ($death->isEmpty()) {
            $death = GedcomEvent::from($record->child('BURI'));
        }

        $famc = [];
        foreach ($record->all('FAMC') as $node) {
            if ($xref = GedcomNode::pointer($node->value)) {
                $famc[] = ['xref' => $xref, 'pedi' => strtolower($node->value('PEDI') ?? '')];
            }
        }

        $fams = [];
        foreach ($record->all('FAMS') as $node) {
            if ($xref = GedcomNode::pointer($node->value)) {
                $fams[] = $xref;
            }
        }

        return new self(
            xref: (string) $record->xref,
            given: $given,
            surname: $surname,
            nameFull: $full,
            sex: self::readSex($record),
            birth: $birth,
            death: $death,
            identifiers: self::readIdentifiers($record),
            famc: $famc,
            fams: array_values(array_unique($fams)),
            extra: self::readExtra($record, $aka),
        );
    }

    /**
     * Normalized name key, used as a matching bucket.
     */
    public function nameKey(): string
    {
        return Normalize::nameKey($this->given, $this->surname);
    }

    /**
     * Display name, e.g. "Karl Friedrich Pohle".
     */
    public function displayName(): string
    {
        $name = trim("{$this->given} {$this->surname}");

        return '' !== $name ? $name : ($this->nameFull ?: $this->xref);
    }

    /**
     * Split "Karl Friedrich /Pohle/ Jr" into given and surname parts.
     *
     * @return array{0: string, 1: string}
     */
    public static function splitNameValue(string $value): array
    {
        if (preg_match('#^(.*?)/([^/]*)/(.*)$#u', $value, $m)) {
            return [trim($m[1]), trim($m[2])];
        }

        // No slashes: assume the last token is the surname, which is what
        // most exporters mean when they omit the markers.
        $parts = preg_split('/\s+/u', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (\count($parts) < 2) {
            return [trim($value), ''];
        }

        $surname = (string) array_pop($parts);

        return [implode(' ', $parts), $surname];
    }

    /**
     * Read the primary name, and any further names as "also known as".
     *
     * @return array{0: string, 1: string, 2: string, 3: list<string>}
     */
    private static function readNames(GedcomNode $record): array
    {
        $names = $record->all('NAME');
        if ([] === $names) {
            return ['', '', '', []];
        }

        $primary = $names[0];

        // The value carries the surname between slashes; subordinate GIVN and
        // SURN take precedence when the exporter wrote them.
        $full = trim($primary->value);
        $given = trim($primary->value('GIVN') ?? '');
        $surname = trim($primary->value('SURN') ?? '');

        if ('' === $given || '' === $surname) {
            [$vGiven, $vSurname] = self::splitNameValue($full);
            $given = '' !== $given ? $given : $vGiven;
            $surname = '' !== $surname ? $surname : $vSurname;
        }

        $full = trim(str_replace('/', '', $full));
        if ('' === $full) {
            $full = trim("{$given} {$surname}");
        }

        $aka = [];
        foreach (\array_slice($names, 1) as $other) {
            $value = trim(str_replace('/', '', $other->value));
            if ('' !== $value) {
                $aka[] = $value;
            }
        }

        // Married and birth names are separate tags in some exports
        foreach (['_MARNM', '_AKA', '_BIRTHNM'] as $tag) {
            foreach ($primary->values($tag) as $value) {
                $aka[] = trim(str_replace('/', '', $value));
            }
        }

        return [$given, $surname, $full, array_values(array_unique(array_filter($aka)))];
    }

    private static function readSex(GedcomNode $record): string
    {
        $sex = strtoupper(trim($record->value('SEX') ?? ''));

        return \in_array($sex, ['M', 'F'], true) ? $sex : '';
    }

    /**
     * Collect the stable identifiers of a record.
     *
     * @return list<array{kind: string, value: string}>
     */
    private static function readIdentifiers(GedcomNode $record): array
    {
        $ids = [];
        $seen = [];

        foreach (self::ID_TAGS as $tag) {
            foreach ($record->values($tag) as $value) {
                $value = trim($value);
                if ('' === $value || \strlen($value) > 191) {
                    continue;
                }

                $key = "{$tag}\0".mb_strtolower($value);
                if (isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $ids[] = ['kind' => $tag, 'value' => $value];
            }
        }

        return $ids;
    }

    /**
     * Collect the extra fields worth keeping for display.
     *
     * @param list<string> $aka
     *
     * @return array<string, mixed>
     */
    private static function readExtra(GedcomNode $record, array $aka): array
    {
        $extra = [];

        if ([] !== $aka) {
            $extra['aka'] = $aka;
        }

        if ($occupation = $record->value('OCCU')) {
            $extra['occupation'] = mb_substr($occupation, 0, 255);
        }

        if ($religion = $record->value('RELI')) {
            $extra['religion'] = mb_substr($religion, 0, 255);
        }

        // Residences give the tree a sense of place even without photos
        $residences = [];
        foreach ($record->all('RESI') as $node) {
            $event = GedcomEvent::from($node);
            if (!$event->isEmpty()) {
                $residences[] = array_filter([
                    'date' => $event->date->raw,
                    'place' => $event->place,
                ]);
            }
        }
        if ([] !== $residences) {
            $extra['residences'] = \array_slice($residences, 0, 10);
        }

        // Christening and burial are kept when they are not already the
        // stand-in for a missing birth or death.
        foreach (['CHR' => 'christening', 'BURI' => 'burial', 'BAPM' => 'baptism'] as $tag => $key) {
            $event = GedcomEvent::from($record->child($tag));
            if (!$event->isEmpty()) {
                $extra[$key] = array_filter(['date' => $event->date->raw, 'place' => $event->place]);
            }
        }

        $note = $record->value('NOTE');
        if (null !== $note && !str_starts_with($note, '@')) {
            $extra['note'] = mb_substr($note, 0, 2000);
        }

        // Ancestry marks the profile photo it shows on the person page
        if ($photo = $record->value('_PHOTO')) {
            $extra['photo_ref'] = $photo;
        }

        if ($changed = $record->child('CHAN')?->value('DATE')) {
            $extra['changed'] = $changed;
        }

        return $extra;
    }
}
