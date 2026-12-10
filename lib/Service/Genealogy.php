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

namespace OCA\Memories\Service;

use OCA\Memories\AppInfo\Application;
use OCA\Memories\ClustersBackend;
use OCA\Memories\Db\GenealogyQuery;
use OCA\Memories\Exceptions;
use OCA\Memories\Genealogy\GedcomDocument;
use OCA\Memories\Genealogy\GedcomParser;
use OCA\Memories\Genealogy\MappingMatcher;
use OCA\Memories\Genealogy\ReconcilePlan;
use OCA\Memories\Genealogy\Reconciler;
use OCA\Memories\Settings\SystemConfig;
use OCA\Memories\Util;
use OCP\Constants;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IAppConfig;
use OCP\IGroupManager;

/**
 * Family trees, and who is allowed to see them.
 *
 * A tree belongs to an archive folder, and that is the whole permission
 * model. Whether somebody may open a tree is decided by asking the file
 * system whether they can reach that folder, which means team folder and
 * group folder rights are enforced without Memories keeping a second, and
 * inevitably diverging, list of who may see what.
 */
final class Genealogy
{
    /** People backends a genealogical person can be mapped to. */
    public const BACKENDS = ['xmpfaces', 'recognize', 'facerecognition'];

    /** Largest GEDCOM file we accept, in bytes. */
    public const MAX_UPLOAD = 64 * 1024 * 1024;

    /** How long an unconfirmed import preview is kept. */
    public const PREVIEW_TTL = 3600;

    /** Folder inside the app data directory where previews are staged. */
    private const STAGE_FOLDER = 'genealogy';

    private ?ISimpleFolder $stageFolder = null;

    public function __construct(
        private GenealogyQuery $query,
        private IAppDataFactory $appDataFactory,
        private SystemConfig $systemConfig,
        private Util $util,
        private IAppConfig $appConfig,
        private IGroupManager $groupManager,
    ) {}

    // ---------------------------------------------------------- permissions

    /**
     * The archive folders the current user can see.
     *
     * These are the timeline paths and their immediate subfolders, which is
     * where the archives of this installation live ("Kernfamilie",
     * "Familie - mütterlicherseits", ...).
     *
     * @return list<array{folder_id: int, name: string, path: string, writable: bool}>
     */
    public function getArchives(): array
    {
        $uid = $this->util->getUID();
        $userFolder = $this->util->getUserFolder($uid);

        $archives = [];
        $seen = [];

        foreach ($this->systemConfig->getTimelinePaths($uid) as $path) {
            try {
                $node = $userFolder->get($path);
            } catch (NotFoundException) {
                continue;
            }

            if (!$node instanceof Folder || !$node->isReadable()) {
                continue;
            }

            foreach ([$node, ...$this->subfolders($node)] as $folder) {
                $id = $folder->getId();
                if (isset($seen[$id])) {
                    continue;
                }

                $seen[$id] = true;
                $archives[] = [
                    'folder_id' => $id,
                    'name' => $folder->getName(),
                    'path' => (string) $userFolder->getRelativePath($folder->getPath()),
                    'writable' => (bool) ($folder->getPermissions() & Constants::PERMISSION_UPDATE),
                ];
            }
        }

        usort($archives, static fn (array $a, array $b) => strnatcasecmp($a['path'], $b['path']));

        return $archives;
    }

    /**
     * The trees the current user is allowed to open.
     *
     * @return list<array<string, mixed>>
     */
    public function getTrees(): array
    {
        $archives = $this->getArchives();

        $trees = self::filterByArchives(
            $this->query->getTrees(array_map(
                static fn (array $archive) => $archive['folder_id'],
                $archives,
            )),
            $archives,
        );

        foreach ($trees as &$tree) {
            $tree['last_import'] = $this->query->listImports($tree['id'], 1)[0] ?? null;
        }

        return $trees;
    }

