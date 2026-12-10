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

namespace OCA\Memories\Controller;

use OCA\Memories\AppInfo\Application;
use OCA\Memories\Db\GenealogyQuery;
use OCA\Memories\Exceptions;
use OCA\Memories\Genealogy\ReconcileConflict;
use OCA\Memories\Service\Genealogy;
use OCA\Memories\Settings\SystemConfig;
use OCA\Memories\Util;
use OCP\AppFramework\ApiController;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\IRequest;

/**
 * API for family trees.
 *
 * Every endpoint that names a tree, a person, an import or a conflict starts
 * by asking {@see Genealogy} whether the current user may touch it. Hiding
 * the menu entry is not access control; this is.
 */
final class GenealogyController extends ApiController
{
    public function __construct(
        IRequest $request,
        private Genealogy $genealogy,
        private GenealogyQuery $genealogyQuery,
        private SystemConfig $systemConfig,
        private Util $util,
    ) {
        parent::__construct(Application::APPNAME, $request);
    }

    /**
     * The archive folders the user could put a tree in.
     */
    #[NoAdminRequired]
    public function archives(): Http\Response
    {
        return $this->util->guardEx(fn () => new Http\JSONResponse([
            'archives' => $this->service()->getArchives(),
        ], Http::STATUS_OK));
    }

    /**
     * The trees the user may open.
     */
    #[NoAdminRequired]
    public function trees(): Http\Response
    {
        return $this->util->guardEx(fn () => new Http\JSONResponse([
            'trees' => $this->service()->getTrees(),
        ], Http::STATUS_OK));
    }

    /**
     * Create a tree in an archive folder.
     */
    #[NoAdminRequired]
    public function createTree(string $name = '', int $folderId = 0): Http\Response
    {
        return $this->util->guardEx(function () use ($name, $folderId) {
            $archive = $this->service()->assertArchiveWritable($folderId);

            $name = trim($name) ?: $archive['name'];
            $id = $this->query()->createTree($name, $folderId, $archive['path']);

            return new Http\JSONResponse($this->service()->assertRead($id), Http::STATUS_OK);
        });
    }

    /**
     * Rename a tree.
     */
    #[NoAdminRequired]
    public function updateTree(int $id, string $name = ''): Http\Response
    {
        return $this->util->guardEx(function () use ($id, $name) {
            $this->service()->assertWrite($id);

            if ('' === trim($name)) {
                throw Exceptions::MissingParameter('name');
            }

            $this->query()->renameTree($id, trim($name));

            return new Http\JSONResponse($this->service()->assertRead($id), Http::STATUS_OK);
        });
    }

    /**
     * Delete a tree with everything in it.
     */
    #[NoAdminRequired]
    public function deleteTree(int $id): Http\Response
    {
        return $this->util->guardEx(function () use ($id) {
            $this->service()->assertWrite($id);
            $this->query()->deleteTree($id);
            $this->service()->clearHidden($id);

            return new Http\JSONResponse([], Http::STATUS_OK);
        });
    }

    /**
     * Get the tree graph, or a part of it around one person.
     *
     * @param int $root Person to centre on, or 0 for the whole tree
     * @param int $up   Generations of ancestors to include
     * @param int $down Generations of descendants to include
     */
    #[NoAdminRequired]
    public function graph(int $id, int $root = 0, int $up = 4, int $down = 4): Http\Response
    {
        return $this->util->guardEx(function () use ($id, $root, $up, $down) {
            $tree = $this->service()->assertRead($id);

            // A root from another tree would leak which people exist there
            if ($root > 0) {
                $person = $this->query()->getPerson($root);
                if (null === $person || $person['tree_id'] !== $id) {
                    throw Exceptions::NotFound("person {$root}");
                }
            }

            $canHide = $this->service()->canHide();
            $anchors = $this->service()->getHiddenAnchors($id);

            // A hidden person cannot be the centre for somebody who may not see them
            if ($root > 0 && !$canHide && isset($this->query()->getHiddenIds($id, $anchors)[$root])) {
                throw Exceptions::NotFound("person {$root}");
            }

            $graph = $this->query()->getGraph(
                treeId: $id,
                rootId: $root > 0 ? $root : null,
                up: max(0, min($up, 12)),
                down: max(0, min($down, 12)),
                hiddenAnchors: $anchors,
                showHidden: $canHide,
            );

            return new Http\JSONResponse([
                'tree' => $tree,
                ...$graph,
                'can_hide' => $canHide,
            ], Http::STATUS_OK);
        });
    }

