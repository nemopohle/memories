<?php

declare(strict_types=1);

/**
 * @copyright Copyright (c) 2024 Varun Patil <radialapps@gmail.com>
 * @license GNU AGPL version 3 or any later version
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

namespace OCA\Memories\Migration;

use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Tables for people imported from face regions embedded in file metadata.
 *
 * These mirror the shape Recognize uses (a cluster table and a detection
 * table), which lets the cluster backend reuse the existing cover and preview
 * machinery unchanged.
 *
 * Unlike Recognize, clusters are not scoped to a user. The name inside the file
 * is the identity of the person, so the same tag means the same person for
 * everyone. Which people a user actually sees is decided by the timeline folder
 * filter, exactly as for every other cluster type.
 *
 * Formerly Version802000Date20260907120000; renumbered to run after the
 * upstream migrations. Every step is guarded, so installations that already
 * ran the old step pass through it unchanged.
 */
final class Version1101400Date20261130120000 extends SimpleMigrationStep
{
    /**
     * @param \Closure(): ISchemaWrapper $schemaClosure
     */
    #[\Override]
    public function changeSchema(IOutput $output, \Closure $schemaClosure, array $options): ?ISchemaWrapper
    {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        // People, identified by the name written into the file
        if (!$schema->hasTable('memories_xmp_persons')) {
            $table = $schema->createTable('memories_xmp_persons');
            $table->addColumn('id', Types::BIGINT, [
                'autoincrement' => true,
                'notnull' => true,
                'length' => 20,
            ]);
            $table->addColumn('name', Types::STRING, [
                'notnull' => true,
                'length' => 255,
            ]);

            $table->setPrimaryKey(['id']);

            // The name is the identity of the cluster, so it must be unique for
            // photos of one person to merge into a single cluster
            $table->addUniqueIndex(['name'], 'memories_xmpp_name_idx');
        }

        // One row per tagged face in a file
        if (!$schema->hasTable('memories_xmp_faces')) {
            $table = $schema->createTable('memories_xmp_faces');
            $table->addColumn('id', Types::BIGINT, [
                'autoincrement' => true,
                'notnull' => true,
                'length' => 20,
            ]);
            $table->addColumn('person_id', Types::BIGINT, [
                'notnull' => true,
                'length' => 20,
            ]);
            $table->addColumn('fileid', Types::BIGINT, [
                'notnull' => true,
                'length' => 20,
            ]);

            // Normalized top left corner and size of the face, in [0, 1]
            foreach (['x', 'y', 'w', 'h'] as $column) {
                $table->addColumn($column, Types::FLOAT, [
                    'notnull' => true,
                    'default' => 0,
                ]);
            }

            $table->setPrimaryKey(['id']);

            // A file is tagged with a person at most once, which makes
            // reindexing idempotent even if a file lists someone twice
            $table->addUniqueIndex(['fileid', 'person_id'], 'memories_xmpf_fp_idx');

            // Listing and opening a person walks the faces of one cluster
            $table->addIndex(['person_id'], 'memories_xmpf_person_idx');
        }

        return $schema;
    }
}