    /**
     * Keep only the trees that sit in one of these archive folders, and note
     * for each whether it may be changed.
     *
     * The archives are the folders the file system reported as reachable for
     * this user, so a tree in an archive they cannot open never survives this
     * filter. It is a separate, pure function so that the rule can be tested
     * without a server behind it.
     *
     * @param list<array<string, mixed>>                                              $trees
     * @param list<array{folder_id: int, name: string, path: string, writable: bool}> $archives
     *
     * @return list<array<string, mixed>>
     */
    public static function filterByArchives(array $trees, array $archives): array
    {
        $byFolder = [];
        foreach ($archives as $archive) {
            $byFolder[$archive['folder_id']] = $archive;
        }

        $out = [];
        foreach ($trees as $tree) {
            $archive = $byFolder[$tree['folder_id']] ?? null;
            if (null === $archive) {
                continue;
            }

            $tree['writable'] = $archive['writable'];
            $tree['archive'] = $archive['name'];
            $out[] = $tree;
        }

        return $out;
    }

    /**
     * Get a tree the user may read, or fail.
     *
     * This is the single gate every read endpoint goes through. A tree in an
     * archive the user cannot reach is indistinguishable from one that does
     * not exist, which is deliberate.
     *
     * @return array<string, mixed>
     */
    public function assertRead(int $treeId): array
    {
        $tree = $this->query->getTree($treeId)
            ?? throw Exceptions::NotFound("tree {$treeId}");

        $folder = $this->folderFor($tree)
            ?? throw Exceptions::Forbidden("tree {$treeId}");

        $tree['writable'] = (bool) ($folder->getPermissions() & Constants::PERMISSION_UPDATE);
        $tree['archive'] = $folder->getName();

        return $tree;
    }

    /**
     * Get a tree the user may change, or fail.
     *
     * @return array<string, mixed>
     */
    public function assertWrite(int $treeId): array
    {
        $tree = $this->assertRead($treeId);

        if (!$tree['writable']) {
            throw Exceptions::Forbidden("tree {$treeId} is read only");
        }

        return $tree;
    }

    /**
     * Check that the user may create a tree in this archive folder.
     *
     * @return array{folder_id: int, name: string, path: string, writable: bool}
     */
    public function assertArchiveWritable(int $folderId): array
    {
        foreach ($this->getArchives() as $archive) {
            if ($archive['folder_id'] === $folderId) {
                if (!$archive['writable']) {
                    throw Exceptions::Forbidden("archive {$folderId} is read only");
                }

                return $archive;
            }
        }

        throw Exceptions::NotFound("archive {$folderId}");
    }

    /**
     * Get a person, checking that its tree may be read.
     *
     * @return array{person: array<string, mixed>, tree: array<string, mixed>}
     */
    public function assertPerson(int $personId): array
    {
        $person = $this->query->getPerson($personId)
            ?? throw Exceptions::NotFound("person {$personId}");

        return ['person' => $person, 'tree' => $this->assertRead($person['tree_id'])];
    }

    // ------------------------------------------------------ hidden branches

    /**
     * Whether the current user may hide branches and see hidden ones.
     *
     * Hiding is meant to tidy the tree for the whole family, so it is left
     * to the Nextcloud admins rather than to everybody who can write in the
     * archive.
     */
    public function canHide(): bool
    {
        return $this->groupManager->isAdmin($this->util->getUID());
    }

    /**
     * The people an admin hid in a tree, each with their branch.
     *
     * Stored in the app config, keyed by tree, so it survives every GEDCOM
     * update: it names permanent person ids, never cross references.
     *
     * @return int[]
     */
    public function getHiddenAnchors(int $treeId): array
    {
        $raw = $this->appConfig->getValueString(Application::APPNAME, self::hiddenKey($treeId), '[]');
        $ids = json_decode($raw, true);

        return \is_array($ids) ? array_values(array_unique(array_map('intval', $ids))) : [];
    }

    /**
     * Ids of every person the current user may not see in a tree.
     *
     * Empty for admins, who see hidden people marked instead.
     *
     * @return array<int, true>
     */
    public function hiddenForCurrentUser(int $treeId): array
    {
        if ($this->canHide()) {
            return [];
        }

        return $this->query->getHiddenIds($treeId, $this->getHiddenAnchors($treeId));
    }

