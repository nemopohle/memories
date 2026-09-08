<?php

declare(strict_types=1);

namespace OCA\Memories\Db;

use OCA\Memories\Service\XmpFaces;
use OCA\Memories\Settings\SystemConfig;
use OCA\Memories\Util;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

trait TimelineWriteXmpFaces
{
    protected IDBConnection $connection;
    protected LoggerInterface $logger;

    /**
     * Delete people that no longer have any faces.
     *
     * Retagging photos leaves behind people nobody is tagged in any more. They
     * are invisible to users, since the cluster list only reports people with
     * photos, but they are pruned so the table cannot grow without bound.
     */
    public function cleanupXmpPersons(): void
    {
        $facesQuery = $this->connection->getQueryBuilder();
        $facesQuery->select($facesQuery->expr()->literal(1))
            ->from('memories_xmp_faces', 'mxf')
            ->where($facesQuery->expr()->eq('mxf.person_id', '*PREFIX*memories_xmp_persons.id'))
        ;

        $query = $this->connection->getQueryBuilder();
        $query->delete('memories_xmp_persons')
            ->where(SQL::notExists($query, $facesQuery))
            ->executeStatement()
        ;
    }

    /**
     * Import the people tagged inside a file's metadata.
     *
     * The file is the source of truth: every face for the file is replaced on
     * each run, so renaming a person, retagging a photo or removing a person in
     * digiKam all take effect on the next index of that file.
     *
     * @param int                  $fileId  The file ID
     * @param array<string, mixed> $exif    Exif data for the file
     * @param bool                 $isNew   Whether the file is new to the index
     * @param bool                 $isVideo Whether the file is a video
     */
    protected function updateXmpFaces(int $fileId, array $exif, bool $isNew, bool $isVideo): void
    {
        if (!SystemConfig::get('memories.xmp_faces.enabled')) {
            return;
        }

        // Videos carry no region metadata worth importing
        if ($isVideo) {
            return;
        }

        try {
            $faces = XmpFaces::parse($exif);

            // A file that is new to the index has nothing to clear, so skip the
            // delete entirely. This keeps indexing a library without any face
            // regions as cheap as it was before.
            if (!$faces && $isNew) {
                return;
            }

            // Resolve the people before opening the transaction below. Creating
            // a person can conflict with another process doing the same, and
            // recovering from that inside a transaction is not portable:
            // Postgres refuses every further statement once one has failed.
            $people = [];
            foreach ($faces as $face) {
                $people[] = [$this->getOrCreateXmpPerson($face['name']), $face];
            }

            Util::transaction(function () use ($fileId, $people): void {
                $this->clearXmpFaces($fileId);

                foreach ($people as [$personId, $face]) {
                    $this->insertXmpFace($fileId, $personId, $face);
                }
            });
        } catch (\Exception $e) {
            // Face regions are supplementary metadata. Losing them must never
            // fail the index of an otherwise perfectly good photo.
            $this->logger->warning("Error importing XMP faces: {$e->getMessage()}", [
                'app' => 'memories',
                'fileid' => $fileId,
            ]);
        }
    }

    /**
     * Remove all imported faces for a file.
     */
    protected function clearXmpFaces(int $fileId): void
    {
        $query = $this->connection->getQueryBuilder();
        $query->delete('memories_xmp_faces')
            ->where($query->expr()->eq('fileid', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
            ->executeStatement()
        ;
    }

    /**
     * Insert a single face for an already resolved person.
     *
     * The faces of a file are deleted in the same transaction just before this
     * runs, and parsing yields each person at most once, so the unique index on
     * (fileid, person_id) cannot be violated here.
     *
     * @param array{name: string, x: float, y: float, w: float, h: float} $face
     */
    private function insertXmpFace(int $fileId, int $personId, array $face): void
    {
        $query = $this->connection->getQueryBuilder();
        $query->insert('memories_xmp_faces')->values([
            'person_id' => $query->createNamedParameter($personId, IQueryBuilder::PARAM_INT),
            'fileid' => $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
            'x' => $query->createNamedParameter($face['x']),
            'y' => $query->createNamedParameter($face['y']),
            'w' => $query->createNamedParameter($face['w']),
            'h' => $query->createNamedParameter($face['h']),
        ]);

        $query->executeStatement();
    }

    /**
     * Get the ID of a person, creating them if this is the first photo.
     *
     * Merging photos of one person across files is exactly this lookup: the
     * name resolves to the same row every time.
     */
    private function getOrCreateXmpPerson(string $name): int
    {
        $select = function () use ($name): false|int {
            $query = $this->connection->getQueryBuilder();
            $id = $query->select('id')
                ->from('memories_xmp_persons')
                ->where($query->expr()->eq('name', $query->createNamedParameter($name, IQueryBuilder::PARAM_STR)))
                ->executeQuery()
                ->fetchOne()
            ;

            return false === $id ? false : (int) $id;
        };

        if (false !== ($id = $select())) {
            return $id;
        }

        // Deliberately not inside a transaction: the insert below may lose a
        // race against another indexing process, and a failed statement aborts
        // the surrounding transaction entirely on Postgres.
        try {
            $query = $this->connection->getQueryBuilder();
            $query->insert('memories_xmp_persons')->values([
                'name' => $query->createNamedParameter($name, IQueryBuilder::PARAM_STR),
            ]);
            $query->executeStatement();
        } catch (\OCP\DB\Exception $e) {
            // Another process created the person between the select and the
            // insert, which is the state we wanted anyway
            if (\OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION !== $e->getReason()) {
                throw $e;
            }
        }

        // Read the ID back instead of using lastInsertId, which is deprecated
        // and needs the sequence name on some databases
        return $select() ?: throw new \Exception("Could not create person '{$name}'");
    }
}
