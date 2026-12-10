<?php

declare(strict_types=1);

namespace OCA\Memories\Service;

use OC\Files\Search\SearchBinaryOperator;
use OC\Files\Search\SearchComparison;
use OC\Files\Search\SearchOrder;
use OC\Files\Search\SearchQuery;
use OCA\Memories\Settings\SystemConfig;
use OCA\Memories\Util;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\Files\Search\ISearchBinaryOperator;
use OCP\Files\Search\ISearchComparison;
use OCP\Files\Search\ISearchOperator;
use OCP\Files\Search\ISearchOrder;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IPreview;

/**
 * Read-only discovery of historical documents (diary pages, postcards,
 * letters, certificates, scans) for the Documents view.
 *
 * Documents are classified purely by their location: everything below a
 * folder named after self::folderName() (default "Dokumente") inside one
 * of the user's timeline paths is a document. There is no document
 * database, no OCR and no extra metadata; the files stay plain Nextcloud
 * files.
 *
 * Everything in here goes through the Nextcloud node and search APIs, so
 * mounts (team folders, group folders, external storages) work as usual
 * and their permissions are enforced by the server rather than by us.
 */
final class Documents
{
    /** Default number of documents per page. */
    public const PAGE_SIZE = 100;

    /** Largest page a client may ask for. */
    public const MAX_PAGE_SIZE = 500;

    /** Suffix of a scanned original that has a transcription next to it. */
    public const ORIGINAL_SUFFIX = '_Original.pdf';

    /** Suffix of the transcription of an original. */
    public const TEXT_SUFFIX = '_Text.pdf';

    /** How long the discovered document roots are cached. */
    private const ROOT_CACHE_TTL = 60 * 60;

    private ICache $rootCache;
    private ?Folder $userFolderCache = null;

    public function __construct(
        ICacheFactory $cacheFactory,
        private IPreview $preview,
        private SystemConfig $systemConfig,
        private Util $util,
    ) {
        $this->rootCache = $cacheFactory->createLocal('memories:documents');
    }

    /**
     * Name of the folder that marks a document tree.
     */
    public static function folderName(): string
    {
        $name = trim((string) \OCP\Server::get(SystemConfig::class)->get('memories.documents.folder_name'));

        return '' !== $name ? $name : 'Dokumente';
    }

    /**
     * Check if a path segment is the document folder marker.
     */
    public static function isFolderName(string $name): bool
    {
        return self::folderName() === $name;
    }

    /**
     * Check whether a filesystem path lies inside a document folder.
     *
     * @param string $path Any path with '/' separators
     */
    public static function isInDocumentFolder(string $path): bool
    {
        $needle = '/'.self::folderName().'/';

        return str_contains(rtrim($path, '/').'/', $needle);
    }

    /**
     * MIME types that are shown in the Documents view.
     *
     * @return string[]
     */
    public static function mimetypes(): array
    {
        /** @var array<array-key, mixed> $mimes */
        $mimes = \OCP\Server::get(SystemConfig::class)->get('memories.documents.mimetypes');

        $mimes = array_values(array_filter(array_map(
            static fn (mixed $mime) => \is_string($mime) ? trim($mime) : '',
            $mimes,
        ), static fn (string $mime) => '' !== $mime));

        return $mimes ?: ['application/pdf', 'image/jpeg'];
    }

    /**
     * Name of the transcription that belongs to an original, if the name
     * follows the convention "<name>_Original.pdf" / "<name>_Text.pdf".
     */
    public static function textNameFor(string $name): ?string
    {
        return str_ends_with($name, self::ORIGINAL_SUFFIX)
            ? substr($name, 0, -\strlen(self::ORIGINAL_SUFFIX)).self::TEXT_SUFFIX
            : null;
    }

    /**
     * Name of the original a transcription belongs to, if any.
     */
    public static function originalNameFor(string $name): ?string
    {
        return str_ends_with($name, self::TEXT_SUFFIX)
            ? substr($name, 0, -\strlen(self::TEXT_SUFFIX)).self::ORIGINAL_SUFFIX
            : null;
    }

    /**
     * Check if a category name is a single, safe path segment.
     */
    public static function isValidCategory(string $category): bool
    {
        return '' !== $category
            && '.' !== $category
            && '..' !== $category
            && !str_contains($category, '/')
            && !str_contains($category, '\\');
    }

    /**
     * Get the first level subfolders of all document roots.
     *
     * These are used as a simple filter/navigation in the UI; they are not
     * metadata and are not stored anywhere.
     *
     * @return string[] Category names, naturally sorted
     */
    public function getCategories(): array
    {
        $names = [];

        foreach ($this->getRoots() as $root) {
            foreach ($root->getDirectoryListing() as $node) {
                if (!$node instanceof Folder || !$node->isReadable()) {
                    continue;
                }

                // Hidden folders are not shown anywhere else in Memories either
                if (str_starts_with($node->getName(), '.')) {
                    continue;
                }

                $names[$node->getName()] = true;
            }
        }

        $names = array_keys($names);
        usort($names, static fn (string $a, string $b) => strnatcasecmp($a, $b));

        return $names;
    }