    /**
     * Hide or show a person together with their branch.
     */
    public function setHidden(int $personId, bool $hidden): void
    {
        if (!$this->canHide()) {
            throw Exceptions::Forbidden('only admins can hide people');
        }

        ['person' => $person] = $this->assertPerson($personId);
        $treeId = (int) $person['tree_id'];

        $anchors = array_values(array_filter($this->getHiddenAnchors($treeId), static fn (int $id) => $id !== $personId));
        if ($hidden) {
            $anchors[] = $personId;
        }

        if ([] === $anchors) {
            $this->appConfig->deleteKey(Application::APPNAME, self::hiddenKey($treeId));
        } else {
            $this->appConfig->setValueString(Application::APPNAME, self::hiddenKey($treeId), json_encode($anchors));
        }
    }

    /**
     * Forget the hidden people of a tree that is being deleted.
     */
    public function clearHidden(int $treeId): void
    {
        $this->appConfig->deleteKey(Application::APPNAME, self::hiddenKey($treeId));
    }

    // -------------------------------------------------------------- import

    /**
     * Parse an uploaded GEDCOM, work out what it would change, and stage it.
     *
     * Nothing is written to the tree here. The file is kept aside and the
     * caller gets the diff to show; only {@see applyImport} touches data.
     *
     * @return array<string, mixed>
     */
    public function stageImport(int $treeId, string $tmpPath, string $filename): array
    {
        $tree = $this->assertWrite($treeId);

        $size = (int) @filesize($tmpPath);
        if ($size <= 0) {
            throw Exceptions::BadRequest('The uploaded file is empty');
        }
        if ($size > self::MAX_UPLOAD) {
            throw Exceptions::BadRequest('The uploaded file is too large');
        }

        $content = @file_get_contents($tmpPath);
        if (false === $content) {
            throw Exceptions::BadRequest('The uploaded file could not be read');
        }

        $doc = GedcomParser::parse($content);
        if ([] === $doc->individuals) {
            throw Exceptions::BadRequest('The file contains no people; is it really a GEDCOM export?');
        }

        // Read the tree once and use it for both the plan and the preview
        $existing = $this->query->getPeopleForReconcile($treeId);
        $plan = Reconciler::reconcile($existing, $doc);

        // Forget previews nobody confirmed, so they do not pile up
        $this->cleanStale($treeId);

        $importId = $this->query->createImport(
            treeId: $treeId,
            filename: $filename,
            checksum: hash('sha256', $content),
            filesize: $size,
            uid: $this->util->getUID(),
            report: [
                'header' => $doc->header,
                'warnings' => \array_slice($doc->warnings, 0, 50),
            ],
        );

        $this->stage()->newFile($this->stageName($importId), $content);

        return [
            'import_id' => $importId,
            'tree' => $tree,
            'filename' => $filename,
            'header' => $doc->header,
            'warnings' => \array_slice($doc->warnings, 0, 50),
            'person_count' => \count($doc->individuals),
            'family_count' => \count($doc->families),
            'summary' => $plan->summary(),
            'preview' => self::previewDetails($existing, $doc, $plan),
        ];
    }

    /**
     * Apply a staged import.
     *
     * The plan is computed again from the stored file rather than trusted
     * from the preview, so a tree that changed in the meantime is handled
     * correctly instead of being written over with stale decisions.
     *
     * @return array<string, mixed>
     */
    public function applyImport(int $importId): array
    {
        $import = $this->query->getImport($importId)
            ?? throw Exceptions::NotFound("import {$importId}");

        $tree = $this->assertWrite($import['tree_id']);

        if ('preview' !== $import['status']) {
            throw Exceptions::BadRequest('This import was already applied');
        }

        $content = $this->readStaged($importId);
        $doc = GedcomParser::parse($content);

        $counts = $this->util->transaction(function () use ($import, $importId, $doc) {
            $plan = $this->plan($import['tree_id'], $doc);

            return $this->query->applyPlan($import['tree_id'], $importId, $doc, $plan);
        });

        $this->query->finishImport($importId, 'applied', $counts, [
            'header' => $doc->header,
            'warnings' => \array_slice($doc->warnings, 0, 50),
        ]);

        $this->discardStagedFile($importId);

        return ['tree' => $tree, 'import_id' => $importId, 'counts' => $counts];
    }

    /**
     * Throw away a staged import that was never confirmed.
     */
    public function cancelImport(int $importId): void
    {
        $import = $this->query->getImport($importId)
            ?? throw Exceptions::NotFound("import {$importId}");

        $this->assertWrite($import['tree_id']);

        if ('preview' !== $import['status']) {
            throw Exceptions::BadRequest('This import was already applied');
        }

        $this->query->finishImport($importId, 'cancelled', [], []);
        $this->discardStagedFile($importId);
    }

