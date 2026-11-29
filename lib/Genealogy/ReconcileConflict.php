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
 * Something the import refused to decide on its own.
 *
 * A conflict never blocks the import. The data is always written in the safe
 * way (nothing merged, nothing deleted, no mapping dropped) and the conflict
 * records what a person should look at afterwards.
 */
final class ReconcileConflict
{
    /** An incoming record could be one of several known people. */
    public const AMBIGUOUS = 'ambiguous_match';

    /** A matched person changed enough that its photo mapping deserves a look. */
    public const MAPPING_REVIEW = 'mapping_review';

    /** A person with a photo mapping is no longer in the file. */
    public const REMOVED_MAPPED = 'removed_mapped';

    /** Two records in the file claim the same stable identifier. */
    public const DUPLICATE_ID = 'duplicate_identifier';

    /**
     * @param string                                           $kind       One of the constants above
     * @param null|string                                      $xref       Incoming record, if any
     * @param null|int                                         $personId   Existing person, if any
     * @param list<array{id: int, score: float, name: string}> $candidates People this could be
     * @param array<string, mixed>                             $detail     Extra context for the UI
     */
    public function __construct(
        public readonly string $kind,
        public readonly ?string $xref = null,
        public readonly ?int $personId = null,
        public readonly array $candidates = [],
        public readonly array $detail = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'xref' => $this->xref,
            'person_id' => $this->personId,
            'candidates' => $this->candidates,
            'detail' => $this->detail,
        ];
    }
}
