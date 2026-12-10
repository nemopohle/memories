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

namespace OCA\Memories\Migration;

use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Tables for family trees imported from GEDCOM files.
 *
 * The shape follows one rule above all others: `memories_gen_people.id` is the
 * permanent identity of a person. It is handed out once, on the first import
 * that saw them, and it never changes again. The GEDCOM cross reference is
 * just a column on that row, because Ancestry renumbers cross references
 * between exports and a photo mapping must not depend on them.
 *
 * Trees are scoped to an archive folder rather than to a user or a group.
 * `folder_id` is a Nextcloud file id, so who may see a tree is answered by
 * the file system itself and there is no second permission model to keep in
 * sync with team folders.
 *
 * Formerly Version802002Date20260908120000; renumbered to run after the
 * upstream migrations. Every table is only created if missing, so
 * installations that already ran the old step pass through it unchanged.
 */
final class Version1101401Date20261130120001 extends SimpleMigrationStep
{
    /**
     * @param \Closure(): ISchemaWrapper $schemaClosure
     */
    #[\Override]
    public function changeSchema(IOutput $output, \Closure $schemaClosure, array $options): ?ISchemaWrapper
    {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        $this->createTrees($schema);
        $this->createPeople($schema);
        $this->createIdentifiers($schema);
        $this->createFamilies($schema);
        $this->createMembers($schema);
        $this->createMappings($schema);
        $this->createImports($schema);
        $this->createConflicts($schema);

        return $schema;
    }

    /**
     * One family tree, bound to the archive folder it belongs to.
     */
    private function createTrees(ISchemaWrapper $schema): void
    {
        if ($schema->hasTable('memories_gen_trees')) {
            return;
        }

        $table = $schema->createTable('memories_gen_trees');
        $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);

