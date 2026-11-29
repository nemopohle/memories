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
 * A parsed GEDCOM file: its people, its families and what we learned about
 * the file itself.
 *
 * Relationships are read from both directions (INDI/FAMS/FAMC and
 * FAM/HUSB/WIFE/CHIL) and merged, because exporters are not consistent about
 * which of the two they keep up to date.
 */
final class GedcomDocument
{
    /**
     * @param array<string, GedcomIndividual> $individuals Keyed by xref
     * @param array<string, GedcomFamily>     $families    Keyed by xref
     * @param list<string>                    $warnings
     * @param array<string, int>              $tagStats    Tag path to occurrence count
     * @param array<string, string>           $header      Facts from the HEAD record
     */
    private function __construct(
        public readonly array $individuals,
        public readonly array $families,
        public readonly array $warnings,
        public readonly array $tagStats,
        public readonly array $header,
    ) {}

    /**
     * Build a document from the level 0 records of a file.
     *
     * @param GedcomNode[] $records
     * @param list<string> $warnings
     */
    public static function fromRecords(array $records, array $warnings = []): self
    {
        $individuals = [];
        $families = [];
        $tagStats = [];
        $header = [];

        foreach ($records as $record) {
            self::countTags($record, $record->tag, $tagStats);

            switch ($record->tag) {
                case 'INDI':
                    if (null === $record->xref) {
                        $warnings[] = 'An INDI record without a cross reference was skipped.';

                        break;
                    }

                    $individuals[$record->xref] = GedcomIndividual::from($record);

                    break;

                case 'FAM':
                    if (null === $record->xref) {
                        $warnings[] = 'A FAM record without a cross reference was skipped.';

                        break;
                    }

                    $families[$record->xref] = GedcomFamily::from($record);

                    break;

                case 'HEAD':
                    $header = self::readHeader($record);

                    break;
            }
        }

        [$individuals, $families] = self::reconcileLinks($individuals, $families);

        return new self($individuals, $families, array_values($warnings), $tagStats, $header);
    }

    /**
     * Xrefs of the parents of a person.
     *
     * @return list<string>
     */
    public function parentsOf(string $xref): array
    {
        $parents = [];

        foreach (($this->individuals[$xref] ?? null)?->famc ?? [] as $link) {
            foreach (($this->families[$link['xref']] ?? null)?->spouses() ?? [] as $spouse) {
                $parents[] = $spouse;
            }
        }

        return array_values(array_unique($parents));
    }

    /**
     * Xrefs of the partners of a person, across all their families.
     *
     * @return list<string>
     */
    public function spousesOf(string $xref): array
    {
        $spouses = [];

        foreach (($this->individuals[$xref] ?? null)?->fams ?? [] as $famXref) {
            foreach (($this->families[$famXref] ?? null)?->spouses() ?? [] as $spouse) {
                if ($spouse !== $xref) {
                    $spouses[] = $spouse;
                }
            }
        }

        return array_values(array_unique($spouses));
    }

    /**
     * Xrefs of the children of a person, across all their families.
     *
     * @return list<string>
     */
    public function childrenOf(string $xref): array
    {
        $children = [];

        foreach (($this->individuals[$xref] ?? null)?->fams ?? [] as $famXref) {
            foreach (($this->families[$famXref] ?? null)?->children ?? [] as $child) {
                $children[] = $child;
            }
        }

        return array_values(array_unique($children));
    }

