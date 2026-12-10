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

namespace OCA\Memories\Db;

use OCA\Memories\Genealogy\ExistingPerson;
use OCA\Memories\Genealogy\GedcomDocument;
use OCA\Memories\Genealogy\GedcomIndividual;
use OCA\Memories\Genealogy\HiddenBranches;
use OCA\Memories\Genealogy\ReconcilePlan;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Storage for family trees.
 *
 * Nothing in here decides anything: the reconciler works out what an import
 * means and this class writes exactly that down. The one rule it enforces on
 * its own is that a person row is never deleted by an import, only switched
 * off, because a photo mapping hangs off its id.
 */
final class GenealogyQuery
{
    /** Roles that make somebody a partner rather than a child. */
    public const SPOUSE_ROLES = ['HUSB', 'WIFE', 'PART'];

    public function __construct(private IDBConnection $connection) {}

    // ---------------------------------------------------------------- trees

    /**
     * Get the trees stored in any of these archive folders.
     *
     * The caller is responsible for passing only folders the current user may
     * actually see; this method does no permission check of its own.
     *
     * @param list<int> $folderIds
     *
     * @return list<array<string, mixed>>
     */
    public function getTrees(array $folderIds): array
    {
        if ([] === $folderIds) {
            return [];
        }

        $query = $this->connection->getQueryBuilder();
        $query->select('*')
            ->from('memories_gen_trees')
            ->where($query->expr()->in(
                'folder_id',
                $query->createNamedParameter($folderIds, IQueryBuilder::PARAM_INT_ARRAY),
            ))
            ->orderBy('name')
        ;

        return array_map($this->castTree(...), $query->executeQuery()->fetchAllAssociative());
    }

    /**
     * Get every tree there is, for the command line tools.
     *
     * There is no permission check here on purpose: occ already runs as the
     * administrator. Nothing that serves a web request may call this.
     *
     * @return list<array<string, mixed>>
     */
    public function getAllTrees(): array
    {
        $query = $this->connection->getQueryBuilder();
        $query->select('*')->from('memories_gen_trees')->orderBy('id');

        return array_map($this->castTree(...), $query->executeQuery()->fetchAllAssociative());
    }

    /**
     * Get one tree by id, or null.
     *
     * @return null|array<string, mixed>
     */
    public function getTree(int $treeId): ?array
    {
        $query = $this->connection->getQueryBuilder();
        $query->select('*')
            ->from('memories_gen_trees')
            ->where($query->expr()->eq('id', $query->createNamedParameter($treeId, IQueryBuilder::PARAM_INT)))
        ;

        $row = $query->executeQuery()->fetch();

        return \is_array($row) ? $this->castTree($row) : null;
    }

    /**
     * Create a tree for an archive folder.
     */
    public function createTree(string $name, int $folderId, string $folderPath): int
    {
        $now = time();

        $query = $this->connection->getQueryBuilder();
        $query->insert('memories_gen_trees')->values([
            'name' => $query->createNamedParameter($name),
            'folder_id' => $query->createNamedParameter($folderId, IQueryBuilder::PARAM_INT),
            'folder_path' => $query->createNamedParameter($folderPath),
            'created_at' => $query->createNamedParameter($now, IQueryBuilder::PARAM_INT),
            'updated_at' => $query->createNamedParameter($now, IQueryBuilder::PARAM_INT),
        ]);
        $query->executeStatement();

        return $query->getLastInsertId();
    }

    /**
     * Rename a tree.
     */
    public function renameTree(int $treeId, string $name): void
    {
        $query = $this->connection->getQueryBuilder();
        $query->update('memories_gen_trees')
            ->set('name', $query->createNamedParameter($name))
            ->set('updated_at', $query->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
            ->where($query->expr()->eq('id', $query->createNamedParameter($treeId, IQueryBuilder::PARAM_INT)))
        ;
        $query->executeStatement();
    }

    /**
     * Delete a tree and everything that belongs to it.
     *
     * This is the only place a person row is ever removed, and it only
     * happens when a person explicitly deletes the whole tree.
     */
    public function deleteTree(int $treeId): void
    {
        foreach ([
            'memories_gen_conflicts',
            'memories_gen_imports',
            'memories_gen_maps',
            'memories_gen_fmembers',
            'memories_gen_fams',
            'memories_gen_pids',
            'memories_gen_people',
        ] as $table) {
            $query = $this->connection->getQueryBuilder();
            $query->delete($table)
                ->where($query->expr()->eq('tree_id', $query->createNamedParameter($treeId, IQueryBuilder::PARAM_INT)))
            ;
            $query->executeStatement();
        }

        $query = $this->connection->getQueryBuilder();
        $query->delete('memories_gen_trees')
            ->where($query->expr()->eq('id', $query->createNamedParameter($treeId, IQueryBuilder::PARAM_INT)))
        ;
        $query->executeStatement();
    }

    // --------------------------------------------------------------- people

    /**
     * Load every person of a tree in the shape the reconciler wants.
     *
     * Inactive people are included on purpose: someone who dropped out of a
     * previous export has to be recognizable when they come back, so that
     * their old photo mapping becomes live again instead of being rebuilt.
     *
     * @return list<ExistingPerson>
     */
    public function getPeopleForReconcile(int $treeId): array
    {
        $rows = $this->fetchPeopleRows($treeId, activeOnly: false);
        if ([] === $rows) {
            return [];
        }

        $identifiers = $this->fetchIdentifiers($treeId);
        [$parents, $spouses, $children] = $this->fetchRelations($treeId);
        $mapped = $this->fetchMappings($treeId);

        $people = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $people[] = ExistingPerson::fromRow(
                $row,
                $identifiers[$id] ?? [],
                $parents[$id] ?? [],
                $spouses[$id] ?? [],
                $children[$id] ?? [],
                isset($mapped[$id]),
            );
        }

        return $people;
    }

