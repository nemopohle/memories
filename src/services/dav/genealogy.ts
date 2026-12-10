import axios from '@nextcloud/axios';
import { ref } from 'vue';
import { getCurrentUser } from '@nextcloud/auth';

import { API } from '@services/API';

import type {
  IArchive,
  IGenealogyBackend,
  IGenealogyConflict,
  IGenealogyGraph,
  IGenealogyImport,
  IGenealogyPerson,
  IImportPreview,
  IMappingSuggestion,
  IMemoriesPerson,
  ITree,
} from '@typings';

/** The archive folders the user could put a tree in. */
export async function getArchives(): Promise<IArchive[]> {
  const res = await axios.get<{ archives: IArchive[] }>(API.GENEALOGY_ARCHIVES());
  return res.data.archives;
}

/**
 * The trees the user may open.
 *
 * The server returns only the trees whose archive folder the user can reach,
 * so this list is already the answer to "what may I see", not a hint.
 */
export async function getTrees(): Promise<ITree[]> {
  const res = await axios.get<{ trees: ITree[] }>(API.GENEALOGY_TREES());
  return res.data.trees;
}

/** Create a tree in an archive folder. */
export async function createTree(name: string, folderId: number): Promise<ITree> {
  const res = await axios.post<ITree>(API.GENEALOGY_TREES(), { name, folderId });
  return res.data;
}

/** Rename a tree. */
export async function renameTree(id: number, name: string): Promise<ITree> {
  const res = await axios.patch<ITree>(API.GENEALOGY_TREE(id), { name });
  return res.data;
}

/** Delete a tree with everything in it. */
export async function deleteTree(id: number): Promise<void> {
  await axios.delete(API.GENEALOGY_TREE(id));
}

/**
 * Get the tree to draw.
 *
 * With a root person the server sends only the given number of generations
 * around them, which is what keeps a tree of a few thousand people usable.
 */
export async function getGraph(id: number, root?: number | null, up = 4, down = 4): Promise<IGenealogyGraph> {
  const url = API.Q(API.GENEALOGY_GRAPH(id), { root: root || undefined, up, down });
  const res = await axios.get<IGenealogyGraph>(url);
  return res.data;
}

/** One page of the people of a tree, for the mapping table. */
export async function getPeople(
  id: number,
  opts: {
    filter?: 'all' | 'unmapped' | 'mapped' | 'inactive';
    search?: string;
    offset?: number;
    limit?: number;
    suggest?: boolean;
  } = {},
): Promise<{
  people: IGenealogyPerson[];
  total: number;
  suggestions: Record<number, IMappingSuggestion[]>;
}> {
  const url = API.Q(API.GENEALOGY_PEOPLE(id), {
    filter: opts.filter,
    search: opts.search || undefined,
    offset: opts.offset,
    limit: opts.limit,
    suggest: opts.suggest,
  });

  const res = await axios.get<{
    people: IGenealogyPerson[];
    total: number;
    suggestions: Record<number, IMappingSuggestion[]> | Record<string, never>;
  }>(url);

  return {
    people: res.data.people,
    total: res.data.total,
    suggestions: (res.data.suggestions ?? {}) as Record<number, IMappingSuggestion[]>,
  };
}

/** Get one person with everything the detail panel shows. */
export async function getPerson(id: number): Promise<{ person: IGenealogyPerson; tree: ITree }> {
  const res = await axios.get<{ person: IGenealogyPerson; tree: ITree }>(API.GENEALOGY_PERSON(id));
  return res.data;
}

/** The Memories people that can be mapped to. */
export async function getMemoriesPeople(): Promise<IMemoriesPerson[]> {
  const res = await axios.get<{ people: IMemoriesPerson[] }>(API.GENEALOGY_MEMORIES_PEOPLE());
  return res.data.people;
}

/** Connect a person to a Memories person. */
export async function setMapping(
  personId: number,
  backend: IGenealogyBackend,
  clusterId: string | number,
): Promise<IGenealogyPerson> {
  const res = await axios.put<IGenealogyPerson>(API.GENEALOGY_MAPPING(personId), {
    backend,
    clusterId: String(clusterId),
  });
  return res.data;
}

/** Remove the Memories connection of a person. */
export async function deleteMapping(personId: number): Promise<IGenealogyPerson> {
  const res = await axios.delete<IGenealogyPerson>(API.GENEALOGY_MAPPING(personId));
  return res.data;
}

/**
 * Hide a person with their partners and ancestors, or show them again.
 *
 * Only admins may call this; everybody else stops getting the branch.
 */