    /**
     * List the people of a tree, for the mapping table.
     *
     * @param string $filter  all, unmapped, mapped or inactive
     * @param bool   $suggest Also compute mapping suggestions
     */
    #[NoAdminRequired]
    public function people(
        int $id,
        string $filter = 'all',
        string $search = '',
        int $offset = 0,
        int $limit = 100,
        bool $suggest = false,
    ): Http\Response {
        return $this->util->guardEx(function () use ($id, $filter, $search, $offset, $limit, $suggest) {
            $this->service()->assertRead($id);

            if (!\in_array($filter, ['all', 'unmapped', 'mapped', 'inactive'], true)) {
                throw Exceptions::BadRequest('Invalid parameter filter');
            }

            $hidden = array_keys($this->service()->hiddenForCurrentUser($id));
            $page = $this->query()->listPeople($id, $filter, $search, $offset, $limit, $hidden);

            return new Http\JSONResponse([
                ...$page,
                'suggestions' => $suggest
                    ? $this->service()->suggestMappings($id, $page['people'])
                    : new \stdClass(),
            ], Http::STATUS_OK);
        });
    }

    /**
     * Get one person with everything the detail panel shows.
     */
    #[NoAdminRequired]
    public function person(int $id): Http\Response
    {
        return $this->util->guardEx(function () use ($id) {
            ['person' => $person, 'tree' => $tree] = $this->service()->assertPerson($id);

            // Answer exactly as for a person that does not exist
            if (isset($this->service()->hiddenForCurrentUser((int) $tree['id'])[$id])) {
                throw Exceptions::NotFound("person {$id}");
            }

            return new Http\JSONResponse(['person' => $person, 'tree' => $tree], Http::STATUS_OK);
        });
    }

    /**
     * Hide a person together with their partners and ancestors.
     *
     * No NoAdminRequired: Nextcloud lets only admins call this. Everybody
     * else no longer gets the people of the branch from any endpoint.
     */
    public function hidePerson(int $id): Http\Response
    {
        return $this->util->guardEx(function () use ($id) {
            $this->service()->setHidden($id, true);

            return new Http\JSONResponse([], Http::STATUS_OK);
        });
    }

    /**
     * Show a hidden person and their branch again (admins only).
     */
    public function showPerson(int $id): Http\Response
    {
        return $this->util->guardEx(function () use ($id) {
            $this->service()->setHidden($id, false);

            return new Http\JSONResponse([], Http::STATUS_OK);
        });
    }

    /**
     * The Memories people that a genealogical person can be mapped to.
     */
    #[NoAdminRequired]
    public function memoriesPeople(): Http\Response
    {
        return $this->util->guardEx(fn () => new Http\JSONResponse([
            'people' => $this->service()->getMemoriesPeople(),
        ], Http::STATUS_OK));
    }

    /**
     * Connect a person to a Memories person.
     */
    #[NoAdminRequired]
    public function setMapping(int $id, string $backend = '', string $clusterId = ''): Http\Response
    {
        return $this->util->guardEx(function () use ($id, $backend, $clusterId) {
            if ('' === $backend || '' === $clusterId) {
                throw Exceptions::MissingParameter('backend and clusterId');
            }

            $this->service()->setMapping($id, $backend, $clusterId);

            return new Http\JSONResponse($this->query()->getPerson($id), Http::STATUS_OK);
        });
    }

    /**
     * Remove the Memories connection of a person.
     */
    #[NoAdminRequired]
    public function deleteMapping(int $id): Http\Response
    {
        return $this->util->guardEx(function () use ($id) {
            $this->service()->deleteMapping($id);

            return new Http\JSONResponse($this->query()->getPerson($id), Http::STATUS_OK);
        });
    }

    /**
     * Upload a GEDCOM and get back what it would change.
     *
     * Nothing is written yet; the answer is the preview the user confirms.
     */
    #[NoAdminRequired]
    public function import(int $id): Http\Response
    {
        return $this->util->guardEx(function () use ($id) {
            $file = $this->request->getUploadedFile('file');

            if (!\is_array($file) || !isset($file['tmp_name'])) {
                throw Exceptions::MissingParameter('file');
            }

            if (UPLOAD_ERR_OK !== ($file['error'] ?? UPLOAD_ERR_NO_FILE)) {
                throw Exceptions::BadRequest('The file was not uploaded completely');
            }

            if (!is_uploaded_file($file['tmp_name'])) {
                throw Exceptions::BadRequest('Invalid upload');
            }

            $result = $this->service()->stageImport(
                treeId: $id,
                tmpPath: $file['tmp_name'],
                filename: basename((string) ($file['name'] ?? 'family.ged')),
            );

            return new Http\JSONResponse($result, Http::STATUS_OK);
        });
    }

