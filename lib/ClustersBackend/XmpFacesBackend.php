<?php

declare(strict_types=1);

/**
 * @copyright Copyright (c) 2024 Varun Patil <radialapps@gmail.com>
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

namespace OCA\Memories\ClustersBackend;

use OCA\Memories\Db\SQL;
use OCA\Memories\Db\TimelineQuery;
use OCA\Memories\Settings\SystemConfig;
use OCA\Memories\Util;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\IRequest;

/**
 * People imported from face regions embedded in the files themselves.
 *
 * This is the counterpart of RecognizeBackend for libraries that were already
 * tagged elsewhere, typically in digiKam. No face detection is involved: the
 * indexer copies the regions out of the file metadata and this backend reads
 * them back.
 *
 * Clusters are keyed by the person's name rather than by a per-user clustering
 * run, so the same person is one cluster for every user who can see the photos.
 */
final class XmpFacesBackend extends Backend
{
    use PeopleBackendUtils;

    public const CLUSTER_TYPE = 'xmpfaces';

    public function __construct(
        protected TimelineQuery $tq,
        protected IRequest $request,
        protected Covers $covers,
        protected SystemConfig $systemConfig,
        protected Util $util,
    ) {}

    #[\Override]
    public static function appName(): string
    {
        return 'Metadata Faces';
    }

    #[\Override]
    public static function clusterType(): string
    {
        return self::CLUSTER_TYPE;
    }

    #[\Override]
    public function isEnabled(): bool
    {
        return (bool) $this->systemConfig->get('memories.xmp_faces.enabled');
    }

    #[\Override]
    public function transformDayQuery(IQueryBuilder &$query, bool $aggregate): void
    {
        if (!$this->isEnabled()) {
            throw \OCA\Memories\Exceptions::NotEnabled(self::appName());
        }

        // The route carries "uid/name" for consistency with the other people
        // backends, but these clusters are not owned by a user
        $parts = explode('/', (string) $this->request->getParam('xmpfaces'));
        $name = array_pop($parts);
        if (null === $name || '' === $name) {
            throw new \Exception('Invalid person query');
        }

        if (!$aggregate) {
            // A file may contain several people
            $query->selectAlias('mxf.id', 'faceid');

            // Face rect for the viewer
            if ($this->request->getParam('facerect')) {
                $query->selectAlias('mxf.w', 'face_w')
                    ->selectAlias('mxf.h', 'face_h')
                    ->selectAlias('mxf.x', 'face_x')
                    ->selectAlias('mxf.y', 'face_y')
                ;
            }
        }

        // Join with the person, by ID or by name
        $nameField = is_numeric($name) ? 'mxp.id' : 'mxp.name';
        $query->innerJoin('m', 'memories_xmp_persons', 'mxp', $query->expr()->eq(
            $nameField,
            $query->createNamedParameter($name),
        ));

        // Join with the faces of that person
        $query->innerJoin('m', 'memories_xmp_faces', 'mxf', $query->expr()->andX(
            $query->expr()->eq('mxf.fileid', 'm.fileid'),
            $query->expr()->eq('mxf.person_id', 'mxp.id'),
        ));
    }

    #[\Override]
    public function transformDayPost(array &$row): void
    {
        // Only set when facerect was requested
        if (!isset($row['face_w'])) {
            return;
        }

        $row['facerect'] = [
            'w' => (float) $row['face_w'],
            'h' => (float) $row['face_h'],
            'x' => (float) $row['face_x'],
            'y' => (float) $row['face_y'],
        ];

        unset($row['face_w'], $row['face_h'], $row['face_x'], $row['face_y']);
    }

    #[\Override]
    public function getClustersInternal(int $fileid = 0): array
    {
        $query = $this->tq->getBuilder();

        // SELECT all people and how many photos they appear in
        $count = $query->func()->count(SQL::distinct($query, 'm.fileid'), 'count');
        $query->select('mxp.id', 'mxp.name', $count)->from('memories_xmp_persons', 'mxp');

        // WHERE there are faces for this person
        $query->innerJoin('mxp', 'memories_xmp_faces', 'mxf', $query->expr()->eq('mxp.id', 'mxf.person_id'));

        // WHERE these items are memories indexed photos
        $query->innerJoin('mxf', 'memories', 'm', $query->expr()->eq('m.fileid', 'mxf.fileid'));

        // WHERE these photos are in the user's requested folder recursively
        // This is what scopes the people list to the current user
        $query = $this->tq->filterFilecache($query);

        // WHERE these clusters contain fileid if specified
        if ($fileid > 0) {
            $query->andWhere($query->expr()->eq('mxf.fileid', $query->createNamedParameter($fileid, \PDO::PARAM_INT)));
        }

        // GROUP by person
        $query->addGroupBy('mxp.id');
        $query->addGroupBy('mxp.name');

        // ORDER by number of photos
        $query->addOrderBy('count', 'DESC');
        $query->addOrderBy('mxp.id'); // tie-breaker

        // SELECT to get all covers
        $query = SQL::materialize($query, 'mxp');
        $this->covers->selectCover(
            query: $query,
            type: self::clusterType(),
            clusterTable: 'mxp',
            clusterTableId: 'id',
            objectTable: 'memories_xmp_faces',
            objectTableObjectId: 'id',
            objectTableClusterId: 'person_id',
        );

        // SELECT etag for the cover
        // The cover is a face, so the actual file is needed for the etag
        $query = SQL::materialize($query, 'mxp');
        $cfSq = $this->tq->getBuilder();
        $cfSq->select('fileid')
            ->from('memories_xmp_faces', 'mxf')
            ->where($cfSq->expr()->eq('mxf.id', 'mxp.cover'))
            ->setMaxResults(1)
        ;
        $this->tq->selectEtag($query, SQL::subquery($query, $cfSq), 'cover_etag');

        // FETCH all people
        $people = $this->tq->executeQueryWithCTEs($query)->fetchAllAssociative();

        // Post process
        foreach ($people as &$row) {
            $row['id'] = (int) $row['id'];
            $row['count'] = (int) $row['count'];

            // These clusters are not owned by anyone, but the people routes carry
            // a user segment. Report the current user so the links resolve; the
            // segment is ignored when the query comes back in.
            $row['user_id'] = $this->util->getUID();
        }

        return $people;
    }

