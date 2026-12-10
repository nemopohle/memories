import { generateUrl } from '@nextcloud/router';
import router, { routes } from '@services/router';
import type { ClusterTypes } from '@typings';

const BASE = '/apps/memories/api';

const gen = generateUrl;

/** Add auth token to this URL */
function tok(url: string) {
  const token = router.currentRoute.value.params.token as string | undefined;
  switch (router.currentRoute.value.name) {
    case routes.FolderShare.name:
      return API.Q(url, { token });
    case routes.AlbumShare.name:
      return API.Q(url, { token, albums: token });
  }
  return url;
}

export const enum DaysFilterType {
  FAVORITES = 'fav',
  VIDEOS = 'vid',
  PANO = 'pano',
  FOLDER = 'folder',
  ARCHIVE = 'archive',
  ALBUM = 'albums',
  RECOGNIZE = 'recognize',
  FACERECOGNITION = 'facerecognition',
  XMPFACES = 'xmpfaces',
  PLACE = 'places',
  TAG = 'tags',
  MAP_BOUNDS = 'mapbounds',

  FACE_RECT = 'facerect',
  RECURSIVE = 'recursive',
  MONTH_VIEW = 'monthView',
  REVERSE = 'reverse',
  HIDDEN = 'hidden',
  NO_PRELOAD = 'nopreload',
}

export class API {
  static Q(url: string, query: Record<string, string | number | undefined | boolean | null>): string {
    if (!query) return url;

    // Get everything as strings
    const records: Record<string, string> = {};

    // Clean up input
    for (const key of Object.keys(query)) {
      if (query[key] == null) {
        continue;
      }

      if (typeof query[key] === 'boolean') {
        if (!query[key]) continue;
        records[key] = '1';
        continue;
      }

      records[key] = String(query[key]);
    }

    // Check if nothing in query
    if (!Object.keys(records).length) return url;

    // Convert to query string
    const queryString = new URLSearchParams(records).toString();
    if (!queryString) return url;

    // Check if url already has query string
    if (url.includes('?')) {
      return `${url}&${queryString}`;
    } else {
      return `${url}?${queryString}`;
    }
  }

  static DAYS() {
    return tok(gen(`${BASE}/days`));
  }

  static DAY(id: number | string) {
    return tok(gen(`${BASE}/days/{id}`, { id }));
  }

  static FOLDERS_SUB() {
    return tok(gen(`${BASE}/folders/sub`));
  }

  static DOCUMENTS_CATEGORIES() {
    return gen(`${BASE}/documents/categories`);
  }

  static DOCUMENTS_LIST() {
    return gen(`${BASE}/documents/list`);
  }

  static GENEALOGY_ARCHIVES() {
    return gen(`${BASE}/genealogy/archives`);
  }

  static GENEALOGY_TREES() {
    return gen(`${BASE}/genealogy/trees`);
  }

  static GENEALOGY_TREE(id: number) {
    return gen(`${BASE}/genealogy/trees/{id}`, { id });
  }

  static GENEALOGY_GRAPH(id: number) {
    return gen(`${BASE}/genealogy/trees/{id}/graph`, { id });
  }

  static GENEALOGY_PEOPLE(id: number) {
    return gen(`${BASE}/genealogy/trees/{id}/people`, { id });
  }

  static GENEALOGY_IMPORTS(id: number) {
    return gen(`${BASE}/genealogy/trees/{id}/imports`, { id });
  }

  static GENEALOGY_CONFLICTS(id: number) {
    return gen(`${BASE}/genealogy/trees/{id}/conflicts`, { id });
  }

  static GENEALOGY_IMPORT(id: number) {
    return gen(`${BASE}/genealogy/trees/{id}/import`, { id });
  }

  static GENEALOGY_IMPORT_APPLY(id: number) {
    return gen(`${BASE}/genealogy/imports/{id}/apply`, { id });
  }

  static GENEALOGY_IMPORT_CANCEL(id: number) {
    return gen(`${BASE}/genealogy/imports/{id}/cancel`, { id });
  }

  static GENEALOGY_PERSON(id: number) {
    return gen(`${BASE}/genealogy/people/{id}`, { id });
  }

  static GENEALOGY_MAPPING(id: number) {
    return gen(`${BASE}/genealogy/people/{id}/mapping`, { id });
  }

  static GENEALOGY_HIDDEN(id: number) {
    return gen(`${BASE}/genealogy/people/{id}/hidden`, { id });
  }

  static GENEALOGY_MEMORIES_PEOPLE() {
    return gen(`${BASE}/genealogy/memories-people`);
  }

  static GENEALOGY_RESOLVE(id: number) {
    return gen(`${BASE}/genealogy/conflicts/{id}/resolve`, { id });
  }

  static ALBUM_LIST() {
    return gen(`${BASE}/clusters/albums`);
  }

  static ALBUM_DOWNLOAD(user: string, name: string) {
    return API.Q(gen(`${BASE}/clusters/albums/download`), {
      name: `${user}/${name}`,
    });
  }

  static PLACE_LIST() {
    return gen(`${BASE}/clusters/places`);
  }

  static TAG_LIST() {
    return gen(`${BASE}/clusters/tags`);
  }

  static TAG_SET(fileid: string | number) {
    return gen(`${BASE}/tags/set/{fileid}`, { fileid });
  }

  static FACE_LIST(app: 'recognize' | 'facerecognition' | 'xmpfaces') {
    return gen(`${BASE}/clusters/${app}`);
  }

