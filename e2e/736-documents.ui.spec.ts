import { test, expect } from '@playwright/test';
import { appUrl, bootstrap, e2eHeaders, teardown, username } from './navigation';
import { DavClient, withPublicAPI } from './utils';

test.beforeEach(bootstrap);
test.afterEach(teardown);

/** Root of the document tree inside the timeline path */
const DOCS = '/for-default/Dokumente';

/** A photo from the dataset that is copied into the document tree */
const SOURCE_PHOTO = '/for-default/NKcupJh-Dos.jpg';

/** Smallest thing that is still a PDF; we never render it ourselves */
const PDF = [
  '%PDF-1.4',
  '1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj',
  '2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj',
  '3 0 obj<</Type/Page/MediaBox[0 0 200 200]/Parent 2 0 R>>endobj',
  'trailer<</Root 1 0 R>>',
  '%%EOF',
].join('\n');

test.describe('@ui Documents view', () => {
  let postcard: number;
  let letter: number;
  let letter2: number;
  let diaryPage: number;
  let timelinePhoto: number;

  test.beforeAll(async ({ request }) => {
    const dav = new DavClient(request);

    for (const dir of ['', '/Postkarten', '/Briefe', '/Tagebuecher', '/Tagebuecher/1943']) {
      await dav.mkcol(`files/${username}${DOCS}${dir}`, true);
    }

    // A scanned postcard is technically just a JPEG
    await dav.copyFile(SOURCE_PHOTO, `${DOCS}/Postkarten/postkarte.jpg`);
    // Documents in nested subfolders must be found recursively
    await dav.copyFile(SOURCE_PHOTO, `${DOCS}/Tagebuecher/1943/seite01.jpg`);
    await dav.put(`${DOCS}/Briefe/brief.pdf`, PDF, 'application/pdf');
    // A second PDF, so paging through the overlay has somewhere to go
    await dav.put(`${DOCS}/Briefe/brief2.pdf`, PDF, 'application/pdf');

    postcard = await dav.fileid(`${DOCS}/Postkarten/postkarte.jpg`);
    letter = await dav.fileid(`${DOCS}/Briefe/brief.pdf`);
    letter2 = await dav.fileid(`${DOCS}/Briefe/brief2.pdf`);
    diaryPage = await dav.fileid(`${DOCS}/Tagebuecher/1943/seite01.jpg`);
    timelinePhoto = await dav.fileid(SOURCE_PHOTO);
  });

  test.afterAll(async ({ request }) => {
    await new DavClient(request).deleteFile(DOCS, true);
  });

  test('Documents API lists the document tree', async ({ request }) => {
    await test.step('Categories are the subfolders of Dokumente', async () => {
      const res = await request.get(`${appUrl}/api/documents/categories`, { headers: e2eHeaders() });
      expect(res.ok()).toBeTruthy();

      const body = await res.json();
      expect(body.folder).toBe('Dokumente');
      expect(body.roots).toBeGreaterThan(0);
      expect(body.categories).toEqual(expect.arrayContaining(['Briefe', 'Postkarten', 'Tagebuecher']));
    });

    await test.step('All documents are listed, timeline photos are not', async () => {
      const res = await request.get(`${appUrl}/api/documents/list`, { headers: e2eHeaders() });
      expect(res.ok()).toBeTruthy();

      const body = await res.json();
      const ids = body.files.map((f: { fileid: number }) => f.fileid);
      expect(ids).toEqual(expect.arrayContaining([postcard, letter, letter2, diaryPage]));
      expect(ids).not.toContain(timelinePhoto);
    });

    await test.step('A category restricts the listing to its subtree', async () => {
      const res = await request.get(`${appUrl}/api/documents/list?category=Postkarten`, { headers: e2eHeaders() });
      expect(res.ok()).toBeTruthy();

      const ids = (await res.json()).files.map((f: { fileid: number }) => f.fileid);
      expect(ids).toContain(postcard);
      expect(ids).not.toContain(diaryPage);
    });

    await test.step('Path traversal is rejected', async () => {
      const res = await request.get(`${appUrl}/api/documents/list?category=../for-default`, {
        headers: e2eHeaders(),
      });
      expect(res.status()).toBe(400);
    });
  });

  test('Documents API needs a session', async () => {
    await withPublicAPI(async (request) => {
      const res = await request.get(`${appUrl}/api/documents/list`);
      expect(res.ok()).toBeFalsy();
      expect(res.status()).toBe(401);
    });
  });

  test('Documents appear in the documents view', async ({ page }) => {
    await page.goto(`${appUrl}/documents`);

    await expect(page.locator(`.doc--${postcard}`)).toBeVisible();
    await expect(page.locator(`.doc--${letter}`)).toBeVisible();

    // Recursive: the diary page sits two folders deep
    await expect(page.locator(`.doc--${diaryPage}`)).toBeVisible();

    // Regular timeline photos are not documents
    await expect(page.locator(`.doc--${timelinePhoto}`)).toHaveCount(0);
  });

  test('Categories filter the grid', async ({ page }) => {
    await page.goto(`${appUrl}/documents`);
    await page.waitForSelector(`.doc--${postcard}`);

    await page.locator('.filter--Postkarten').click();
    await expect(page.locator(`.doc--${postcard}`)).toBeVisible();
    await expect(page.locator(`.doc--${diaryPage}`)).toHaveCount(0);

    await page.locator('.filter--Tagebuecher').click();
    await expect(page.locator(`.doc--${diaryPage}`)).toBeVisible();
    await expect(page.locator(`.doc--${postcard}`)).toHaveCount(0);
  });

  test('Documents are not in the timeline', async ({ page }) => {
    await page.goto(appUrl);

    // Wait for the timeline to actually have content
    await page.waitForSelector(`.p-outer--${timelinePhoto}`);

    await expect(page.locator(`.p-outer--${postcard}`)).toHaveCount(0);
    await expect(page.locator(`.p-outer--${diaryPage}`)).toHaveCount(0);
  });

  test('The document folder is not offered in the folder view', async ({ page }) => {
    await page.goto(`${appUrl}/folders`);
    await page.waitForSelector('.folder--for-default');

    await page.locator('.folder--for-default').click();
    await page.waitForSelector('.folder--Nested1');
    await expect(page.locator('.folder--Dokumente')).toHaveCount(0);
  });

  test('A PDF opens as an overlay, not in a new tab', async ({ page, context }) => {
    await page.goto(`${appUrl}/documents`);
    await page.waitForSelector(`.doc--${letter}`);

    // The viewer app scripts are loaded by PageController via LoadViewer
    await page.waitForFunction(() => typeof window.OCA?.Viewer?.open === 'function');

    // Record the call rather than depending on the viewer app's own markup
    await page.evaluate(() => {
      const viewer = window.OCA!.Viewer!;
      const open = viewer.open.bind(viewer);
      (window as any).__opened = [];
      viewer.open = (opts: any) => {
        // Functions do not survive serialisation, so record a flag instead
        (window as any).__opened.push({ ...opts, hasLoadMore: typeof opts.loadMore === 'function' });
        return open(opts);
      };
    });

    let popups = 0;
    context.on('page', () => popups++);

    await page.locator(`.doc--${letter}`).click();

    // Memories ships no PDF renderer of its own; the Nextcloud viewer shows
    // the file through files_pdfviewer, on top of the documents page.
    const opened = await page.evaluate(() => (window as any).__opened);
    expect(opened).toHaveLength(1);
    expect(opened[0].path).toContain('/Dokumente/Briefe/brief.pdf');

    // The other PDFs come along so the overlay can page through them.
    // Order follows the grid (mtime), so only membership is asserted.
    const names = opened[0].list.map((f: { filename: string }) => f.filename);
    expect(names).toHaveLength(2);
    expect(names).toEqual(
      expect.arrayContaining([expect.stringContaining('brief.pdf'), expect.stringContaining('brief2.pdf')]),
    );

    // The viewer finds the current file by matching its path against filename
    expect(names).toContain(opened[0].path);

    // Paging past the loaded documents fetches the next page
    expect(opened[0].hasLoadMore).toBe(true);

    // Images stay with the Memories viewer and are not in this list
    const ids = opened[0].list.map((f: { fileid: number }) => f.fileid);
    expect(ids).toEqual(expect.arrayContaining([letter, letter2]));
    expect(ids).not.toContain(postcard);

    expect(popups).toBe(0);
    expect(page.url()).toContain('/documents');
  });

  test('Escape closes the overlay from inside the PDF', async ({ page }) => {
    await page.goto(`${appUrl}/documents`);
    await page.waitForSelector(`.doc--${letter}`);
    await page.locator(`.doc--${letter}`).click();

    const modal = page.locator('.modal-wrapper');
    await expect(modal).toBeVisible();

    // Move the focus into the PDF, where key events no longer reach the
    // modal on their own
    await page.frameLocator('.modal-wrapper iframe').locator('body').click();
    await page.keyboard.press('Escape');

    await expect(modal).toHaveCount(0);
  });

  test('An image document opens in the Memories viewer', async ({ page }) => {
    await page.goto(`${appUrl}/documents`);
    await page.waitForSelector(`.doc--${postcard}`);

    await page.locator(`.doc--${postcard}`).click();
    await page.waitForSelector('body.viewer-fully-opened');
    await expect(page.locator('.memories_viewer')).toBeVisible();
  });
});
