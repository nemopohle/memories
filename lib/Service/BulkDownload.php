<?php

declare(strict_types=1);

namespace OCA\Memories\Service;

use OCA\Memories\Db\TimelineQuery;
use OCP\Files\File;
use OCP\Files\Folder;

/**
 * What the Downloads page offers: every video, every photo, every
 * document, or all of it together.
 *
 * Photos and videos are what the timeline shows, so the same folders and
 * the same exclusions apply (archive, hidden folders, document folders).
 * Documents are everything inside the document folders, transcriptions
 * included, since those are files of their own.
 *
 * Only ids and sizes are collected here; the files are opened one at a
 * time while the archive is streamed, so nothing is ever held in memory or
 * written to disk.
 */
final class BulkDownload
{
    public const KINDS = ['videos', 'photos', 'documents', 'all'];

    public function __construct(
        private TimelineQuery $tq,
        private Documents $documents,
    ) {}

    /**
     * Number of files and their total size for each kind.
     *
     * @return array<string, array{count: int, size: float|int}>
     */
    public function summary(): array
    {
        $media = $this->media();
        $docs = $this->documentFiles();

        $sum = static fn (array $files): array => [
            'count' => \count($files),
            'size' => array_sum($files),
        ];

        $videos = array_filter($media, static fn (array $m) => $m['video']);
        $photos = array_filter($media, static fn (array $m) => !$m['video']);

        return [
            'videos' => $sum(array_column($videos, 'size', 'fileid')),
            'photos' => $sum(array_column($photos, 'size', 'fileid')),
            'documents' => $sum($docs),
            'all' => $sum(array_column($media, 'size', 'fileid') + $docs),
        ];
    }

    /**
     * File ids of one kind, in a stable order.
     *
     * @return int[]
     */
    public function fileIds(string $kind): array
    {
        $media = $this->media();

        $ids = match ($kind) {
            'videos' => array_keys(array_filter($media, static fn (array $m) => $m['video'])),
            'photos' => array_keys(array_filter($media, static fn (array $m) => !$m['video'])),
            'documents' => array_keys($this->documentFiles()),
            'all' => array_keys($media + $this->documentFiles()),
            default => throw new \InvalidArgumentException("Unknown download {$kind}"),
        };

        return array_map('intval', $ids);
    }

    /**
     * Every photo and video of the timeline.
     *
     * @return array<int, array{fileid: int, video: bool, size: float|int}>
     */
    private function media(): array
    {
        $query = $this->tq->getBuilder();
        $query->select('m.fileid', 'm.isvideo', 'dl_f.size')
            ->from('memories', 'm')
            ->innerJoin('m', 'filecache', 'dl_f', $query->expr()->eq('m.fileid', 'dl_f.fileid'))
            ->orderBy('m.datetaken', 'ASC')
            ->addOrderBy('m.fileid', 'ASC')
        ;

        $query = $this->tq->filterFilecache($query);

        $out = [];
        foreach ($this->tq->executeQueryWithCTEs($query)->fetchAllAssociative() as $row) {
            $id = (int) $row['fileid'];
            $out[$id] = [
                'fileid' => $id,
                'video' => (bool) $row['isvideo'],
                'size' => 0 + $row['size'],
            ];
        }

        return $out;
    }

    /**
     * Every file inside the document folders.
     *
     * @return array<int, float|int> size by file id
     */
    private function documentFiles(): array
    {
        $out = [];

        $walk = static function (Folder $folder) use (&$walk, &$out): void {
            foreach ($folder->getDirectoryListing() as $node) {
                if (str_starts_with($node->getName(), '.') || !$node->isReadable()) {
                    continue;
                }

                if ($node instanceof Folder) {
                    $walk($node);
                } elseif ($node instanceof File) {
                    $out[$node->getId()] = $node->getSize();
                }
            }
        };

        foreach ($this->documents->getRoots() as $root) {
            $walk($root);
        }

        return $out;
    }
}