    /**
     * Apply a staged import.
     */
    #[NoAdminRequired]
    public function applyImport(int $id): Http\Response
    {
        return $this->util->guardEx(fn () => new Http\JSONResponse(
            $this->service()->applyImport($id),
            Http::STATUS_OK,
        ));
    }

    /**
     * Discard a staged import.
     */
    #[NoAdminRequired]
    public function cancelImport(int $id): Http\Response
    {
        return $this->util->guardEx(function () use ($id) {
            $this->service()->cancelImport($id);

            return new Http\JSONResponse([], Http::STATUS_OK);
        });
    }

    /**
     * The import history of a tree.
     */
    #[NoAdminRequired]
    public function imports(int $id): Http\Response
    {
        return $this->util->guardEx(function () use ($id) {
            $this->service()->assertRead($id);

            return new Http\JSONResponse([
                'imports' => $this->query()->listImports($id),
            ], Http::STATUS_OK);
        });
    }

    /**
     * The open questions of a tree.
     */
    #[NoAdminRequired]
    public function conflicts(int $id, string $status = 'open'): Http\Response
    {
        return $this->util->guardEx(function () use ($id, $status) {
            $this->service()->assertRead($id);

            $conflicts = $this->query()->listConflicts($id, $status);

            // Attach the people involved, so the UI can render a row without
            // a request per conflict.
            $ids = [];
            foreach ($conflicts as $conflict) {
                if (null !== $conflict['person_id']) {
                    $ids[$conflict['person_id']] = true;
                }
                foreach ($conflict['candidates'] as $candidate) {
                    $ids[(int) $candidate['id']] = true;
                }
            }

            $people = [];
            foreach (array_keys($ids) as $personId) {
                $person = $this->query()->getPerson($personId);
                if (null !== $person && $person['tree_id'] === $id) {
                    $people[$personId] = $person;
                }
            }

            return new Http\JSONResponse([
                'conflicts' => $conflicts,
                'people' => $people,
            ], Http::STATUS_OK);
        });
    }

    /**
     * Answer one of the open questions.
     *
     * @param string $action One of merge, separate, keep or unmap
     * @param int    $target The person to keep when merging
     */
    #[NoAdminRequired]
    public function resolveConflict(int $id, string $action = '', int $target = 0): Http\Response
    {
        return $this->util->guardEx(function () use ($id, $action, $target) {
            $conflict = $this->query()->getConflict($id)
                ?? throw Exceptions::NotFound("conflict {$id}");

            $this->service()->assertWrite($conflict['tree_id']);

            switch ($action) {
                case 'merge':
                    if (ReconcileConflict::AMBIGUOUS !== $conflict['kind']) {
                        throw Exceptions::BadRequest('This question cannot be answered by merging');
                    }

                    if (0 === $target || null === $conflict['person_id']) {
                        throw Exceptions::MissingParameter('target');
                    }

                    // Only a person the conflict actually offered may be chosen
                    $offered = array_map(static fn (array $c) => (int) $c['id'], $conflict['candidates']);
                    if (!\in_array($target, $offered, true)) {
                        throw Exceptions::BadRequest('That person was not one of the candidates');
                    }

                    // The older person survives, because that is the one a
                    // photo mapping is hanging off.
                    $this->util->transaction(fn () => $this->query()->mergePeople($target, $conflict['person_id']));

                    break;

                case 'unmap':
                    if (null === $conflict['person_id']) {
                        throw Exceptions::BadRequest('This question has no person to unmap');
                    }

                    $this->service()->deleteMapping($conflict['person_id']);

                    break;

                case 'separate':
                case 'keep':
                    break; // nothing to change, the question is simply answered

                default:
                    throw Exceptions::BadRequest("Unknown action '{$action}'");
            }

            $this->query()->resolveConflict($id, 'separate' === $action ? 'ignored' : 'resolved', $this->util->getUID());

            return new Http\JSONResponse([], Http::STATUS_OK);
        });
    }

    /**
     * Get the service, refusing everything while the feature is switched off.
     *
     * The flag is checked here rather than in the frontend, so a direct call
     * to the API is turned away just the same.
     */
    private function service(): Genealogy
    {
        if (!$this->systemConfig->get('memories.genealogy.enabled')) {
            throw Exceptions::NotEnabled('Genealogy');
        }

        return $this->genealogy;
    }

    private function query(): GenealogyQuery
    {
        return $this->genealogyQuery;
    }
}