  static CLUSTER_PREVIEW(backend: ClusterTypes, name: string | number, cover: number, cover_etag: string) {
    return API.Q(gen(`${BASE}/clusters/${backend}/preview`), { name, cover, cover_etag });
  }

  static BULK_DOWNLOAD_SUMMARY() {
    return gen(`${BASE}/bulk-download`);
  }

  static BULK_DOWNLOAD(kind: string) {
    return gen(`${BASE}/bulk-download/{kind}`, { kind });
  }

  static CLUSTER_COVERS(backend: ClusterTypes, name: string | number) {
    return API.Q(gen(`${BASE}/clusters/${backend}/covers`), { name });
  }

  static CLUSTER_COVER_PREVIEW(backend: ClusterTypes, name: string | number, fileid: number) {
    return API.Q(gen(`${BASE}/clusters/${backend}/cover-preview`), { name, fileid });
  }

  static CLUSTER_SET_COVER(backend: ClusterTypes) {
    return gen(`${BASE}/clusters/${backend}/set-cover`);
  }

  static ARCHIVE(fileid: number) {
    return gen(`${BASE}/archive/{fileid}`, { fileid });
  }

  static TRASH_LIST() {
    return gen(`${BASE}/trash/list`);
  }

  static IMAGE_PREVIEW(fileid: number) {
    return tok(gen(`${BASE}/image/preview/{fileid}`, { fileid }));
  }

  static IMAGE_MULTIPREVIEW() {
    return tok(gen(`${BASE}/image/multipreview`));
  }

  static TRASH_PREVIEW(fileid: number, x: number | string, y: number | string, a: string) {
    return gen('/apps/files_trashbin/preview?fileId={fileid}&x={x}&y={y}&a={a}', { fileid, x, y, a });
  }

  static IMAGE_INFO(id: number) {
    return tok(gen(`${BASE}/image/info/{id}`, { id }));
  }

  static IMAGE_SETEXIF(id: number) {
    return tok(gen(`${BASE}/image/set-exif/{id}`, { id }));
  }

  static IMAGE_REINDEX(id: number) {
    return gen(`${BASE}/image/reindex/{id}`, { id });
  }

  static IMAGE_DECODABLE(id: number, etag?: string) {
    return tok(API.Q(gen(`${BASE}/image/decodable/{id}`, { id }), { etag }));
  }

  static IMAGE_EDIT(id: number) {
    return tok(gen(`${BASE}/image/edit/{id}`, { id }));
  }

  static IMAGE_DELETE(id: number) {
    return tok(gen(`${BASE}/image/delete/{id}`, { id }));
  }

  static VIDEO_TRANSCODE(fileid: number, file: string, codecs: string[]) {
    return tok(
      API.Q(
        gen(`${BASE}/video/transcode/{client}/{fileid}/{file}`, {
          client: _m.video.clientId,
          fileid,
          file,
        }),
        { codecs: codecs.length ? codecs.join(',') : undefined },
      ),
    );
  }

  static VIDEO_STORYBOARD(fileid: number, file: string, codecs: string[]) {
    return tok(
      API.Q(
        gen(`${BASE}/video/storyboard/{client}/{fileid}/{file}`, {
          client: _m.video.clientId,
          fileid,
          file,
        }),
        { codecs: codecs.length ? codecs.join(',') : undefined },
      ),
    );
  }

  static VIDEO_LIVEPHOTO(fileid: number) {
    return tok(gen(`${BASE}/video/livephoto/{fileid}`, { fileid }));
  }

  static DOWNLOAD_REQUEST() {
    return tok(gen(`${BASE}/download`));
  }

  static DOWNLOAD_FILE(handle: string) {
    return tok(gen(`${BASE}/download/{handle}`, { handle }));
  }

  static DOWNLOAD_ONE(fileid: number) {
    return tok(API.Q(gen(`${BASE}/stream/{fileid}`, { fileid }), { attachment: true }));
  }

  static STREAM_FILE(fileid: number) {
    return tok(gen(`${BASE}/stream/{fileid}`, { fileid }));
  }

  static SHARE_LINKS() {
    return gen(`${BASE}/share/links`);
  }

  static SHARE_NODE() {
    return gen(`${BASE}/share/node`);
  }

  static SHARE_DELETE() {
    return gen(`${BASE}/share/delete`);
  }

  static CONFIG(setting: string) {
    return gen(`${BASE}/config/{setting}`, { setting });
  }

  static CONFIG_GET() {
    return gen(`${BASE}/config`);
  }

  static SYSTEM_CONFIG(setting: string | null) {
    return setting ? gen(`${BASE}/system-config/{setting}`, { setting }) : gen(`${BASE}/system-config`);
  }

  static SYSTEM_STATUS() {
    return gen(`${BASE}/system-status`);
  }

  static RECOGNIZE_API_KEY() {
    return gen(`${BASE}/recognize/api-key`);
  }

  static FAILURE_LOGS() {
    return gen(`${BASE}/failure-logs`);
  }

  static OCC_PLACES_SETUP() {
    return gen(`${BASE}/occ/places-setup`);
  }

  static MAP_CLUSTERS() {
    return tok(gen(`${BASE}/map/clusters`));
  }

  static MAP_CLUSTER_PREVIEW(id: number) {
    return tok(gen(`${BASE}/map/clusters/preview/{id}`, { id }));
  }

  static MAP_INIT() {
    return tok(gen(`${BASE}/map/init`));
  }

  static LENS_SEARCH() {
    return gen(`${BASE}/lens/search`);
  }
}