    /**
     * List the people of a tree for the mapping table.
     *
     * @param string $filter     One of 'all', 'unmapped', 'mapped', 'inactive'
     * @param int[]  $excludeIds People to leave out (a hidden branch)
     *
     * @return array{people: list<array<string, mixed>>, total: int}
     */
    public function listPeople(
        int $treeId,
        string $filter = 'all',
        string $search = '',
        int $offset = 0,
        int $limit = 100,
        array $excludeIds = [],
    ): array {
        $where = static function (IQueryBuilder $query) use ($treeId, $filter, $search, $excludeIds): void {
            $query->where($query->expr()->eq('p.tree_id', $query->createNamedParameter($treeId, IQueryBuilder::PARAM_INT)));

            // People of a hidden branch, for anybody who may not see them
            if ([] !== $excludeIds) {
                $query->andWhere($query->expr()->notIn('p.id', $query->createNamedParameter($excludeIds, IQueryBuilder::PARAM_INT_ARRAY)));
            }

            if ('inactive' === $filter) {
                $query->andWhere($query->expr()->eq('p.active', $query->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)));
            } else {
                $query->andWhere($query->expr()->eq('p.active', $query->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
            }

            if ('mapped' === $filter) {
                $query->andWhere($query->expr()->isNotNull('x.id'));
            } elseif ('unmapped' === $filter) {
                $query->andWhere($query->expr()->isNull('x.id'));
            }

            if ('' !== $search) {
                $like = '%'.$query->getConnection()->escapeLikeParameter(mb_strtolower($search)).'%';
                $query->andWhere($query->expr()->like(
                    $query->func()->lower('p.name_full'),
                    $query->createNamedParameter($like),
                ));
            }
        };

        // Count first, so the UI can page
        $countQuery = $this->connection->getQueryBuilder();
        $countQuery->select($countQuery->func()->count('p.id', 'total'))
            ->from('memories_gen_people', 'p')
            ->leftJoin('p', 'memories_gen_maps', 'x', $countQuery->expr()->eq('x.person_id', 'p.id'))
        ;
        $where($countQuery);
        $total = (int) ($countQuery->executeQuery()->fetchOne() ?: 0);

        $query = $this->connection->getQueryBuilder();
        $query->select('p.*')
            ->selectAlias('x.backend', 'map_backend')
            ->selectAlias('x.cluster_id', 'map_cluster_id')
            ->selectAlias('x.cluster_name', 'map_cluster_name')
            ->selectAlias('x.source', 'map_source')
            ->from('memories_gen_people', 'p')
            ->leftJoin('p', 'memories_gen_maps', 'x', $query->expr()->eq('x.person_id', 'p.id'))
        ;
        $where($query);

        $query->orderBy('p.surname')
            ->addOrderBy('p.given_name')
            ->addOrderBy('p.id')
            ->setFirstResult(max(0, $offset))
            ->setMaxResults(max(1, min($limit, 500)))
        ;

        $people = array_map($this->castPerson(...), $query->executeQuery()->fetchAllAssociative());

        return ['people' => $people, 'total' => $total];
    }

    /**
     * Get one person with its relations resolved.
     *
     * @return null|array<string, mixed>
     */
    public function getPerson(int $personId): ?array
    {
        $query = $this->connection->getQueryBuilder();
        $query->select('p.*')
            ->selectAlias('x.backend', 'map_backend')
            ->selectAlias('x.cluster_id', 'map_cluster_id')
            ->selectAlias('x.cluster_name', 'map_cluster_name')
            ->selectAlias('x.source', 'map_source')
            ->from('memories_gen_people', 'p')
            ->leftJoin('p', 'memories_gen_maps', 'x', $query->expr()->eq('x.person_id', 'p.id'))
            ->where($query->expr()->eq('p.id', $query->createNamedParameter($personId, IQueryBuilder::PARAM_INT)))
        ;

        $row = $query->executeQuery()->fetch();

        return \is_array($row) ? $this->castPerson($row) : null;
    }

    // ---------------------------------------------------------------- graph

    /**
     * Load a tree, or a part of it, for the graph view.
     *
     * With a root person the result is limited to the given number of
     * generations up and down, which keeps a large tree from being sent to
     * the browser in one piece.
     *
     * @return array{people: list<array<string, mixed>>, families: list<array<string, mixed>>, truncated: bool}
     */
    public function getGraph(
        int $treeId,
        ?int $rootId = null,
        int $up = 3,
        int $down = 3,
        int $maxPeople = 1200,
        array $hiddenAnchors = [],
        bool $showHidden = false,
    ): array {
        $families = $this->fetchFamilies($treeId);
        $members = $this->fetchMembers($treeId);

        // Group the membership rows by family and by person once, so the
        // traversal below never touches the database again.
        [$byFamily, $byPerson] = self::groupMembers($members);

        // People of hidden branches. Somebody who may not see them never
        // gets them: they are taken out before the traversal, so they are
        // neither sent nor used as a bridge to anybody else.
        $hidden = HiddenBranches::compute($hiddenAnchors, $byFamily, $byPerson);
        if (!$showHidden && [] !== $hidden) {
            $members = array_values(array_filter($members, static fn (array $m) => !isset($hidden[$m['person_id']])));
            [$byFamily, $byPerson] = self::groupMembers($members);
        }

        $wanted = null;
        $truncated = false;

        if (null !== $rootId) {
            $wanted = $this->collectNeighbourhood($rootId, $byFamily, $byPerson, $up, $down, $maxPeople, $truncated);
        }

        $rows = $this->fetchPeopleRows($treeId, activeOnly: true, ids: null === $wanted ? null : array_keys($wanted));

        if (!$showHidden && [] !== $hidden) {
            $rows = array_values(array_filter($rows, static fn (array $row) => !isset($hidden[(int) $row['id']])));
        }

        if (null === $wanted && \count($rows) > $maxPeople) {
            // No root was given and the tree does not fit: fall back to the
            // people with the most relations, so the view still shows the
            // backbone of the family rather than a random slice.
            $truncated = true;
            usort($rows, static fn (array $a, array $b) => \count($byPerson[(int) $b['id']] ?? []) <=> \count($byPerson[(int) $a['id']] ?? []));
            $rows = \array_slice($rows, 0, $maxPeople);
        }

        $people = array_map($this->castPerson(...), $rows);

        // The rows above come from the people table alone, so the connection
        // to a Memories person has to be attached here. Without this the tree
        // showed an assignment only until the page was reloaded.
        $mappings = $this->fetchMappings($treeId);
        $anchors = array_flip($hiddenAnchors);
        foreach ($people as &$person) {
            $person['mapping'] = $mappings[$person['id']] ?? null;

            // Only ever set for people allowed to see hidden branches
            $person['hidden'] = isset($hidden[$person['id']]);
            $person['hidden_anchor'] = isset($anchors[$person['id']]);
        }
        unset($person);

        $present = array_flip(array_map(static fn (array $p) => $p['id'], $people));

        // Keep only the families that still have somebody in the result
        $result = [];
        foreach ($families as $family) {
            $famId = (int) $family['id'];

            $kept = array_values(array_filter(
                $byFamily[$famId] ?? [],
                static fn (array $m) => isset($present[$m['person_id']]),
            ));

            if ([] === $kept) {
                continue;
            }

            $result[] = [
                'id' => $famId,
                'marr_date' => (string) ($family['marr_date'] ?? ''),
                'marr_place' => (string) ($family['marr_place'] ?? ''),
                'div_date' => (string) ($family['div_date'] ?? ''),
                'spouses' => array_values(array_map(
                    static fn (array $m) => $m['person_id'],
                    array_filter($kept, static fn (array $m) => \in_array($m['role'], self::SPOUSE_ROLES, true)),
                )),
                'children' => array_values(array_map(
                    static fn (array $m) => $m['person_id'],
                    array_filter($kept, static fn (array $m) => 'CHIL' === $m['role']),
                )),
            ];
        }

        return ['people' => $people, 'families' => $result, 'truncated' => $truncated];
    }

    /**
     * Ids of every person a set of hidden anchors takes out of a tree.
     *
     * @param int[] $anchors
     *
     * @return array<int, true>
     */
    public function getHiddenIds(int $treeId, array $anchors): array
    {
        if ([] === $anchors) {
            return [];
        }

        [$byFamily, $byPerson] = self::groupMembers($this->fetchMembers($treeId));

        return HiddenBranches::compute($anchors, $byFamily, $byPerson);
    }

    // ------------------------------------------------------------- mappings

    /**
     * Connect a genealogical person to a Memories person.
     */
    public function setMapping(
        int $personId,
        int $treeId,
        string $backend,
        string $clusterId,
        string $clusterName,
        string $source,
        string $uid,
    ): void {
        $now = time();

        $query = $this->connection->getQueryBuilder();
        $query->select('id')
            ->from('memories_gen_maps')
            ->where($query->expr()->eq('person_id', $query->createNamedParameter($personId, IQueryBuilder::PARAM_INT)))
        ;
        $existing = $query->executeQuery()->fetchOne();

        if (false !== $existing) {
            $update = $this->connection->getQueryBuilder();
            $update->update('memories_gen_maps')
                ->set('backend', $update->createNamedParameter($backend))
                ->set('cluster_id', $update->createNamedParameter($clusterId))
                ->set('cluster_name', $update->createNamedParameter($clusterName))
                ->set('source', $update->createNamedParameter($source))
                ->set('updated_at', $update->createNamedParameter($now, IQueryBuilder::PARAM_INT))
                ->where($update->expr()->eq('id', $update->createNamedParameter((int) $existing, IQueryBuilder::PARAM_INT)))
            ;
            $update->executeStatement();

            return;
        }

        $insert = $this->connection->getQueryBuilder();
        $insert->insert('memories_gen_maps')->values([
            'person_id' => $insert->createNamedParameter($personId, IQueryBuilder::PARAM_INT),
            'tree_id' => $insert->createNamedParameter($treeId, IQueryBuilder::PARAM_INT),
            'backend' => $insert->createNamedParameter($backend),
            'cluster_id' => $insert->createNamedParameter($clusterId),
            'cluster_name' => $insert->createNamedParameter($clusterName),
            'source' => $insert->createNamedParameter($source),
            'created_by' => $insert->createNamedParameter($uid),
            'created_at' => $insert->createNamedParameter($now, IQueryBuilder::PARAM_INT),
            'updated_at' => $insert->createNamedParameter($now, IQueryBuilder::PARAM_INT),
        ]);
        $insert->executeStatement();
    }

    /**
     * Remove the Memories connection of a person.
     */
    public function deleteMapping(int $personId): void
    {
        $query = $this->connection->getQueryBuilder();
        $query->delete('memories_gen_maps')
            ->where($query->expr()->eq('person_id', $query->createNamedParameter($personId, IQueryBuilder::PARAM_INT)))
        ;
        $query->executeStatement();
    }

    /**
     * Move a mapping from one person to another, keeping the older one if
     * both have one. Used when two people turn out to be the same.
     */
    public function moveMapping(int $fromPersonId, int $toPersonId): void
    {
        $query = $this->connection->getQueryBuilder();
        $query->select('*')
            ->from('memories_gen_maps')
            ->where($query->expr()->eq('person_id', $query->createNamedParameter($fromPersonId, IQueryBuilder::PARAM_INT)))
        ;
        $from = $query->executeQuery()->fetch();

        if (!\is_array($from)) {
            return;
        }

        $target = $this->connection->getQueryBuilder();
        $target->select('id')
            ->from('memories_gen_maps')
            ->where($target->expr()->eq('person_id', $target->createNamedParameter($toPersonId, IQueryBuilder::PARAM_INT)))
        ;

        if (false !== $target->executeQuery()->fetchOne()) {
            // The target already has a mapping; the older one wins and the
            // other is dropped rather than silently overwriting a decision.
            $this->deleteMapping($fromPersonId);

            return;
        }

        $update = $this->connection->getQueryBuilder();
        $update->update('memories_gen_maps')
            ->set('person_id', $update->createNamedParameter($toPersonId, IQueryBuilder::PARAM_INT))
            ->set('updated_at', $update->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
            ->where($update->expr()->eq('person_id', $update->createNamedParameter($fromPersonId, IQueryBuilder::PARAM_INT)))
        ;
        $update->executeStatement();
    }

    // --------------------------------------------------------------- import

    /**
     * Start an import and return its id.
     *
     * @param array<string, mixed> $report
     */
    public function createImport(
        int $treeId,
        string $filename,
        string $checksum,
        int $filesize,
        string $uid,
        array $report,
    ): int {
        $query = $this->connection->getQueryBuilder();
        $query->insert('memories_gen_imports')->values([
            'tree_id' => $query->createNamedParameter($treeId, IQueryBuilder::PARAM_INT),
            'filename' => $query->createNamedParameter(mb_substr($filename, 0, 255)),
            'checksum' => $query->createNamedParameter($checksum),
            'filesize' => $query->createNamedParameter($filesize, IQueryBuilder::PARAM_INT),
            'status' => $query->createNamedParameter('preview'),
            'uid' => $query->createNamedParameter($uid),
            'imported_at' => $query->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
            'report' => $query->createNamedParameter(json_encode($report, JSON_UNESCAPED_UNICODE)),
        ]);
        $query->executeStatement();

        return $query->getLastInsertId();
    }

    /**
     * Record the outcome of an import.
     *
     * @param array<string, int>   $counts
     * @param array<string, mixed> $report
     */
    public function finishImport(int $importId, string $status, array $counts, array $report): void
    {
        $query = $this->connection->getQueryBuilder();
        $query->update('memories_gen_imports')
            ->set('status', $query->createNamedParameter($status))
            ->set('report', $query->createNamedParameter(json_encode($report, JSON_UNESCAPED_UNICODE)))
            ->set('imported_at', $query->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
        ;

        foreach ([
            'person_count', 'family_count', 'added_count', 'changed_count',
            'removed_count', 'restored_count', 'conflicts_count',
        ] as $column) {
            $query->set($column, $query->createNamedParameter($counts[$column] ?? 0, IQueryBuilder::PARAM_INT));
        }

        $query->where($query->expr()->eq('id', $query->createNamedParameter($importId, IQueryBuilder::PARAM_INT)));
        $query->executeStatement();
    }

    /**
     * The import history of a tree, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function listImports(int $treeId, int $limit = 20): array
    {
        $query = $this->connection->getQueryBuilder();
        $query->select('*')
            ->from('memories_gen_imports')
            ->where($query->expr()->eq('tree_id', $query->createNamedParameter($treeId, IQueryBuilder::PARAM_INT)))
            ->andWhere($query->expr()->neq('status', $query->createNamedParameter('preview')))
            ->orderBy('imported_at', 'DESC')
            ->addOrderBy('id', 'DESC')
            ->setMaxResults($limit)
        ;

        return array_map($this->castImport(...), $query->executeQuery()->fetchAllAssociative());
    }

    /**
     * Get one import row.
     *
     * @return null|array<string, mixed>
     */
    public function getImport(int $importId): ?array
    {
        $query = $this->connection->getQueryBuilder();
        $query->select('*')
            ->from('memories_gen_imports')
            ->where($query->expr()->eq('id', $query->createNamedParameter($importId, IQueryBuilder::PARAM_INT)))
        ;

        $row = $query->executeQuery()->fetch();

        return \is_array($row) ? $this->castImport($row) : null;
    }

    /**
     * Remove import rows that were never applied.
     */
    public function dropStalePreviews(int $treeId, int $olderThan): array
    {
        $query = $this->connection->getQueryBuilder();
        $query->select('id')
            ->from('memories_gen_imports')
            ->where($query->expr()->eq('tree_id', $query->createNamedParameter($treeId, IQueryBuilder::PARAM_INT)))
            ->andWhere($query->expr()->eq('status', $query->createNamedParameter('preview')))
            ->andWhere($query->expr()->lt('imported_at', $query->createNamedParameter($olderThan, IQueryBuilder::PARAM_INT)))
        ;

        $ids = array_map(
            static fn (array $row) => (int) $row['id'],
            $query->executeQuery()->fetchAllAssociative(),
        );
        if ([] === $ids) {
            return [];
        }

        $delete = $this->connection->getQueryBuilder();
        $delete->delete('memories_gen_imports')
            ->where($delete->expr()->in('id', $delete->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
        ;
        $delete->executeStatement();

        return $ids;
    }

    // ------------------------------------------------------------ conflicts

    /**
     * List the open questions of a tree.
     *
     * @return list<array<string, mixed>>
     */
    public function listConflicts(int $treeId, string $status = 'open'): array
    {
        $query = $this->connection->getQueryBuilder();
        $query->select('*')
            ->from('memories_gen_conflicts')
            ->where($query->expr()->eq('tree_id', $query->createNamedParameter($treeId, IQueryBuilder::PARAM_INT)))
        ;

        if ('' !== $status) {
            $query->andWhere($query->expr()->eq('status', $query->createNamedParameter($status)));
        }

        $query->orderBy('id', 'DESC')->setMaxResults(500);

        return array_map($this->castConflict(...), $query->executeQuery()->fetchAllAssociative());
    }

    /**
     * Get one conflict row.
     *
     * @return null|array<string, mixed>
     */
    public function getConflict(int $conflictId): ?array
    {
        $query = $this->connection->getQueryBuilder();
        $query->select('*')
            ->from('memories_gen_conflicts')
            ->where($query->expr()->eq('id', $query->createNamedParameter($conflictId, IQueryBuilder::PARAM_INT)))
        ;

        $row = $query->executeQuery()->fetch();

        return \is_array($row) ? $this->castConflict($row) : null;
    }

    /**
     * Close a conflict.
     */
    public function resolveConflict(int $conflictId, string $status, string $uid): void
    {
        $query = $this->connection->getQueryBuilder();
        $query->update('memories_gen_conflicts')
            ->set('status', $query->createNamedParameter($status))
            ->set('resolved_at', $query->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
            ->set('resolved_by', $query->createNamedParameter($uid))
            ->where($query->expr()->eq('id', $query->createNamedParameter($conflictId, IQueryBuilder::PARAM_INT)))
        ;
        $query->executeStatement();
    }

    /**
     * Fold one person into another after the user confirmed they are the same.
     *
     * The surviving row keeps its id, so any mapping that pointed at it is
     * untouched; a mapping of the absorbed person moves across if the target
     * has none.
     */
    public function mergePeople(int $keepId, int $mergeId): void
    {
        if ($keepId === $mergeId) {
            return;
        }

        $this->moveMapping($mergeId, $keepId);

        // Move the family memberships, ignoring the ones that would collide
        foreach ($this->fetchMembersOfPerson($mergeId) as $member) {
            $exists = $this->connection->getQueryBuilder();
            $exists->select('id')
                ->from('memories_gen_fmembers')
                ->where($exists->expr()->eq('family_id', $exists->createNamedParameter($member['family_id'], IQueryBuilder::PARAM_INT)))
                ->andWhere($exists->expr()->eq('person_id', $exists->createNamedParameter($keepId, IQueryBuilder::PARAM_INT)))
                ->andWhere($exists->expr()->eq('role', $exists->createNamedParameter($member['role'])))
            ;

            $query = $this->connection->getQueryBuilder();
            if (false !== $exists->executeQuery()->fetchOne()) {
                $query->delete('memories_gen_fmembers')
                    ->where($query->expr()->eq('id', $query->createNamedParameter($member['id'], IQueryBuilder::PARAM_INT)))
                ;
            } else {
                $query->update('memories_gen_fmembers')
                    ->set('person_id', $query->createNamedParameter($keepId, IQueryBuilder::PARAM_INT))
                    ->where($query->expr()->eq('id', $query->createNamedParameter($member['id'], IQueryBuilder::PARAM_INT)))
                ;
            }
            $query->executeStatement();
        }

        // Keep the identifiers of both, so the next import finds the survivor
        // through whichever of the two the file happens to carry.
        $move = $this->connection->getQueryBuilder();
        $move->update('memories_gen_pids')
            ->set('person_id', $move->createNamedParameter($keepId, IQueryBuilder::PARAM_INT))
            ->where($move->expr()->eq('person_id', $move->createNamedParameter($mergeId, IQueryBuilder::PARAM_INT)))
        ;

        try {
            $move->executeStatement();
        } catch (\Throwable) {
            // A duplicate identifier is not worth failing the merge over
            $drop = $this->connection->getQueryBuilder();
            $drop->delete('memories_gen_pids')
                ->where($drop->expr()->eq('person_id', $drop->createNamedParameter($mergeId, IQueryBuilder::PARAM_INT)))
            ;
            $drop->executeStatement();
        }

        // The surviving person takes over the cross reference of the absorbed
        // one, since that is the record the current file describes. Without
        // this the next import would find the switched off row by its cross
        // reference and bring the duplicate straight back.
        $xref = $this->connection->getQueryBuilder();
        $xref->select('xref')
            ->from('memories_gen_people')
            ->where($xref->expr()->eq('id', $xref->createNamedParameter($mergeId, IQueryBuilder::PARAM_INT)))
        ;
        $mergedXref = $xref->executeQuery()->fetchOne();

        if (!empty($mergedXref)) {
            $take = $this->connection->getQueryBuilder();
            $take->update('memories_gen_people')
                ->set('xref', $take->createNamedParameter((string) $mergedXref))
                ->set('updated_at', $take->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
                ->where($take->expr()->eq('id', $take->createNamedParameter($keepId, IQueryBuilder::PARAM_INT)))
            ;
            $take->executeStatement();
        }

        // The absorbed row stays, switched off, so that nothing that ever
        // referred to its id points at nothing.
        $query = $this->connection->getQueryBuilder();
        $query->update('memories_gen_people')
            ->set('active', $query->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))
            ->set('xref', $query->createNamedParameter(null))
            ->set('updated_at', $query->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
            ->where($query->expr()->eq('id', $query->createNamedParameter($mergeId, IQueryBuilder::PARAM_INT)))
        ;
        $query->executeStatement();
    }

    // ----------------------------------------------------------- applying

    /**
     * Write a reconciled import to the database.
     *
     * @return array<string, int> The counts recorded for the import history
     */
    public function applyPlan(int $treeId, int $importId, GedcomDocument $doc, ReconcilePlan $plan): array
    {
        $now = time();

        /** @var array<string, int> $xrefToId */
        $xrefToId = $plan->matched;

        // 1. Create a row for everyone the tree has not seen before. This is
        //    where a permanent id is handed out, once and for good.
        foreach ($plan->added as $xref) {
            $xrefToId[$xref] = $this->insertPerson($treeId, $importId, $now);
        }

        // 2. Write the current state of every person in the file
        foreach ($doc->individuals as $xref => $record) {
            $personId = $xrefToId[$xref] ?? null;
            if (null === $personId) {
                continue;
            }

            $this->updatePerson($personId, $importId, $now, $record);
            $this->replaceIdentifiers($personId, $treeId, $record);
        }

        // 3. Switch off the people the file no longer contains. Their rows
        //    and their mappings stay exactly where they are.
        if ([] !== $plan->deactivated) {
            $query = $this->connection->getQueryBuilder();
            $query->update('memories_gen_people')
                ->set('active', $query->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))
                ->set('updated_at', $query->createNamedParameter($now, IQueryBuilder::PARAM_INT))
                ->where($query->expr()->in('id', $query->createNamedParameter($plan->deactivated, IQueryBuilder::PARAM_INT_ARRAY)))
            ;
            $query->executeStatement();
        }

        // 4. Rebuild the families. Nothing a person created hangs off them,
        //    so they can be replaced wholesale; people never can.
        $this->replaceFamilies($treeId, $doc, $xrefToId, $now);

        // 5. Record what needs a decision
        $this->insertConflicts($treeId, $importId, $plan, $xrefToId, $now);

        return [
            'person_count' => \count($doc->individuals),
            'family_count' => \count($doc->families),
            'added_count' => \count($plan->added),
            'changed_count' => $plan->changedCount(),
            'removed_count' => \count($plan->deactivated),
            'restored_count' => \count($plan->reactivated),
            'conflicts_count' => $plan->conflictCount(),
        ];
    }

    /**
     * Group membership rows by family and by person.
     *
     * @param list<array{family_id: int, person_id: int, role: string, ...}> $members
     *
     * @return array{0: array<int, list<array<string, mixed>>>, 1: array<int, list<array<string, mixed>>>}
     */
    private static function groupMembers(array $members): array
    {
        $byFamily = [];
        $byPerson = [];
        foreach ($members as $member) {
            $byFamily[$member['family_id']][] = $member;
            $byPerson[$member['person_id']][] = $member;
        }

        return [$byFamily, $byPerson];
    }

    // ---------------------------------------------------------- internals

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchPeopleRows(int $treeId, bool $activeOnly, ?array $ids = null): array
    {
        $query = $this->connection->getQueryBuilder();
        $query->select('*')
            ->from('memories_gen_people')
            ->where($query->expr()->eq('tree_id', $query->createNamedParameter($treeId, IQueryBuilder::PARAM_INT)))
        ;

        if ($activeOnly) {
            $query->andWhere($query->expr()->eq('active', $query->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
        }

        if (null !== $ids) {
            if ([] === $ids) {
                return [];
            }

            $query->andWhere($query->expr()->in('id', $query->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        }

        return $query->executeQuery()->fetchAllAssociative();
    }

    /**
     * @return array<int, list<array{kind: string, value: string}>>
     */
    private function fetchIdentifiers(int $treeId): array
    {
        $query = $this->connection->getQueryBuilder();
        $query->select('person_id', 'kind', 'value')
            ->from('memories_gen_pids')
            ->where($query->expr()->eq('tree_id', $query->createNamedParameter($treeId, IQueryBuilder::PARAM_INT)))
        ;

        $out = [];
        foreach ($query->executeQuery()->fetchAllAssociative() as $row) {
            $out[(int) $row['person_id']][] = [
                'kind' => (string) $row['kind'],
                'value' => (string) $row['value'],
            ];
        }

        return $out;
    }

    /**
     * Derive who is whose parent, partner and child from the family table.
     *
     * @return array{0: array<int, list<int>>, 1: array<int, list<int>>, 2: array<int, list<int>>}
     */
    private function fetchRelations(int $treeId): array
    {
        $byFamily = [];
        foreach ($this->fetchMembers($treeId) as $member) {
            $byFamily[$member['family_id']][] = $member;
        }

        $parents = [];
        $spouses = [];
        $children = [];

        foreach ($byFamily as $members) {
            $partners = array_values(array_map(
                static fn (array $m) => $m['person_id'],
                array_filter($members, static fn (array $m) => \in_array($m['role'], self::SPOUSE_ROLES, true)),
            ));

            $kids = array_values(array_map(
                static fn (array $m) => $m['person_id'],
                array_filter($members, static fn (array $m) => 'CHIL' === $m['role']),
            ));

            foreach ($kids as $child) {
                foreach ($partners as $partner) {
                    $parents[$child][] = $partner;
                    $children[$partner][] = $child;
                }
            }

            foreach ($partners as $partner) {
                foreach ($partners as $other) {
                    if ($partner !== $other) {
                        $spouses[$partner][] = $other;
                    }
                }
            }
        }

        $unique = static fn (array $map) => array_map(
            static fn (array $ids) => array_values(array_unique($ids)),
            $map,
        );

        return [$unique($parents), $unique($spouses), $unique($children)];
    }

    /**
     * @return list<array{id: int, family_id: int, person_id: int, role: string, sort: int}>
     */
    private function fetchMembers(int $treeId): array
    {
        $query = $this->connection->getQueryBuilder();
        $query->select('id', 'family_id', 'person_id', 'role', 'sort')
            ->from('memories_gen_fmembers')
            ->where($query->expr()->eq('tree_id', $query->createNamedParameter($treeId, IQueryBuilder::PARAM_INT)))
            ->orderBy('sort')
            ->addOrderBy('id')
        ;

        return array_map(static fn (array $row) => [
            'id' => (int) $row['id'],
            'family_id' => (int) $row['family_id'],
            'person_id' => (int) $row['person_id'],
            'role' => (string) $row['role'],
            'sort' => (int) $row['sort'],
        ], $query->executeQuery()->fetchAllAssociative());
    }

    /**
     * @return list<array{id: int, family_id: int, role: string}>
     */
    private function fetchMembersOfPerson(int $personId): array
    {
        $query = $this->connection->getQueryBuilder();
        $query->select('id', 'family_id', 'role')
            ->from('memories_gen_fmembers')
            ->where($query->expr()->eq('person_id', $query->createNamedParameter($personId, IQueryBuilder::PARAM_INT)))
        ;

        return array_map(static fn (array $row) => [
            'id' => (int) $row['id'],
            'family_id' => (int) $row['family_id'],
            'role' => (string) $row['role'],
        ], $query->executeQuery()->fetchAllAssociative());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchFamilies(int $treeId): array
    {
        $query = $this->connection->getQueryBuilder();
        $query->select('*')
            ->from('memories_gen_fams')
            ->where($query->expr()->eq('tree_id', $query->createNamedParameter($treeId, IQueryBuilder::PARAM_INT)))
            ->andWhere($query->expr()->eq('active', $query->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
        ;

        return $query->executeQuery()->fetchAllAssociative();
    }

    /**
     * The Memories person each person of a tree is connected to.
     *
     * @return array<int, array{backend: string, cluster_id: string, cluster_name: string, source: string}>
     */
    private function fetchMappings(int $treeId): array
    {
        $query = $this->connection->getQueryBuilder();
        $query->select('person_id', 'backend', 'cluster_id', 'cluster_name', 'source')
            ->from('memories_gen_maps')
            ->where($query->expr()->eq('tree_id', $query->createNamedParameter($treeId, IQueryBuilder::PARAM_INT)))
        ;

        $out = [];
        foreach ($query->executeQuery()->fetchAllAssociative() as $row) {
            $out[(int) $row['person_id']] = [
                'backend' => (string) $row['backend'],
                'cluster_id' => (string) $row['cluster_id'],
                'cluster_name' => (string) ($row['cluster_name'] ?? ''),
                'source' => (string) ($row['source'] ?? 'manual'),
            ];
        }

        return $out;
    }

    /**
     * Walk out from a person along parent, partner and child links.
     *
     * @param array<int, list<array{family_id: int, person_id: int, role: string, ...}>> $byFamily
     * @param array<int, list<array{family_id: int, person_id: int, role: string, ...}>> $byPerson
     *
     * @return array<int, true>
     */
    private function collectNeighbourhood(
        int $rootId,
        array $byFamily,
        array $byPerson,
        int $up,
        int $down,
        int $maxPeople,
        bool &$truncated,
    ): array {
        $seen = [$rootId => true];

        // Ancestors, and the partners of each generation
        $frontier = [$rootId];
        for ($level = 0; $level < $up && [] !== $frontier; ++$level) {
            $next = [];
            foreach ($frontier as $personId) {
                foreach ($byPerson[$personId] ?? [] as $member) {
                    if ('CHIL' !== $member['role']) {
                        continue;
                    }

                    foreach ($byFamily[$member['family_id']] ?? [] as $other) {
                        if (\in_array($other['role'], self::SPOUSE_ROLES, true) && !isset($seen[$other['person_id']])) {
                            $seen[$other['person_id']] = true;
                            $next[] = $other['person_id'];
                        }
                    }
                }
            }
            $frontier = $next;
        }

        // Descendants, together with the other parent of each family
        $frontier = [$rootId];
        for ($level = 0; $level < $down && [] !== $frontier; ++$level) {
            $next = [];
            foreach ($frontier as $personId) {
                foreach ($byPerson[$personId] ?? [] as $member) {
                    if (!\in_array($member['role'], self::SPOUSE_ROLES, true)) {
                        continue;
                    }

                    foreach ($byFamily[$member['family_id']] ?? [] as $other) {
                        if (isset($seen[$other['person_id']])) {
                            continue;
                        }

                        $seen[$other['person_id']] = true;

                        if ('CHIL' === $other['role']) {
                            $next[] = $other['person_id'];
                        }
                    }
                }
            }
            $frontier = $next;
        }

        // Siblings of the root, so the view is not oddly lopsided
        foreach ($byPerson[$rootId] ?? [] as $member) {
            if ('CHIL' !== $member['role']) {
                continue;
            }

            foreach ($byFamily[$member['family_id']] ?? [] as $other) {
                $seen[$other['person_id']] = true;
            }
        }

        if (\count($seen) > $maxPeople) {
            $truncated = true;
            $seen = \array_slice($seen, 0, $maxPeople, true);
        }

        return $seen;
    }

    private function insertPerson(int $treeId, int $importId, int $now): int
    {
        $query = $this->connection->getQueryBuilder();
        $query->insert('memories_gen_people')->values([
            'tree_id' => $query->createNamedParameter($treeId, IQueryBuilder::PARAM_INT),
            'active' => $query->createNamedParameter(true, IQueryBuilder::PARAM_BOOL),
            'first_import' => $query->createNamedParameter($importId, IQueryBuilder::PARAM_INT),
            'last_import' => $query->createNamedParameter($importId, IQueryBuilder::PARAM_INT),
            'created_at' => $query->createNamedParameter($now, IQueryBuilder::PARAM_INT),
            'updated_at' => $query->createNamedParameter($now, IQueryBuilder::PARAM_INT),
        ]);
        $query->executeStatement();

        return $query->getLastInsertId();
    }

    private function updatePerson(int $personId, int $importId, int $now, GedcomIndividual $record): void
    {
        $birth = $record->birth->date;
        $death = $record->death->date;

        $query = $this->connection->getQueryBuilder();
        $query->update('memories_gen_people')
            ->set('xref', $query->createNamedParameter($record->xref))
            ->set('active', $query->createNamedParameter(true, IQueryBuilder::PARAM_BOOL))
            ->set('given_name', $query->createNamedParameter(mb_substr($record->given, 0, 255)))
            ->set('surname', $query->createNamedParameter(mb_substr($record->surname, 0, 255)))
            ->set('name_full', $query->createNamedParameter(mb_substr($record->nameFull, 0, 511)))
            ->set('name_norm', $query->createNamedParameter(mb_substr($record->nameKey(), 0, 511)))
            ->set('sex', $query->createNamedParameter($record->sex))
            ->set('birth_date', $query->createNamedParameter(mb_substr($birth->raw, 0, 128)))
            ->set('birth_y', $query->createNamedParameter($birth->year, IQueryBuilder::PARAM_INT))
            ->set('birth_m', $query->createNamedParameter($birth->month, IQueryBuilder::PARAM_INT))
            ->set('birth_d', $query->createNamedParameter($birth->day, IQueryBuilder::PARAM_INT))
            ->set('birth_place', $query->createNamedParameter(mb_substr($record->birth->place, 0, 255)))
            ->set('death_date', $query->createNamedParameter(mb_substr($death->raw, 0, 128)))
            ->set('death_y', $query->createNamedParameter($death->year, IQueryBuilder::PARAM_INT))
            ->set('death_m', $query->createNamedParameter($death->month, IQueryBuilder::PARAM_INT))
            ->set('death_d', $query->createNamedParameter($death->day, IQueryBuilder::PARAM_INT))
            ->set('death_place', $query->createNamedParameter(mb_substr($record->death->place, 0, 255)))
            ->set('data', $query->createNamedParameter(json_encode($record->extra, JSON_UNESCAPED_UNICODE)))
            ->set('last_import', $query->createNamedParameter($importId, IQueryBuilder::PARAM_INT))
            ->set('updated_at', $query->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($query->expr()->eq('id', $query->createNamedParameter($personId, IQueryBuilder::PARAM_INT)))
        ;
        $query->executeStatement();
    }

    private function replaceIdentifiers(int $personId, int $treeId, GedcomIndividual $record): void
    {
        $delete = $this->connection->getQueryBuilder();
        $delete->delete('memories_gen_pids')
            ->where($delete->expr()->eq('person_id', $delete->createNamedParameter($personId, IQueryBuilder::PARAM_INT)))
        ;
        $delete->executeStatement();

        foreach ($record->identifiers as $identifier) {
            $insert = $this->connection->getQueryBuilder();
            $insert->insert('memories_gen_pids')->values([
                'person_id' => $insert->createNamedParameter($personId, IQueryBuilder::PARAM_INT),
                'tree_id' => $insert->createNamedParameter($treeId, IQueryBuilder::PARAM_INT),
                'kind' => $insert->createNamedParameter(mb_substr($identifier['kind'], 0, 32)),
                'value' => $insert->createNamedParameter(mb_substr($identifier['value'], 0, 191)),
            ]);

            try {
                $insert->executeStatement();
            } catch (\Throwable) {
                // A file that repeats an identifier is not a reason to fail
            }
        }
    }

    /**
     * @param array<string, int> $xrefToId
     */
    private function replaceFamilies(int $treeId, GedcomDocument $doc, array $xrefToId, int $now): void
    {
        foreach (['memories_gen_fmembers', 'memories_gen_fams'] as $table) {
            $delete = $this->connection->getQueryBuilder();
            $delete->delete($table)
                ->where($delete->expr()->eq('tree_id', $delete->createNamedParameter($treeId, IQueryBuilder::PARAM_INT)))
            ;
            $delete->executeStatement();
        }

        foreach ($doc->families as $xref => $family) {
            $insert = $this->connection->getQueryBuilder();
            $insert->insert('memories_gen_fams')->values([
                'tree_id' => $insert->createNamedParameter($treeId, IQueryBuilder::PARAM_INT),
                'xref' => $insert->createNamedParameter(mb_substr($xref, 0, 64)),
                'active' => $insert->createNamedParameter(true, IQueryBuilder::PARAM_BOOL),
                'marr_date' => $insert->createNamedParameter(mb_substr($family->marriage->date->raw, 0, 128)),
                'marr_y' => $insert->createNamedParameter($family->marriage->date->year, IQueryBuilder::PARAM_INT),
                'marr_place' => $insert->createNamedParameter(mb_substr($family->marriage->place, 0, 255)),
                'div_date' => $insert->createNamedParameter(mb_substr($family->divorce->date->raw, 0, 128)),
                'created_at' => $insert->createNamedParameter($now, IQueryBuilder::PARAM_INT),
                'updated_at' => $insert->createNamedParameter($now, IQueryBuilder::PARAM_INT),
            ]);
            $insert->executeStatement();

            $familyId = $insert->getLastInsertId();

            $members = [];
            foreach ($family->partners as $partner) {
                $members[] = [$partner['xref'], $partner['pedi'] ?: 'PART', '', 0];
            }
            foreach ($family->children as $index => $child) {
                $members[] = [$child, 'CHIL', '', $index];
            }

            foreach ($members as [$memberXref, $role, $pedigree, $sort]) {
                $personId = $xrefToId[$memberXref] ?? null;
                if (null === $personId) {
                    continue;
                }

                $memberInsert = $this->connection->getQueryBuilder();
                $memberInsert->insert('memories_gen_fmembers')->values([
                    'tree_id' => $memberInsert->createNamedParameter($treeId, IQueryBuilder::PARAM_INT),
                    'family_id' => $memberInsert->createNamedParameter($familyId, IQueryBuilder::PARAM_INT),
                    'person_id' => $memberInsert->createNamedParameter($personId, IQueryBuilder::PARAM_INT),
                    'role' => $memberInsert->createNamedParameter($role),
                    'pedigree' => $memberInsert->createNamedParameter($pedigree),
                    'sort' => $memberInsert->createNamedParameter($sort, IQueryBuilder::PARAM_INT),
                ]);

                try {
                    $memberInsert->executeStatement();
                } catch (\Throwable) {
                    // Same person listed twice in one role
                }
            }
        }
    }

    /**
     * @param array<string, int> $xrefToId
     */
    private function insertConflicts(int $treeId, int $importId, ReconcilePlan $plan, array $xrefToId, int $now): void
    {
        // Questions from an earlier import that nobody answered are replaced,
        // since the new import has just re-examined the same people.
        $delete = $this->connection->getQueryBuilder();
        $delete->delete('memories_gen_conflicts')
            ->where($delete->expr()->eq('tree_id', $delete->createNamedParameter($treeId, IQueryBuilder::PARAM_INT)))
            ->andWhere($delete->expr()->eq('status', $delete->createNamedParameter('open')))
        ;
        $delete->executeStatement();

        foreach ($plan->conflicts as $conflict) {
            $personId = $conflict->personId;

            // An ambiguity is about a record that has just become a person
            if (null === $personId && null !== $conflict->xref) {
                $personId = $xrefToId[$conflict->xref] ?? null;
            }

            $insert = $this->connection->getQueryBuilder();
            $insert->insert('memories_gen_conflicts')->values([
                'tree_id' => $insert->createNamedParameter($treeId, IQueryBuilder::PARAM_INT),
                'import_id' => $insert->createNamedParameter($importId, IQueryBuilder::PARAM_INT),
                'kind' => $insert->createNamedParameter($conflict->kind),
                'person_id' => $insert->createNamedParameter($personId, IQueryBuilder::PARAM_INT),
                'xref' => $insert->createNamedParameter(null !== $conflict->xref ? mb_substr($conflict->xref, 0, 64) : null),
                'detail' => $insert->createNamedParameter(json_encode([
                    'candidates' => $conflict->candidates,
                    'detail' => $conflict->detail,
                ], JSON_UNESCAPED_UNICODE)),
                'status' => $insert->createNamedParameter('open'),
                'created_at' => $insert->createNamedParameter($now, IQueryBuilder::PARAM_INT),
            ]);
            $insert->executeStatement();
        }
    }

    // ------------------------------------------------------------ casting

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function castTree(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'folder_id' => (int) $row['folder_id'],
            'folder_path' => (string) ($row['folder_path'] ?? ''),
            'created_at' => (int) $row['created_at'],
            'updated_at' => (int) $row['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function castPerson(array $row): array
    {
        $person = [
            'id' => (int) $row['id'],
            'tree_id' => (int) $row['tree_id'],
            'xref' => (string) ($row['xref'] ?? ''),
            'active' => (bool) $row['active'],
            'given' => (string) ($row['given_name'] ?? ''),
            'surname' => (string) ($row['surname'] ?? ''),
            'name' => (string) ($row['name_full'] ?? ''),
            'sex' => (string) ($row['sex'] ?? ''),
            'birth' => [
                'date' => (string) ($row['birth_date'] ?? ''),
                'y' => null !== $row['birth_y'] ? (int) $row['birth_y'] : null,
                'place' => (string) ($row['birth_place'] ?? ''),
            ],
            'death' => [
                'date' => (string) ($row['death_date'] ?? ''),
                'y' => null !== $row['death_y'] ? (int) $row['death_y'] : null,
                'place' => (string) ($row['death_place'] ?? ''),
            ],
            'data' => json_decode((string) ($row['data'] ?? ''), true) ?: [],
            'mapping' => null,
        ];

        if (!empty($row['map_cluster_id'])) {
            $person['mapping'] = [
                'backend' => (string) $row['map_backend'],
                'cluster_id' => (string) $row['map_cluster_id'],
                'cluster_name' => (string) ($row['map_cluster_name'] ?? ''),
                'source' => (string) ($row['map_source'] ?? 'manual'),
            ];
        }

        return $person;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function castImport(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'tree_id' => (int) $row['tree_id'],
            'filename' => (string) ($row['filename'] ?? ''),
            'checksum' => (string) ($row['checksum'] ?? ''),
            'filesize' => (int) $row['filesize'],
            'status' => (string) $row['status'],
            'person_count' => (int) $row['person_count'],
            'family_count' => (int) $row['family_count'],
            'added_count' => (int) $row['added_count'],
            'changed_count' => (int) $row['changed_count'],
            'removed_count' => (int) $row['removed_count'],
            'restored_count' => (int) $row['restored_count'],
            'conflicts_count' => (int) $row['conflicts_count'],
            'report' => json_decode((string) ($row['report'] ?? ''), true) ?: [],
            'uid' => (string) ($row['uid'] ?? ''),
            'imported_at' => (int) $row['imported_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function castConflict(array $row): array
    {
        $detail = json_decode((string) ($row['detail'] ?? ''), true) ?: [];

        return [
            'id' => (int) $row['id'],
            'tree_id' => (int) $row['tree_id'],
            'import_id' => null !== $row['import_id'] ? (int) $row['import_id'] : null,
            'kind' => (string) $row['kind'],
            'person_id' => null !== $row['person_id'] ? (int) $row['person_id'] : null,
            'xref' => (string) ($row['xref'] ?? ''),
            'candidates' => $detail['candidates'] ?? [],
            'detail' => $detail['detail'] ?? [],
            'status' => (string) $row['status'],
            'created_at' => (int) $row['created_at'],
        ];
    }
}