    /**
     * List one page of documents.
     *
     * Sources (document roots, or the category folder inside each root) are
     * paginated one after the other, so the offset stays bounded per source
     * and no recursive listing of the whole tree is ever built in memory.
     *
     * @param null|string $category Only list this subfolder of the roots
     * @param int         $src      Index of the source to continue with
     * @param int         $offset   Offset inside that source
     * @param int         $limit    Maximum number of documents to return
     *
     * @return array{files: list<array>, next: null|array{src: int, offset: int}}
     */
    public function getDocuments(?string $category, int $src, int $offset, int $limit): array
    {
        $sources = $this->getSources($category);
        $limit = max(1, min($limit, self::MAX_PAGE_SIZE));

        $index = max(0, $src);
        $skip = max(0, $offset);

        /** @var list<array> $files */
        $files = [];
        $next = null;

        while ($index < \count($sources) && \count($files) < $limit) {
            $remaining = $limit - \count($files);
            $source = $sources[$index];

            /** @var Folder $folder */
            $folder = $source['folder'];
            $nodes = $folder->search($this->searchQuery($remaining, $skip));

            foreach ($nodes as $node) {
                // A transcription is shown together with its original, so
                // it is not listed on its own while the original exists
                if ($node instanceof File && !$this->hasOriginal($node)) {
                    $files[] = $this->toDocument($node, $source);
                }
            }

            // A full page means there may be more documents in this source.
            // Transcriptions are skipped above, so a page can come back short
            // of the limit; keep reading this source until it is filled.
            if (\count($nodes) >= $remaining) {
                $skip += \count($nodes);
                $next = ['src' => $index, 'offset' => $skip];

                continue;
            }

            // This source is exhausted; continue with the next one
            ++$index;
            $skip = 0;
            $next = null;
        }

        // Every source read to its end: there is nothing after this page
        if ($index >= \count($sources)) {
            $next = null;
        }

        return ['files' => $files, 'next' => $next];
    }

    /**
     * Get the document root folders of the current user.
     *
     * @return Folder[] ordered by path
     */
    public function getRoots(): array
    {
        $userFolder = $this->userFolder();

        $roots = [];
        foreach ($this->getRootPaths() as $path) {
            try {
                $node = $userFolder->get($path);
            } catch (NotFoundException) {
                continue; // cached path is stale
            }

            if ($node instanceof Folder && $node->isReadable()) {
                $roots[] = $node;
            }
        }

        return $roots;
    }

    /**
     * Get the paths of all document roots, relative to the user folder.
     *
     * The result is cached, since this walks the timeline paths looking for
     * folders with the document name (same approach as the .nomedia scan).
     *
     * @return string[]
     */
    public function getRootPaths(): array
    {
        $uid = $this->util->getUID();
        $userFolder = $this->userFolder();
        $name = self::folderName();

        // Collect the configured timeline paths. The document view is
        // deliberately limited to these; we never scan the whole account.
        $tops = [];
        $etag = "{$uid}:{$name}";
        foreach ($this->systemConfig->getTimelinePaths($uid) as $path) {
            try {
                $node = $userFolder->get($path);
            } catch (NotFoundException) {
                continue;
            }

            if (!$node instanceof Folder || !$node->isReadable()) {
                continue;
            }

            $tops[] = $node;
            $etag .= ":{$node->getEtag()}";
        }

        // Return the cached list if the timeline paths did not change
        $key = md5($etag);
        if (\is_array($cached = $this->rootCache->get($key))) {
            return $cached;
        }

        $query = new SearchQuery(
            new SearchComparison(ISearchComparison::COMPARE_EQUAL, 'name', $name),
            0,
            0,
            [],
            $this->util->getUser(),
        );

        /** @var string[] $paths */
        $paths = [];
        foreach ($tops as $top) {
            // The timeline path itself may be the document folder
            if (self::isFolderName($top->getName())) {
                $paths[] = (string) $userFolder->getRelativePath($top->getPath());
            }

            foreach ($top->search($query) as $node) {
                if (!$node instanceof Folder || !$node->isReadable()) {
                    continue;
                }

                if ($relative = $userFolder->getRelativePath($node->getPath())) {
                    $paths[] = $relative;
                }
            }
        }

        $paths = self::dropNested(array_values(array_unique(array_filter($paths))));
        $this->rootCache->set($key, $paths, self::ROOT_CACHE_TTL);

        return $paths;
    }

