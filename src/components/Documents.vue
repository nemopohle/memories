<template>
  <div ref="outer" class="documents-outer hide-scrollbar-mobile">
    <div class="title">{{ t('memories', 'Documents') }}</div>

    <div class="filters" v-if="categories.length">
      <NcButton
        :variant="!category ? 'primary' : 'tertiary'"
        :aria-label="t('memories', 'All')"
        @click="selectCategory(null)"
      >
        {{ t('memories', 'All') }}
      </NcButton>

      <NcButton
        v-for="name of categories"
        :key="name"
        :class="`filter--${sanitize(name)}`"
        :variant="category === name ? 'primary' : 'tertiary'"
        :aria-label="name"
        @click="selectCategory(name)"
      >
        {{ name }}
      </NcButton>
    </div>

    <XLoadingIcon v-if="pending && !documents.length" class="fill-block" />

    <NcEmptyContent
      v-else-if="!documents.length"
      :name="t('memories', 'Nothing to show here')"
      :description="emptyDescription"
    >
      <template #icon>
        <DocumentIcon />
      </template>
    </NcEmptyContent>

    <template v-else>
      <div class="grid">
        <Document v-for="doc of documents" :key="doc.fileid" :data="doc" @click="open" />
      </div>

      <div class="footer" ref="sentinel">
        <XLoadingIcon v-if="pending" />
      </div>
    </template>

    <DocumentViewer
      v-if="viewing !== null"
      v-model:index="viewing"
      :docs="pdfs"
      :has-more="!done"
      @close="viewing = null"
      @more="viewNext"
    />
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import NcButton from '@nextcloud/vue/components/NcButton';
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent';

import Document from '@components/frame/Document.vue';
import DocumentViewer from '@components/DocumentViewer.vue';
import XLoadingIcon from '@components/XLoadingIcon.vue';

import { translate as t } from '@services/l10n';
import { routes } from '@services/router';
import * as dav from '@services/dav';

import type { IDocument, IDocumentCursor, IDocumentPage, IPhoto } from '@typings';

import DocumentIcon from 'vue-material-design-icons/FileDocumentMultipleOutline.vue';

defineOptions({
  name: 'Documents',
});

const route = useRoute();
const router = useRouter();

const outer = useTemplateRef<HTMLDivElement>('outer');
const sentinel = useTemplateRef<HTMLDivElement>('sentinel');

/** A page request is in flight */
const pending = ref(false);
/** Name of the document folder, as configured on the server */
const folder = ref('Dokumente');
/** First level subfolders of the document folders */
const categories = ref<string[]>([]);
/** Documents loaded so far, in server order */
const documents = ref<IDocument[]>([]);
/** Position of the next page, or null if the end was reached */
let cursor: IDocumentCursor | null = null;
/** Whether the current listing is exhausted */
const done = ref(false);
/** Index into the PDFs of the one open in the document viewer */
const viewing = ref<number | null>(null);

/** The PDFs loaded so far; these open in the document viewer */
const pdfs = computed((): IDocument[] => documents.value.filter(isPdf));
/** Incremented on reload to discard responses of the previous listing */
let listing = 0;
let observer: IntersectionObserver | null = null;

/** Selected category, or null for all documents */
const category = computed((): string | null => {
  const value = route.query.c;
  const name = Array.isArray(value) ? value[0] : value;
  return name || null;
});

const emptyDescription = computed(() =>
  t('memories', 'Put diary pages, postcards, letters and certificates into a "{folder}" folder', {
    folder: folder.value,
  }),
);

watch(category, reload);

onMounted(() => {
  reload();
  loadCategories();
});

onBeforeUnmount(() => {
  observer?.disconnect();
  observer = null;
});

function sanitize(name: string): string {
  return name.replace(/[^a-zA-Z0-9-_]/g, '');
}

async function loadCategories() {
  try {
    const res = await dav.getDocumentCategories();
    categories.value = res.categories;
    folder.value = res.folder;
  } catch (e) {
    console.error(e);
  }
}

function selectCategory(name: string | null) {
  if (category.value === name) return;

  router.push({
    name: routes.Documents.name,
    query: name ? { c: name } : {},
  });
}

/** Start the listing over, e.g. after the filter changed */
function reload() {
  listing++;
  documents.value = [];
  cursor = null;
  done.value = false;
  loadMore();
}