    // ------------------------------------------------------------ mappings

    /**
     * The Memories people that could be mapped to.
     *
     * Only the backends that are actually switched on are asked, and each of
     * them scopes its clusters to what the current user may see.
     *
     * @return list<array{backend: string, id: int|string, name: string, count: int}>
     */
    public function getMemoriesPeople(): array
    {
        $people = [];

        foreach (self::BACKENDS as $name) {
            try {
                $backend = ClustersBackend\Manager::get($name);
                if (!$backend->isEnabled()) {
                    continue;
                }

                foreach ($backend->getClusters(0) as $cluster) {
                    $label = trim((string) ($cluster['name'] ?? ''));
                    if ('' === $label) {
                        continue; // unnamed clusters cannot be matched by name
                    }

                    $people[] = [
                        'backend' => $name,
                        'id' => $cluster['cluster_id'],
                        'name' => $label,
                        'count' => (int) ($cluster['count'] ?? 0),
                    ];
                }
            } catch (\Throwable) {
                continue; // a backend that misbehaves must not break the page
            }
        }

        usort($people, static fn (array $a, array $b) => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

        return $people;
    }

    /**
     * Suggestions for the people of a tree that are not mapped yet.
     *
     * @param list<array<string, mixed>> $people From {@see GenealogyQuery::listPeople}
     *
     * @return array<int, list<array<string, mixed>>> Person id to suggestions
     */
    public function suggestMappings(int $treeId, array $people): array
    {
        $clusters = $this->getMemoriesPeople();
        if ([] === $clusters) {
            return [];
        }

        // How often a name occurs in the whole tree, not just on this page,
        // so that "unique" really means unique.
        $all = $this->query->listPeople($treeId, 'all', '', 0, 500)['people'];
        $counts = MappingMatcher::nameCounts(array_map(
            static fn (array $person) => ['given' => $person['given'], 'surname' => $person['surname']],
            $all,
        ));

        $out = [];
        foreach ($people as $person) {
            if (null !== $person['mapping']) {
                continue;
            }

            $suggestions = MappingMatcher::suggest(
                ['given' => $person['given'], 'surname' => $person['surname']],
                $clusters,
                $counts,
            );

            if ([] !== $suggestions) {
                $out[$person['id']] = $suggestions;
            }
        }

        return $out;
    }

    /**
     * Connect a person to a Memories person.
     */
    public function setMapping(int $personId, string $backend, string $clusterId, string $source = 'manual'): void
    {
        ['person' => $person] = $this->assertPerson($personId);
        $tree = $this->assertWrite($person['tree_id']);

        if (!\in_array($backend, self::BACKENDS, true)) {
            throw Exceptions::BadRequest("Unknown people backend '{$backend}'");
        }

        // Only clusters the user can actually see may be mapped, so a mapping
        // can never be used to point at photos somebody else owns.
        $name = null;
        foreach ($this->getMemoriesPeople() as $cluster) {
            if ($cluster['backend'] === $backend && (string) $cluster['id'] === $clusterId) {
                $name = $cluster['name'];

                break;
            }
        }

        if (null === $name) {
            throw Exceptions::NotFound("person {$clusterId} in {$backend}");
        }

        $this->query->setMapping(
            personId: $personId,
            treeId: $tree['id'],
            backend: $backend,
            clusterId: $clusterId,
            clusterName: $name,
            source: 'auto' === $source ? 'auto' : 'manual',
            uid: $this->util->getUID(),
        );
    }

    /**
     * Remove the Memories connection of a person.
     */
    public function deleteMapping(int $personId): void
    {
        ['person' => $person] = $this->assertPerson($personId);
        $this->assertWrite($person['tree_id']);

        $this->query->deleteMapping($personId);
    }

    // ----------------------------------------------------------- internals

    /**
     * Run the reconciler for a tree against a parsed document.
     */
    public function plan(int $treeId, GedcomDocument $doc): ReconcilePlan
    {
        return Reconciler::reconcile($this->query->getPeopleForReconcile($treeId), $doc);
    }

    private static function hiddenKey(int $treeId): string
    {
        return "genealogy_hidden_{$treeId}";
    }

    /**
     * The details behind the numbers of an import preview.
     *
     * @param list<\OCA\Memories\Genealogy\ExistingPerson> $existing
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private static function previewDetails(array $existing, GedcomDocument $doc, ReconcilePlan $plan): array
    {
        $byId = [];
        foreach ($existing as $person) {
            $byId[$person->id] = $person;
        }

        $added = [];
        foreach (\array_slice($plan->added, 0, 50) as $xref) {
            $record = $doc->individuals[$xref];
            $added[] = ['name' => $record->displayName(), 'life' => $record->birth->date->yearString()];
        }

        $changed = [];
        foreach ($plan->changes as $xref => $fields) {
            $fields = array_values(array_diff($fields, ['xref']));
            if ([] === $fields || \count($changed) >= 50) {
                continue;
            }

            $person = $byId[$plan->matched[$xref]] ?? null;
            $changed[] = [
                'id' => $plan->matched[$xref],
                'was' => $person?->displayName() ?? '',
                'now' => $doc->individuals[$xref]->displayName(),
                'fields' => $fields,
            ];
        }

        $removed = [];
        foreach (\array_slice($plan->deactivated, 0, 50) as $personId) {
            $person = $byId[$personId] ?? null;
            $removed[] = [
                'id' => $personId,
                'name' => $person?->displayName() ?? '',
                'life' => $person?->lifespan() ?? '',
                'mapped' => $person?->hasMapping ?? false,
            ];
        }

        $conflicts = [];
        foreach (\array_slice($plan->conflicts, 0, 50) as $conflict) {
            $conflicts[] = $conflict->toArray();
        }

        return [
            'added' => $added,
            'changed' => $changed,
            'removed' => $removed,
            'conflicts' => $conflicts,
        ];
    }

    /**
     * The archive folder of a tree, as the current user sees it, or null if
     * they cannot see it at all.
     */
    private function folderFor(array $tree): ?Folder
    {
        $nodes = $this->util->getUserFolder()->getById((int) $tree['folder_id']);

        foreach ($nodes as $node) {
            if ($node instanceof Folder && $node->isReadable()) {
                return $node;
            }
        }

        return null;
    }

    /**
     * The immediate subfolders of a folder, skipping hidden ones.
     *
     * @return list<Folder>
     */
    private function subfolders(Folder $folder): array
    {
        $out = [];

        foreach ($folder->getDirectoryListing() as $node) {
            if ($node instanceof Folder && $node->isReadable() && !str_starts_with($node->getName(), '.')) {
                $out[] = $node;
            }
        }

        return $out;
    }

    /**
     * The app data folder uploaded GEDCOM files are staged in.
     *
     * A staged file lives only between the preview and the confirmation, and
     * is deleted as soon as the import is applied or cancelled. It is kept as
     * a file rather than in the database so that a tree of several thousand
     * people does not turn into a multi megabyte row on a small server.
     */
    private function stage(): ISimpleFolder
    {
        if (null !== $this->stageFolder) {
            return $this->stageFolder;
        }

        $appData = $this->appDataFactory->get(Application::APPNAME);

        try {
            return $this->stageFolder = $appData->getFolder(self::STAGE_FOLDER);
        } catch (NotFoundException) {
            return $this->stageFolder = $appData->newFolder(self::STAGE_FOLDER);
        }
    }

    private function stageName(int $importId): string
    {
        return "import-{$importId}.ged";
    }

    private function readStaged(int $importId): string
    {
        try {
            return $this->stage()->getFile($this->stageName($importId))->getContent();
        } catch (\Throwable) {
            throw Exceptions::NotFound("The staged file of import {$importId} is gone; please upload it again");
        }
    }

    private function discardStagedFile(int $importId): void
    {
        try {
            $this->stage()->getFile($this->stageName($importId))->delete();
        } catch (\Throwable) {
            // Already gone
        }
    }

    /**
     * Drop previews that were never confirmed, with their staged files.
     */
    private function cleanStale(int $treeId): void
    {
        foreach ($this->query->dropStalePreviews($treeId, time() - self::PREVIEW_TTL) as $importId) {
            $this->discardStagedFile($importId);
        }
    }
}
