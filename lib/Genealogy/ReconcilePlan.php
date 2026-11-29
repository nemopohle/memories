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
 * What an import would do to a tree, decided before anything is written.
 *
 * The plan is computed twice: once to show the preview, and once again when
 * the user confirms. It contains no database handles, which is what makes the
 * whole reconciliation testable without a server.
 */
final class ReconcilePlan
{
    /**
     * @param array<string, int>          $matched     Incoming xref to existing person id
     * @param array<string, string>       $matchedBy   Incoming xref to the rule that matched it
     * @param list<string>                $added       Incoming xrefs with no counterpart
     * @param list<int>                   $deactivated Person ids no longer in the file
     * @param list<int>                   $reactivated Person ids that came back
     * @param array<string, list<string>> $changes     Incoming xref to changed field names
     * @param list<ReconcileConflict>     $conflicts
     */
    public function __construct(
        public readonly array $matched = [],
        public readonly array $matchedBy = [],
        public readonly array $added = [],
        public readonly array $deactivated = [],
        public readonly array $reactivated = [],
        public readonly array $changes = [],
        public readonly array $conflicts = [],
    ) {}

    /**
     * Number of people whose stored fields the import would change.
     *
     * A renumbered cross reference does not count. Ancestry hands out fresh
     * numbers on every export, and reporting the whole tree as changed
     * because of that would drown the changes that actually matter.
     */
    public function changedCount(): int
    {
        return \count(array_filter(
            $this->changes,
            static fn (array $fields) => [] !== array_diff($fields, ['xref']),
        ));
    }

    /**
     * Conflicts that need a decision from the user.
     */
    public function conflictCount(): int
    {
        return \count($this->conflicts);
    }

    /**
     * Summary of the plan, as shown in the import preview.
     *
     * @return array{added: int, changed: int, unchanged: int, removed: int, restored: int, conflicts: int}
     */
    public function summary(): array
    {
        $changed = $this->changedCount();

        return [
            'added' => \count($this->added),
            'changed' => $changed,
            'unchanged' => \count($this->matched) - $changed,
            'removed' => \count($this->deactivated),
            'restored' => \count($this->reactivated),
            'conflicts' => $this->conflictCount(),
        ];
    }
}
