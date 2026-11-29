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
 * One FAM record: a partnership and the children that belong to it.
 *
 * Several families per person are the normal case, not the exception. They
 * are what carries multiple marriages and half siblings through the model
 * without any special handling elsewhere.
 */
final class GedcomFamily
{
    /**
     * @param list<string>                            $children Child xrefs, in file order
     * @param list<array{xref: string, pedi: string}> $partners Spouse xrefs with their role
     */
    public function __construct(
        public readonly string $xref,
        public readonly ?string $husband,
        public readonly ?string $wife,
        public readonly array $children,
        public readonly GedcomEvent $marriage,
        public readonly GedcomEvent $divorce,
        public readonly array $partners = [],
    ) {}

    public static function from(GedcomNode $record): self
    {
        $husband = GedcomNode::pointer($record->value('HUSB'));
        $wife = GedcomNode::pointer($record->value('WIFE'));

        $children = [];
        foreach ($record->all('CHIL') as $node) {
            if ($xref = GedcomNode::pointer($node->value)) {
                $children[] = $xref;
            }
        }

        // GEDCOM 7 allows partners without a gendered role
        $partners = [];
        foreach ([['HUSB', $husband], ['WIFE', $wife]] as [$role, $xref]) {
            if (null !== $xref) {
                $partners[] = ['xref' => $xref, 'pedi' => $role];
            }
        }
        foreach ($record->all('ASSO') as $node) {
            $xref = GedcomNode::pointer($node->value);
            if (null !== $xref && 'PARTNER' === strtoupper($node->value('ROLE') ?? '')) {
                $partners[] = ['xref' => $xref, 'pedi' => 'PART'];
            }
        }

        return new self(
            xref: (string) $record->xref,
            husband: $husband,
            wife: $wife,
            children: array_values(array_unique($children)),
            marriage: GedcomEvent::from($record->child('MARR')),
            divorce: GedcomEvent::from($record->child('DIV')),
            partners: $partners,
        );
    }

    /**
     * The spouses of this family.
     *
     * @return list<string>
     */
    public function spouses(): array
    {
        return array_values(array_unique(array_column($this->partners, 'xref')));
    }
}
