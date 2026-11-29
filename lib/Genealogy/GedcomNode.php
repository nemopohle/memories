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
 * One line of a GEDCOM file together with its subordinate lines.
 *
 * GEDCOM is a flat list of lines with an explicit nesting level; this is the
 * tree that falls out of it. The parser keeps every tag it sees, including
 * vendor extensions (`_APID`, `_MTTAG`, ...), so that nothing in the file can
 * make an import fail just because we did not anticipate it.
 */
final class GedcomNode
{
    /** @var GedcomNode[] */
    public array $children = [];

    /**
     * @param string      $tag   GEDCOM tag, e.g. INDI, BIRT, _APID
     * @param string      $value Value of the line, with CONC/CONT already merged
     * @param null|string $xref  Cross reference of a level 0 record, e.g. "I123"
     */
    public function __construct(
        public readonly string $tag,
        public string $value = '',
        public readonly ?string $xref = null,
    ) {}

    /**
     * Get the first child with this tag, or null.
     */
    public function child(string $tag): ?self
    {
        foreach ($this->children as $child) {
            if ($child->tag === $tag) {
                return $child;
            }
        }

        return null;
    }

    /**
     * Get all children with this tag.
     *
     * @return GedcomNode[]
     */
    public function all(string $tag): array
    {
        return array_values(array_filter(
            $this->children,
            static fn (self $child) => $child->tag === $tag,
        ));
    }

    /**
     * Get the value of the first child with this tag, or null.
     */
    public function value(string $tag): ?string
    {
        $value = $this->child($tag)?->value;

        return null !== $value && '' !== $value ? $value : null;
    }

    /**
     * Get the values of all children with this tag.
     *
     * @return string[]
     */
    public function values(string $tag): array
    {
        return array_values(array_filter(
            array_map(static fn (self $child) => $child->value, $this->all($tag)),
            static fn (string $value) => '' !== $value,
        ));
    }

    /**
     * Strip the surrounding at signs from a pointer value, e.g. "@I123@".
     *
     * Returns null if the value is not a pointer, which happens in files that
     * inline a record where the standard wants a reference.
     */
    public static function pointer(?string $value): ?string
    {
        if (null === $value || \strlen($value) < 3) {
            return null;
        }

        if (!str_starts_with($value, '@') || !str_ends_with($value, '@')) {
            return null;
        }

        $xref = substr($value, 1, -1);

        return '' !== $xref ? $xref : null;
    }
}