async function loadMore() {
  if (done.value || pending.value) return;

  const current = listing;

  let page: IDocumentPage | null = null;

  pending.value = true;
  try {
    page = await dav.getDocuments(category.value, cursor);
  } catch (e) {
    console.error(e);
  } finally {
    pending.value = false;
  }

  // The filter changed while we were loading: discard and start over
  if (current !== listing) {
    loadMore();
    return;
  }

  if (!page) {
    done.value = true; // do not hammer the server
    return;
  }

  documents.value.push(...page.files);
  cursor = page.next;
  done.value = !page.next;

  // An empty page that is not the last one: the grid has no sentinel to
  // trigger the next load, so continue right away
  if (!page.files.length && !done.value) {
    loadMore();
    return;
  }

  // The page may be shorter than the viewport; re-attaching the observer
  // fires it again right away if the sentinel is still visible.
  await nextTick();
  observeSentinel();
}

/** (Re-)attach the infinite scroll observer to the footer sentinel */
function observeSentinel() {
  observer?.disconnect();
  observer = null;

  if (!sentinel.value || done.value || typeof IntersectionObserver === 'undefined') return;

  observer = new IntersectionObserver(
    (entries) => {
      if (entries.some((entry) => entry.isIntersecting)) {
        loadMore();
      }
    },
    { root: outer.value, rootMargin: '400px' },
  );
  observer.observe(sentinel.value);
}

function isPdf(doc: IDocument): boolean {
  return doc.mimetype === 'application/pdf';
}

/** Page past the last PDF loaded, loading more documents first */
async function viewNext() {
  const count = pdfs.value.length;
  while (pdfs.value.length === count && !done.value) {
    await loadMore();
    if (pending.value) return; // a load was already running
  }

  if (viewing.value !== null && pdfs.value.length > count) viewing.value = count;
}

/**
 * Documents of this filter that the Nextcloud viewer shows, so the
 * overlay can page through them. Images are left out; those go to the
 * Memories viewer instead.
 */
function overlayList(): dav.IViewerFileInfo[] {
  return documents.value.filter((d) => !dav.isViewableDocument(d) && !isPdf(d)).map(dav.documentAsFileInfo);
}

/** Let the overlay page past the documents loaded so far */
async function overlayLoadMore(): Promise<dav.IViewerFileInfo[]> {
  const loaded = documents.value.length;
  await loadMore();

  return documents.value
    .slice(loaded)
    .filter((d) => !dav.isViewableDocument(d) && !isPdf(d))
    .map(dav.documentAsFileInfo);
}

/**
 * Open a document.
 *
 * Images go to the Memories viewer; everything else (PDFs) is handed to
 * the Nextcloud viewer, which overlays them on the page just the same.
 */
function open(doc: IDocument) {
  if (isPdf(doc)) {
    viewing.value = pdfs.value.findIndex((d) => d.fileid === doc.fileid);
    return;
  }

  if (!dav.isViewableDocument(doc)) {
    dav.openDocument(doc, overlayList(), overlayLoadMore);
    return;
  }

  const list: IPhoto[] = documents.value.filter(dav.isViewableDocument).map(dav.documentAsPhoto);
  const photo = list.find((p) => p.fileid === doc.fileid);
  if (!photo) return;

  _m.viewer.openStatic(photo, list, 512);
}
</script>

<style lang="scss" scoped>
.documents-outer {
  height: 100%;
  overflow-y: auto;
  overflow-x: hidden;
  padding-top: 8px;

  .title {
    margin: 0 14px;
    padding-bottom: 2px;
    font-size: 1.3em;
    font-weight: 400;
    line-height: 42px;
    border-bottom: 1px solid var(--color-border-dark);
  }

  .filters {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
    padding: 8px 10px;
  }

  .grid {
    display: grid;
    padding: 0 10px 10px 10px;
    grid-gap: 12px;
    grid-template-columns: repeat(auto-fill, minmax(calc(min(50%, 180px) - 6px), 1fr));

    @media (max-width: 768px) {
      grid-gap: 8px;
      padding: 0 6px 8px 6px;
    }
  }

  .footer {
    min-height: 40px;
    display: flex;
    align-items: center;
    justify-content: center;
  }
}
</style>