    #[\Override]
    public static function getClusterId(array $cluster): int|string
    {
        return $cluster['id'];
    }

    #[\Override]
    public function getPhotos(string $name, ?int $limit = null, ?int $fileid = null): array
    {
        $personId = $this->nameToClusterId($name);
        if (false === $personId) {
            return [];
        }

        $query = $this->tq->getBuilder();

        // SELECT faces for this person
        $query->select(
            'mxf.id AS faceid',
            'mxf.person_id',
            'mxf.fileid AS file_id',    // Get actual file
            'mxf.x',                    // Image cropping
            'mxf.y',
            'mxf.w AS width',
            'mxf.h AS height',
            'm.w as image_width',       // Scoring
            'm.h as image_height',
            'm.fileid',
            'm.datetaken',              // Just in case, for postgres
        )->from('memories_xmp_faces', 'mxf');

        // WHERE the face belongs to this person
        $query->where($query->expr()->eq('mxf.person_id', $query->createNamedParameter($personId, \PDO::PARAM_INT)));

        // WHERE these photos are memories indexed
        $query->innerJoin('mxf', 'memories', 'm', $query->expr()->eq('m.fileid', 'mxf.fileid'));

        // WHERE these photos are in the user's requested folder recursively
        $query = $this->tq->filterFilecache($query);

        // Previews and portraits are cropped to the face, which a video does
        // not have: it names who is in it, so it only shows in the timeline
        if (null !== $limit) {
            $query->andWhere($query->expr()->neq('m.isvideo', $query->expr()->literal(1)));
        }

        // LIMIT results
        if (-6 === $limit) {
            $this->covers->filterCover(
                query: $query,
                type: self::clusterType(),
                objectTable: 'mxf',
                objectTableObjectId: 'id',
                objectTableClusterId: 'person_id',
            );
        } elseif (null !== $limit) {
            $query->setMaxResults($limit);
        }

        // Filter by fileid if specified
        if (null !== $fileid) {
            $query->andWhere($query->expr()->eq('mxf.fileid', $query->createNamedParameter($fileid, \PDO::PARAM_INT)));
        }

        // Sort by date taken so we get recent photos
        $query->addOrderBy('m.datetaken', 'DESC');
        $query->addOrderBy('m.fileid', 'DESC'); // tie-breaker

        return $this->tq->executeQueryWithCTEs($query)->fetchAllAssociative();
    }

    #[\Override]
    public function sortPhotosForPreview(array &$photos): void
    {
        $this->sortByScores($photos);
    }

    #[\Override]
    public function getPreviewBlob(ISimpleFile $file, array $photo): array
    {
        return $this->cropFace($file, $photo, 1.5);
    }

    #[\Override]
    public function getPreviewQuality(): int
    {
        return 2048;
    }

    #[\Override]
    public function getCoverObjId(array $photo): int
    {
        return (int) $photo['faceid'];
    }

    #[\Override]
    public function getClusterIdFrom(array $photo): int
    {
        return (int) $photo['person_id'];
    }

    #[\Override]
    public function setCover(array $photo, bool $manual = false): void
    {
        $this->covers->setBackendCover($this, $photo, $manual);
    }

    /**
     * Resolve a cluster identifier to a person ID.
     *
     * Accepts a bare ID, a name, or the "uid/name" form used by the routes.
     */
    private function nameToClusterId(string $name): false|int
    {
        if (is_numeric($name)) {
            return (int) $name;
        }

        // Drop the user part of "uid/name" if present
        $parts = explode('/', $name);
        $name = array_pop($parts);
        if (null === $name || '' === $name) {
            return false;
        }

        // A numeric ID may have been prefixed with a user
        if (is_numeric($name)) {
            return (int) $name;
        }

        $query = $this->tq->getBuilder();
        $query->select('id')
            ->from('memories_xmp_persons')
            ->where($query->expr()->eq('name', $query->createNamedParameter($name)))
        ;

        if ($id = $query->executeQuery()->fetchOne()) {
            return (int) $id;
        }

        return false;
    }
}
