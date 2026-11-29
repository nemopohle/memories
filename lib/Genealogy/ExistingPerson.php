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
 * A genealogical person as it is already stored, seen from the reconciler.
 *
 * `id` is the permanent internal identity: it is created once, it survives
 * every later GEDCOM import, and it is what a photo mapping points at. The
 * GEDCOM cross reference is only ever an attribute of it.
 */
final class ExistingPerson
{
    /**
     * @param list<array{kind: string, value: string}> $identifiers
     * @param list<int>                                $parentIds
     * @param list<int>                                $spouseIds
     * @param list<int>                                $childIds
     */
    public function __construct(
        public readonly int $id,
        public readonly ?string $xref,
        public readonly bool $active,
        public readonly string $given,
        public readonly string $surname,
        public readonly string $sex,
        public readonly GedcomDate $birth,
        public readonly string $birthPlace,
        public readonly GedcomDate $death,
        public readonly string $deathPlace,
        public readonly array $identifiers = [],
        public readonly array $parentIds = [],
        public readonly array $spouseIds = [],
        public readonly array $childIds = [],
        public readonly bool $hasMapping = false,
    ) {}

    /**
     * Build from a database row plus its joined relations.
     *
     * @param array<string, mixed>                     $row
     * @param list<array{kind: string, value: string}> $identifiers
     * @param list<int>                                $parentIds
     * @param list<int>                                $spouseIds
     * @param list<int>                                $childIds
     */
    public static function fromRow(
        array $row,
        array $identifiers = [],
        array $parentIds = [],
        array $spouseIds = [],
        array $childIds = [],
        bool $hasMapping = false,
    ): self {
        return new self(
            id: (int) $row['id'],
            xref: ('' !== (string) ($row['xref'] ?? '')) ? (string) $row['xref'] : null,
            active: (bool) ($row['active'] ?? true),
            given: (string) ($row['given_name'] ?? ''),
            surname: (string) ($row['surname'] ?? ''),
            sex: (string) ($row['sex'] ?? ''),
            birth: GedcomDate::parse((string) ($row['birth_date'] ?? '')),
            birthPlace: (string) ($row['birth_place'] ?? ''),
            death: GedcomDate::parse((string) ($row['death_date'] ?? '')),
            deathPlace: (string) ($row['death_place'] ?? ''),
            identifiers: $identifiers,
            parentIds: $parentIds,
            spouseIds: $spouseIds,
            childIds: $childIds,
            hasMapping: $hasMapping,
        );
    }

    public function nameKey(): string
    {
        return Normalize::nameKey($this->given, $this->surname);
    }

    public function displayName(): string
    {
        return trim("{$this->given} {$this->surname}") ?: ($this->xref ?? "#{$this->id}");
    }

    /**
     * Life span for display, e.g. "1924 – 1998".
     */
    public function lifespan(): string
    {
        $birth = $this->birth->yearString();
        $death = $this->death->yearString();

        if ('' === $birth && '' === $death) {
            return '';
        }

        return trim("{$birth} – {$death}");
    }
}
