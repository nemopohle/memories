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
 * A dated and placed event such as BIRT, DEAT, MARR or DIV.
 */
final class GedcomEvent
{
    public function __construct(
        public readonly GedcomDate $date,
        public readonly string $place = '',
    ) {}

    /**
     * Read an event from its GEDCOM node. A missing node yields an empty
     * event rather than null, which keeps every caller free of null checks.
     */
    public static function from(?GedcomNode $node): self
    {
        if (null === $node) {
            return new self(GedcomDate::parse(null));
        }

        $place = $node->value('PLAC') ?? '';

        // Some exporters put the place on ADDR instead of PLAC
        if ('' === $place) {
            $place = $node->child('ADDR')?->value ?? '';
        }

        return new self(GedcomDate::parse($node->value('DATE')), trim($place));
    }

    public function isEmpty(): bool
    {
        return '' === $this->place && $this->date->isEmpty();
    }

    /** Normalized place, for comparison. */
    public function placeNorm(): string
    {
        return Normalize::place($this->place);
    }
}
