import axios from '@nextcloud/axios';
import { getCurrentUser } from '@nextcloud/auth';
import { generateRemoteUrl, generateUrl } from '@nextcloud/router';

import { API } from '@services/API';

import type { IDocument, IDocumentCursor, IDocumentPage, IPhoto } from '@typings';

/**
 * Get the document categories, i.e. the first level subfolders of the
 * "Dokumente" folders inside the timeline paths. These are only used as a
 * filter; they are not metadata and are not stored anywhere.
 */
export async function getDocumentCategories(): Promise<{ folder: string; roots: number; categories: string[] }> {
  const res = await axios.get<{ folder: string; roots: number; categories: string[] }>(API.DOCUMENTS_CATEGORIES());
  return res.data;
}

/**
 * Get one page of documents.
 *
 * @param category Category (subfolder) to restrict to, if any
 * @param cursor Cursor from the previous page, if any
 * @param limit Maximum number of documents to fetch
 */
export async function getDocuments(
  category?: string | null,
  cursor?: IDocumentCursor | null,
  limit?: number,
): Promise<IDocumentPage> {
  const url = API.Q(API.DOCUMENTS_LIST(), {
    category: category || undefined,
    src: cursor?.src,
    offset: cursor?.offset,
    limit,
  });

  const res = await axios.get<IDocumentPage>(url);
  return res.data;
}

/**
 * Name of a document for display: without the extension, and without the
 * "_Original" of a scan that has a transcription.
 */
export function documentTitle(doc: IDocument): string {
  let name = doc.basename;
  const dot = name.lastIndexOf('.');
  if (dot > 0) name = name.substring(0, dot);
  if (doc.text) name = name.replace(/_Original$/, '');

  return name.replace(/_/g, ' ');
}

/**
 * URL of the Nextcloud PDF viewer page showing one file.
 *
 * This is the page files_pdfviewer itself puts in its iframe, so a PDF
 * looks the same here as in the Files app.
 *
 * @param path Path relative to the user folder
 */
export function pdfViewerUrl(path: string): string {
  // The page hands the parameter to pdf.js as it is, which fetches it like
  // a browser does a link: so the path goes in unencoded, and only the
  // query parameter itself is encoded, once, by generateUrl.
  const uid = getCurrentUser()?.uid ?? '';
  const file = new URL(generateRemoteUrl(`dav/files/${uid}`)).pathname + (path.startsWith('/') ? '' : '/') + path;

  return generateUrl('/apps/files_pdfviewer/?file={file}', { file: file.replace(/[#?]/g, encodeURIComponent) });
}

/** Check whether a document can be shown in the Memories viewer. */
export function isViewableDocument(doc: IDocument): boolean {
  return doc.mimetype.startsWith('image/');
}

/**
 * Convert a document to the photo object the viewer and preview
 * helpers expect. Documents have no day, so dayid is always zero.
 */
export function documentAsPhoto(doc: IDocument): IPhoto {
  return {
    fileid: doc.fileid,
    key: doc.fileid.toString(),
    etag: doc.etag,
    basename: doc.basename,
    mimetype: doc.mimetype,
    flag: 0,
    dayid: 0,
    w: doc.w,
    h: doc.h,
  };
}

/**
 * Shape the Nextcloud viewer app uses for the files in its list.
 *
 * `filename` is the path relative to the user folder; the viewer matches it
 * against the `path` it is opened with to find the current index.
 */
export type IViewerFileInfo = {
  fileid: number;
  filename: string;
  basename: string;
  mime: string;
  etag: string;
  hasPreview: boolean;
  size: number;
};

/** Convert a document to the file object the Nextcloud viewer expects. */
export function documentAsFileInfo(doc: IDocument): IViewerFileInfo {
  return {
    fileid: doc.fileid,
    filename: doc.path,
    basename: doc.basename,
    mime: doc.mimetype,
    etag: doc.etag,
    hasPreview: doc.haspreview,
    size: doc.size,
  };
}

/** Selector of the NcModal element the Nextcloud viewer renders into */
const VIEWER_MODAL = '.modal-wrapper';

/**
 * Make Escape close the Nextcloud viewer even while the focus sits inside
 * the document, so it behaves like the Memories photo viewer.
 *
 * Key events do not cross an iframe boundary, and files_pdfviewer renders
 * the PDF in one. As soon as the user clicks into the document, the Escape
 * handler of NcModal never sees the key. The iframe is same origin, so we
 * can listen inside it and close the viewer ourselves.
 */
function forwardEscapeFromViewer(): void {
  const framesSeen = new WeakSet<HTMLIFrameElement>();
  const documentsSeen = new WeakSet<Document>();
  let wasOpen = false;

  const onKeydown = (event: KeyboardEvent) => {
    // pdf.js uses Escape itself, e.g. to dismiss its find bar
    if (event.key !== 'Escape' || event.defaultPrevented) return;

    if (window.OCA?.Viewer?.close) {
      window.OCA.Viewer.close();
    } else {
      // Let NcModal handle it if the viewer has no close method
      document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    }
  };

  const listen = (frame: HTMLIFrameElement) => {
    let doc: Document | null = null;
    try {
      doc = frame.contentDocument;
    } catch {
      return; // cross origin, nothing we can do
    }

    if (!doc || documentsSeen.has(doc)) return;
    documentsSeen.add(doc);
    doc.addEventListener('keydown', onKeydown);
  };

  const check = () => {
    const modal = document.querySelector(VIEWER_MODAL);

    // The viewer was open and is gone again: stop watching
    if (!modal) {
      if (wasOpen) observer.disconnect();
      return;
    }

    wasOpen = true;
    modal.querySelectorAll('iframe').forEach((frame) => {
      listen(frame);

      // Paging to the next document swaps the document in the same iframe
      if (!framesSeen.has(frame)) {
        framesSeen.add(frame);
        frame.addEventListener('load', () => listen(frame));
      }
    });
  };

  // The modal and its iframe both appear asynchronously
  const observer = new MutationObserver(check);
  observer.observe(document.body, { childList: true, subtree: true });
  check();

  // Insurance in case the viewer never opens at all
  window.setTimeout(() => {
    if (!wasOpen) observer.disconnect();
  }, 10000);
}

/**
 * Open a document the Memories viewer cannot show (e.g. a PDF).
 *
 * Preferred path is the Nextcloud viewer app, which renders the file as an
 * overlay on the current page (PDFs through files_pdfviewer). Its scripts are
 * loaded by PageController through the LoadViewer event. Memories does not
 * ship a PDF renderer of its own on purpose.
 *
 * If the viewer app is unavailable, fall back to the Files app in a new tab.
 *
 * @param doc Document to show
 * @param list Documents to page through in the overlay, `doc` included
 * @param loadMore Called at the end of the list; returns the next batch,
 *                 or an empty array when there is nothing left
 */
export function openDocument(
  doc: IDocument,
  list?: IViewerFileInfo[],
  loadMore?: () => Promise<IViewerFileInfo[]>,
): void {
  if (window.OCA?.Viewer && doc.path) {
    window.OCA.Viewer.open({
      path: doc.path,
      ...(list?.length ? { list } : {}),
      ...(list?.length && loadMore ? { loadMore } : {}),
    });

    forwardEscapeFromViewer();

    return;
  }

  window.open(generateUrl('/f/{fileid}', { fileid: doc.fileid }), '_blank');
}
