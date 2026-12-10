<?php

declare(strict_types=1);

namespace OCA\Memories\Controller;

use OCA\Memories\AppInfo\Application;
use OCA\Memories\Db\TimelineQuery;
use OCA\Memories\Exceptions;
use OCA\Memories\Service\Documents;
use OCA\Memories\Util;
use OCP\AppFramework\ApiController;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\IRequest;

/**
 * API for the Documents view.
 *
 * Documents are plain Nextcloud files below a folder named "Dokumente"
 * inside one of the user's timeline paths; see Service\Documents.
 */
final class DocumentsController extends ApiController
{
    public function __construct(
        IRequest $request,
        protected TimelineQuery $tq,
        protected Documents $documents,
        protected Util $util,
    ) {
        parent::__construct(Application::APPNAME, $request);
    }

    /**
     * Get the document folder categories.
     *
     * These are the first level subfolders of the document folders, e.g.
     * "Tagebücher" or "Postkarten". They are used as a filter in the UI.
     */
    #[NoAdminRequired]
    public function categories(): Http\Response
    {
        return $this->util->guardEx(function () {
            $documents = $this->documents;

            return new Http\JSONResponse([
                'folder' => Documents::folderName(),
                'roots' => \count($documents->getRootPaths()),
                'categories' => $documents->getCategories(),
            ], Http::STATUS_OK);
        });
    }

    /**
     * List one page of documents.
     *
     * @param string $category Only list this subfolder of the document folders
     * @param int    $src      Source index to continue from (see response)
     * @param int    $offset   Offset inside that source (see response)
     * @param int    $limit    Maximum number of documents to return
     */
    #[NoAdminRequired]
    public function list(
        string $category = '',
        int $src = 0,
        int $offset = 0,
        int $limit = Documents::PAGE_SIZE,
    ): Http\Response {
        return $this->util->guardEx(function () use ($category, $src, $offset, $limit) {
            // An empty category means "all documents"
            if ('' !== $category && !Documents::isValidCategory($category)) {
                throw Exceptions::BadRequest('Invalid parameter category');
            }

            $documents = $this->documents;
            $page = $documents->getDocuments('' !== $category ? $category : null, $src, $offset, $limit);

            // Add the indexed dimensions, so the viewer can lay out the image
            // without fetching the metadata of every document separately.
            $dimensions = $this->tq->getDimensions(array_map(
                static fn (array $file) => $file['fileid'],
                $page['files'],
            ));

            foreach ($page['files'] as &$file) {
                if ($dim = $dimensions[$file['fileid']] ?? null) {
                    $file['w'] = $dim['w'];
                    $file['h'] = $dim['h'];
                }
            }

            return new Http\JSONResponse($page, Http::STATUS_OK);
        });
    }
}