    /**
     * Make the person side and the family side of every link agree.
     *
     * @param array<string, GedcomIndividual> $individuals
     * @param array<string, GedcomFamily>     $families
     *
     * @return array{0: array<string, GedcomIndividual>, 1: array<string, GedcomFamily>}
     */
    private static function reconcileLinks(array $individuals, array $families): array
    {
        // Drop links that point at records the file does not contain, then
        // add the links that only one of the two sides knows about.
        $famsExtra = [];
        $famcExtra = [];
        $childExtra = [];
        $spouseExtra = [];

        foreach ($families as $famXref => $family) {
            foreach ($family->spouses() as $spouse) {
                if (isset($individuals[$spouse]) && !\in_array($famXref, $individuals[$spouse]->fams, true)) {
                    $famsExtra[$spouse][] = $famXref;
                }
            }

            foreach ($family->children as $child) {
                if (isset($individuals[$child])
                    && !\in_array($famXref, array_column($individuals[$child]->famc, 'xref'), true)) {
                    $famcExtra[$child][] = $famXref;
                }
            }
        }

        foreach ($individuals as $xref => $individual) {
            foreach ($individual->fams as $famXref) {
                if (isset($families[$famXref]) && !\in_array($xref, $families[$famXref]->spouses(), true)) {
                    $spouseExtra[$famXref][] = $xref;
                }
            }

            foreach ($individual->famc as $link) {
                $famXref = $link['xref'];
                if (isset($families[$famXref]) && !\in_array($xref, $families[$famXref]->children, true)) {
                    $childExtra[$famXref][] = $xref;
                }
            }
        }

        foreach ($individuals as $xref => $individual) {
            $fams = array_values(array_unique(array_merge(
                array_values(array_filter($individual->fams, static fn (string $f) => isset($families[$f]))),
                $famsExtra[$xref] ?? [],
            )));

            $famc = array_values(array_filter(
                $individual->famc,
                static fn (array $link) => isset($families[$link['xref']]),
            ));
            foreach ($famcExtra[$xref] ?? [] as $famXref) {
                $famc[] = ['xref' => $famXref, 'pedi' => ''];
            }

            if ($fams === $individual->fams && $famc === $individual->famc) {
                continue;
            }

            $individuals[$xref] = new GedcomIndividual(
                xref: $individual->xref,
                given: $individual->given,
                surname: $individual->surname,
                nameFull: $individual->nameFull,
                sex: $individual->sex,
                birth: $individual->birth,
                death: $individual->death,
                identifiers: $individual->identifiers,
                famc: $famc,
                fams: $fams,
                extra: $individual->extra,
            );
        }

        foreach ($families as $famXref => $family) {
            $children = array_values(array_unique(array_merge(
                array_values(array_filter($family->children, static fn (string $c) => isset($individuals[$c]))),
                $childExtra[$famXref] ?? [],
            )));

            $partners = array_values(array_filter(
                $family->partners,
                static fn (array $p) => isset($individuals[$p['xref']]),
            ));
            foreach ($spouseExtra[$famXref] ?? [] as $xref) {
                $partners[] = ['xref' => $xref, 'pedi' => 'PART'];
            }

            if ($children === $family->children && $partners === $family->partners) {
                continue;
            }

            $families[$famXref] = new GedcomFamily(
                xref: $family->xref,
                husband: $family->husband,
                wife: $family->wife,
                children: $children,
                marriage: $family->marriage,
                divorce: $family->divorce,
                partners: $partners,
            );
        }

        return [$individuals, $families];
    }

    /**
     * Count every tag path in a record, for the inspection report.
     *
     * @param array<string, int> $stats
     */
    private static function countTags(GedcomNode $node, string $path, array &$stats): void
    {
        $stats[$path] = ($stats[$path] ?? 0) + 1;

        foreach ($node->children as $child) {
            self::countTags($child, "{$path}.{$child->tag}", $stats);
        }
    }

    /**
     * @return array<string, string>
     */
    private static function readHeader(GedcomNode $head): array
    {
        $source = $head->child('SOUR');

        return array_filter([
            'source' => $source?->value ?? '',
            'source_name' => $source?->value('NAME') ?? '',
            'source_version' => $source?->value('VERS') ?? '',
            'source_corp' => $source?->child('CORP')?->value ?? '',
            'gedcom_version' => $head->child('GEDC')?->value('VERS') ?? '',
            'gedcom_form' => $head->child('GEDC')?->value('FORM') ?? '',
            'charset' => $head->value('CHAR') ?? '',
            'date' => $head->value('DATE') ?? '',
            'language' => $head->value('LANG') ?? '',
        ], static fn (string $value) => '' !== $value);
    }
}