        // Display name of the tree, e.g. "Stammbaum mütterlicherseits"
        $table->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);

        // File id of the archive folder. Access to the tree is exactly access
        // to this folder, as the file system reports it.
        $table->addColumn('folder_id', Types::BIGINT, ['notnull' => true, 'length' => 20]);

        // Path of that folder when the tree was created, for display only.
        // The file id stays authoritative if the folder is renamed.
        $table->addColumn('folder_path', Types::STRING, ['notnull' => false, 'length' => 1024]);

        $table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
        $table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);

        $table->setPrimaryKey(['id']);
        $table->addIndex(['folder_id'], 'memories_gen_t_folder_idx');
    }

    /**
     * A person in a tree. This id is the one that outlives every import.
     */
    private function createPeople(ISchemaWrapper $schema): void
    {
        if ($schema->hasTable('memories_gen_people')) {
            return;
        }

        $table = $schema->createTable('memories_gen_people');
        $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
        $table->addColumn('tree_id', Types::BIGINT, ['notnull' => true, 'length' => 20]);

        // Cross reference of the last import that contained this person, e.g.
        // "I123". Only ever an attribute; never an identity.
        $table->addColumn('xref', Types::STRING, ['notnull' => false, 'length' => 64]);

        // False when the last import no longer contained this person. Such a
        // row is kept, together with its photo mapping, so that the mapping
        // is still there if the person turns up again.
        $table->addColumn('active', Types::BOOLEAN, ['notnull' => true, 'default' => true]);

        $table->addColumn('given_name', Types::STRING, ['notnull' => false, 'length' => 255]);
        $table->addColumn('surname', Types::STRING, ['notnull' => false, 'length' => 255]);
        $table->addColumn('name_full', Types::STRING, ['notnull' => false, 'length' => 511]);

        // Normalized "surname|given", the bucket key used when matching
        $table->addColumn('name_norm', Types::STRING, ['notnull' => false, 'length' => 511]);

        $table->addColumn('sex', Types::STRING, ['notnull' => false, 'length' => 1]);

        // Dates are kept as written ("ABT 1931") and as parsed parts, because
        // genealogical dates are often approximate and must still be sortable.
        $table->addColumn('birth_date', Types::STRING, ['notnull' => false, 'length' => 128]);
        $table->addColumn('birth_y', Types::SMALLINT, ['notnull' => false]);
        $table->addColumn('birth_m', Types::SMALLINT, ['notnull' => false]);
        $table->addColumn('birth_d', Types::SMALLINT, ['notnull' => false]);
        $table->addColumn('birth_place', Types::STRING, ['notnull' => false, 'length' => 255]);

        $table->addColumn('death_date', Types::STRING, ['notnull' => false, 'length' => 128]);
        $table->addColumn('death_y', Types::SMALLINT, ['notnull' => false]);
        $table->addColumn('death_m', Types::SMALLINT, ['notnull' => false]);
        $table->addColumn('death_d', Types::SMALLINT, ['notnull' => false]);
        $table->addColumn('death_place', Types::STRING, ['notnull' => false, 'length' => 255]);

        // Everything else the GEDCOM had, as JSON. Keeping it here means a new
        // detail in the UI does not need a new migration.
        $table->addColumn('data', Types::TEXT, ['notnull' => false]);

        $table->addColumn('first_import', Types::BIGINT, ['notnull' => false, 'length' => 20]);
        $table->addColumn('last_import', Types::BIGINT, ['notnull' => false, 'length' => 20]);
        $table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
        $table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);

        $table->setPrimaryKey(['id']);

        // Listing a tree, and the candidate lookups during reconciliation.
        // There is deliberately no unique index on names or cross references:
        // the same real person may exist independently in several trees, and
        // two different people may share a name inside one tree.
        $table->addIndex(['tree_id', 'active'], 'memories_gen_p_tree_idx');
        $table->addIndex(['tree_id', 'xref'], 'memories_gen_p_xref_idx');
        $table->addIndex(['tree_id', 'name_norm'], 'memories_gen_p_name_idx');
        $table->addIndex(['tree_id', 'surname'], 'memories_gen_p_sur_idx');
    }

    /**
     * Stable identifiers a GEDCOM file provided for a person.
     */
    private function createIdentifiers(ISchemaWrapper $schema): void
    {
        if ($schema->hasTable('memories_gen_pids')) {
            return;
        }

        $table = $schema->createTable('memories_gen_pids');
        $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
        $table->addColumn('person_id', Types::BIGINT, ['notnull' => true, 'length' => 20]);
        $table->addColumn('tree_id', Types::BIGINT, ['notnull' => true, 'length' => 20]);

        // Tag it came from, e.g. _UID, RFN, RIN
        $table->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 32]);
        $table->addColumn('value', Types::STRING, ['notnull' => true, 'length' => 191]);

        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['person_id', 'kind', 'value'], 'memories_gen_i_pkv_idx');

        // Uniqueness is per tree only, so the same person may appear with the
        // same identifier in a second, independent tree.
        $table->addIndex(['tree_id', 'kind', 'value'], 'memories_gen_i_tkv_idx');
    }

    /**
     * A partnership and its events.
     */
    private function createFamilies(ISchemaWrapper $schema): void
    {
        if ($schema->hasTable('memories_gen_fams')) {
            return;
        }

        $table = $schema->createTable('memories_gen_fams');
        $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
        $table->addColumn('tree_id', Types::BIGINT, ['notnull' => true, 'length' => 20]);
        $table->addColumn('xref', Types::STRING, ['notnull' => false, 'length' => 64]);
        $table->addColumn('active', Types::BOOLEAN, ['notnull' => true, 'default' => true]);

        $table->addColumn('marr_date', Types::STRING, ['notnull' => false, 'length' => 128]);
        $table->addColumn('marr_y', Types::SMALLINT, ['notnull' => false]);
        $table->addColumn('marr_place', Types::STRING, ['notnull' => false, 'length' => 255]);
        $table->addColumn('div_date', Types::STRING, ['notnull' => false, 'length' => 128]);

        $table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
        $table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);

        $table->setPrimaryKey(['id']);
        $table->addIndex(['tree_id', 'active'], 'memories_gen_f_tree_idx');
        $table->addIndex(['tree_id', 'xref'], 'memories_gen_f_xref_idx');
    }

    /**
     * Who belongs to a family, and how.
     */
    private function createMembers(ISchemaWrapper $schema): void
    {
        if ($schema->hasTable('memories_gen_fmembers')) {
            return;
        }

        $table = $schema->createTable('memories_gen_fmembers');
        $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
        $table->addColumn('tree_id', Types::BIGINT, ['notnull' => true, 'length' => 20]);
        $table->addColumn('family_id', Types::BIGINT, ['notnull' => true, 'length' => 20]);
        $table->addColumn('person_id', Types::BIGINT, ['notnull' => true, 'length' => 20]);

        // HUSB, WIFE, PART or CHIL
        $table->addColumn('role', Types::STRING, ['notnull' => true, 'length' => 8]);

        // Birth, adopted, foster, ... for a child link
        $table->addColumn('pedigree', Types::STRING, ['notnull' => false, 'length' => 16]);

        // Position among the children, so siblings keep their order
        $table->addColumn('sort', Types::INTEGER, ['notnull' => true, 'default' => 0]);

        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['family_id', 'person_id', 'role'], 'memories_gen_m_fpr_idx');
        $table->addIndex(['person_id', 'role'], 'memories_gen_m_person_idx');
        $table->addIndex(['tree_id'], 'memories_gen_m_tree_idx');
    }

    /**
     * The link between a genealogical person and a Memories person.
     *
     * It points at the permanent person id, never at a cross reference, which
     * is what lets it survive any number of GEDCOM updates.
     */
    private function createMappings(ISchemaWrapper $schema): void
    {
        if ($schema->hasTable('memories_gen_maps')) {
            return;
        }

        $table = $schema->createTable('memories_gen_maps');
        $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
        $table->addColumn('person_id', Types::BIGINT, ['notnull' => true, 'length' => 20]);
        $table->addColumn('tree_id', Types::BIGINT, ['notnull' => true, 'length' => 20]);

        // Which people backend the cluster belongs to: xmpfaces, recognize
        // or facerecognition.
        $table->addColumn('backend', Types::STRING, ['notnull' => true, 'length' => 32]);

        // Cluster identifier inside that backend, kept as text because the
        // backends disagree about whether it is a number or a name.
        $table->addColumn('cluster_id', Types::STRING, ['notnull' => true, 'length' => 255]);
        $table->addColumn('cluster_name', Types::STRING, ['notnull' => false, 'length' => 255]);

        // 'manual' when a person chose it, 'auto' when an unambiguous exact
        // name match created it.
        $table->addColumn('source', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'manual']);

        $table->addColumn('created_by', Types::STRING, ['notnull' => false, 'length' => 64]);
        $table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
        $table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);

        $table->setPrimaryKey(['id']);

        // One Memories person per genealogical person
        $table->addUniqueIndex(['person_id'], 'memories_gen_x_person_idx');
        $table->addIndex(['tree_id'], 'memories_gen_x_tree_idx');
        $table->addIndex(['backend', 'cluster_id'], 'memories_gen_x_cluster_idx');
    }

    /**
     * History of the imports of a tree.
     */
    private function createImports(ISchemaWrapper $schema): void
    {
        if ($schema->hasTable('memories_gen_imports')) {
            return;
        }

        $table = $schema->createTable('memories_gen_imports');
        $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
        $table->addColumn('tree_id', Types::BIGINT, ['notnull' => true, 'length' => 20]);

        $table->addColumn('filename', Types::STRING, ['notnull' => false, 'length' => 255]);
        $table->addColumn('checksum', Types::STRING, ['notnull' => false, 'length' => 64]);
        $table->addColumn('filesize', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);

        // 'preview' while the user is still looking at the diff, 'applied'
        // once it was written, 'failed' or 'cancelled' otherwise.
        $table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'preview']);

        $table->addColumn('person_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
        $table->addColumn('family_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
        $table->addColumn('added_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
        $table->addColumn('changed_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
        $table->addColumn('removed_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
        $table->addColumn('restored_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
        $table->addColumn('conflicts_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);

        // Header facts and parser warnings, as JSON
        $table->addColumn('report', Types::TEXT, ['notnull' => false]);

        $table->addColumn('uid', Types::STRING, ['notnull' => false, 'length' => 64]);
        $table->addColumn('imported_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);

        $table->setPrimaryKey(['id']);
        $table->addIndex(['tree_id', 'imported_at'], 'memories_gen_im_tree_idx');
        $table->addIndex(['status'], 'memories_gen_im_status_idx');
    }

    /**
     * Decisions an import refused to take on its own.
     */
    private function createConflicts(ISchemaWrapper $schema): void
    {
        if ($schema->hasTable('memories_gen_conflicts')) {
            return;
        }

        $table = $schema->createTable('memories_gen_conflicts');
        $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
        $table->addColumn('tree_id', Types::BIGINT, ['notnull' => true, 'length' => 20]);
        $table->addColumn('import_id', Types::BIGINT, ['notnull' => false, 'length' => 20]);

        // ambiguous_match, mapping_review, removed_mapped, duplicate_identifier
        $table->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 32]);

        $table->addColumn('person_id', Types::BIGINT, ['notnull' => false, 'length' => 20]);
        $table->addColumn('xref', Types::STRING, ['notnull' => false, 'length' => 64]);

        // Candidates and context, as JSON
        $table->addColumn('detail', Types::TEXT, ['notnull' => false]);

        // 'open', 'resolved' or 'ignored'
        $table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'open']);

        $table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
        $table->addColumn('resolved_at', Types::BIGINT, ['notnull' => false, 'length' => 20]);
        $table->addColumn('resolved_by', Types::STRING, ['notnull' => false, 'length' => 64]);

        $table->setPrimaryKey(['id']);
        $table->addIndex(['tree_id', 'status'], 'memories_gen_c_tree_idx');
        $table->addIndex(['person_id'], 'memories_gen_c_person_idx');
    }
}