export async function setHidden(personId: number, hidden: boolean): Promise<void> {
  if (hidden) {
    await axios.put(API.GENEALOGY_HIDDEN(personId));
  } else {
    await axios.delete(API.GENEALOGY_HIDDEN(personId));
  }
}

/**
 * Upload a GEDCOM and get back what it would change.
 *
 * Nothing is written by this call; the file is staged on the server and the
 * answer is the diff to confirm.
 */
export async function previewImport(
  treeId: number,
  file: File,
  onProgress?: (percent: number) => void,
): Promise<IImportPreview> {
  const form = new FormData();
  form.append('file', file);

  const res = await axios.post<IImportPreview>(API.GENEALOGY_IMPORT(treeId), form, {
    headers: { 'Content-Type': 'multipart/form-data' },
    onUploadProgress: (event) => {
      if (onProgress && event.total) {
        onProgress(Math.round((100 * event.loaded) / event.total));
      }
    },
  });

  return res.data;
}

/** Apply a staged import. */
export async function applyImport(importId: number): Promise<{ counts: Record<string, number> }> {
  const res = await axios.post<{ counts: Record<string, number> }>(API.GENEALOGY_IMPORT_APPLY(importId));
  return res.data;
}

/** Discard a staged import. */
export async function cancelImport(importId: number): Promise<void> {
  await axios.post(API.GENEALOGY_IMPORT_CANCEL(importId));
}

/** The import history of a tree. */
export async function getImports(treeId: number): Promise<IGenealogyImport[]> {
  const res = await axios.get<{ imports: IGenealogyImport[] }>(API.GENEALOGY_IMPORTS(treeId));
  return res.data.imports;
}

/** The open questions of a tree, with the people they are about. */
export async function getConflicts(
  treeId: number,
): Promise<{ conflicts: IGenealogyConflict[]; people: Record<number, IGenealogyPerson> }> {
  const res = await axios.get<{
    conflicts: IGenealogyConflict[];
    people: Record<number, IGenealogyPerson>;
  }>(API.GENEALOGY_CONFLICTS(treeId));
  return res.data;
}

/** Answer one of the open questions. */
export async function resolveConflict(
  conflictId: number,
  action: 'merge' | 'separate' | 'keep' | 'unmap',
  target?: number,
): Promise<void> {
  await axios.post(API.GENEALOGY_RESOLVE(conflictId), { action, target: target ?? 0 });
}

/**
 * URL of the portrait of a mapped person.
 *
 * This is the ordinary cluster preview endpoint, so the crop and the
 * permission check are exactly the ones the people views already use.
 */
export function personPortraitUrl(backend: IGenealogyBackend, clusterId: string): string {
  // The version makes the browser fetch the portrait again after it changed
  return API.Q(API.CLUSTER_PREVIEW(backend, clusterId, 0, ''), { v: portraitVersion.value || undefined });
}

/** Bumped whenever a portrait was changed, see personPortraitUrl */
export const portraitVersion = ref(0);

/** Photos of a Memories person that can become their portrait. */
export async function getPortraitChoices(backend: IGenealogyBackend, clusterId: string): Promise<number[]> {
  const res = await axios.get<number[]>(API.CLUSTER_COVERS(backend, clusterId));
  return res.data;
}

/** One photo of a person, cropped to their face as a portrait would be. */
export function portraitChoiceUrl(backend: IGenealogyBackend, clusterId: string, fileid: number): string {
  return API.CLUSTER_COVER_PREVIEW(backend, clusterId, fileid);
}

/**
 * Make a photo the portrait of a person.
 *
 * The portrait is the cover of the Memories person, so this changes the
 * picture in the people views as well, which is the same person.
 */
export async function setPortrait(backend: IGenealogyBackend, clusterId: string, fileid: number): Promise<void> {
  await axios.post(API.CLUSTER_SET_COVER(backend), { name: clusterId, fileid });
  portraitVersion.value = Date.now();
}

/**
 * Link to the Memories page of a mapped person.
 *
 * The cluster is addressed by its name, not by its id, even though every
 * people backend accepts both: the people view takes the title of the page
 * from this segment, so a numeric id lands on "Unnamed person". This is the
 * same choice `getClusterLinkTarget` makes for the people views themselves.
 *
 * The user segment is filled with the current user because the routes carry
 * one; Recognize insists it be there and then uses the logged in user anyway.
 */
export function personRouteFor(backend: IGenealogyBackend, clusterId: string, clusterName?: string) {
  const user = getCurrentUser()?.uid ?? '';
  return { name: backend, params: { user, name: String(clusterName || clusterId) } };
}