    /**
     * Remove paths that are inside another path of the same list.
     *
     * A document folder inside a document folder is listed only once, by its
     * outermost folder, so documents are never returned twice.
     *
     * @param string[] $paths
     *
     * @return string[]
     */
    public static function dropNested(array $paths): array
    {
        sort($paths);

        $result = [];
        foreach ($paths as $path) {
            $parent = end($result);
            if (false !== $parent && str_starts_with($path.'/', $parent.'/')) {
                continue;
            }

            $result[] = $path;
        }

        return $result;
    }

    /**
     * Get (and remember) the user folder for this request.
     */
    private function userFolder(): Folder
    {
        return $this->userFolderCache ??= $this->util->getUserFolder();
    }

    /**
     * Get the folders to list documents from.
     *
     * @param null|string $category Only use this subfolder of each root
     *
     * @return list<array{folder: Folder, root: string, label: string}>
     */
    private function getSources(?string $category): array
    {
        $userFolder = $this->userFolder();

        $sources = [];
        foreach ($this->getRoots() as $root) {
            $relative = (string) $userFolder->getRelativePath($root->getPath());

            // Name of the archive folder holding this document folder,
            // e.g. "Kernfamilie". Empty if the root has no parent folder.
            $label = \dirname($relative);
            $label = \in_array($label, ['.', '/', '', \DIRECTORY_SEPARATOR], true)
                ? '' : basename($label);

            $folder = $root;
            if (null !== $category) {
                try {
                    $node = $root->get($category);
                } catch (NotFoundException) {
                    continue;
                }

                if (!$node instanceof Folder || !$node->isReadable()) {
                    continue;
                }

                $folder = $node;
            }

            $sources[] = [
                'folder' => $folder,
                'root' => $relative,
                'label' => $label,
            ];
        }

        return $sources;
    }

    /**
     * Build the search query for one page of one source.
     */
    private function searchQuery(int $limit, int $offset): SearchQuery
    {
        return new SearchQuery(
            $this->mimeOperator(),
            $limit,
            $offset,
            [new SearchOrder(ISearchOrder::DIRECTION_DESCENDING, 'mtime')],
            $this->util->getUser(),
        );
    }

    /**
     * Build the MIME type filter for the configured document types.
     */
    private function mimeOperator(): ISearchOperator
    {
        $comparisons = array_map(
            static fn (string $mime) => new SearchComparison(
                str_contains($mime, '%') ? ISearchComparison::COMPARE_LIKE : ISearchComparison::COMPARE_EQUAL,
                'mimetype',
                $mime,
            ),
            self::mimetypes(),
        );

        if (1 === \count($comparisons)) {
            return $comparisons[0];
        }

        return new SearchBinaryOperator(ISearchBinaryOperator::OPERATOR_OR, $comparisons);
    }

    /**
     * Whether a file is the transcription of an original next to it.
     */
    private function hasOriginal(File $file): bool
    {
        $original = self::originalNameFor($file->getName());

        return null !== $original && $this->sibling($file, $original) instanceof File;
    }

    /**
     * A readable file of the given name in the same folder.
     */
    private function sibling(File $file, string $name): ?File
    {
        try {
            $node = $file->getParent()->get($name);
        } catch (NotFoundException) {
            return null;
        }

        return $node instanceof File && $node->isReadable() ? $node : null;
    }

    /**
     * Convert a file node to the response type of the Documents API.
     *
     * @param array{folder: Folder, root: string, label: string} $source
     */
    private function toDocument(File $file, array $source): array
    {
        // Two paths: one relative to the user folder, which is what the
        // Nextcloud viewer takes, and one relative to the document root for
        // display, e.g. "/Postkarten/Karte1958.jpg".
        $userFolder = $this->userFolder();
        $relative = (string) $userFolder->getRelativePath($file->getPath());
        $filename = str_starts_with($relative, $source['root'].'/')
            ? substr($relative, \strlen($source['root']))
            : $relative;

        // The transcription of a scanned original travels with it
        $textName = self::textNameFor($file->getName());
        $textFile = null !== $textName ? $this->sibling($file, $textName) : null;
        $text = null === $textFile ? null : [
            'fileid' => $textFile->getId(),
            'path' => (string) $userFolder->getRelativePath($textFile->getPath()),
            'basename' => $textFile->getName(),
            'etag' => $textFile->getEtag(),
            'size' => $textFile->getSize(),
        ];

        return [
            'text' => $text,
            'fileid' => $file->getId(),
            'path' => $relative,
            'basename' => $file->getName(),
            'mimetype' => $file->getMimeType(),
            'etag' => $file->getEtag(),
            'mtime' => $file->getMTime(),
            'size' => $file->getSize(),
            'filename' => $filename,
            'label' => $source['label'],
            'haspreview' => $this->preview->isAvailable($file),
        ];
    }
}
