<template>
  <div class="documents-outer hide-scrollbar-mobile">
    <div class="title">{{ t('memories', 'Documents') }}</div>

    <div class="filters" v-if="categories.length">
      <NcButton
        :type="!category ? 'primary' : 'tertiary'"
        :ariaLabel="t('memories', 'All')"
        @click="selectCategory(null)"
      >
        {{ t('memories', 'All') }}
      </NcButton>

      <NcButton
        v-for="name of categories"
        :key="name"
        :class="`filter--${sanitize(name)}`"
        :type="category === name ? 'primary' : 'tertiary'"
        :ariaLabel="name"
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
  </div>
</template>

<script lang="ts">
import { defineComponent } from 'vue';

import NcButton from '@nextcloud/vue/dist/Components/NcButton.js';
import NcEmptyContent from '@nextcloud/vue/dist/Components/NcEmptyContent.js';

import Document from '@components/frame/Document.vue';

import { translate as t } from '@services/l10n';
import * as dav from '@services/dav';

import type { IDocument, IDocumentCursor, IDocumentPage, IPhoto } from '@typings';

import DocumentIcon from 'vue-material-design-icons/FileDocumentMultipleOutline.vue';

export default defineComponent({
  name: 'Documents',

  components: {
    NcButton,
    NcEmptyContent,
    Document,
    DocumentIcon,
  },

  data: () => ({
    /** A page request is in flight */
    pending: false,
    /** Name of the document folder, as configured on the server */
    folder: 'Dokumente',
    /** First level subfolders of the document folders */
    categories: [] as string[],
    /** Documents loaded so far, in server order */
    documents: [] as IDocument[],
    /** Position of the next page, or null if the end was reached */
    cursor: null as IDocumentCursor | null,
    /** Whether the current listing is exhausted */
    done: false,
    /** Incremented on reload to discard responses of the previous listing */
    listing: 0,
    observer: null as IntersectionObserver | null,
  }),

  computed: {
    /** Selected category, or null for all documents */
    category(): string | null {
      const value = this.$route.query.c;
      const name = Array.isArray(value) ? value[0] : value;
      return name || null;
    },

    emptyDescription(): string {
      return t('memories', 'Put diary pages, postcards, letters and certificates into a "{folder}" folder', {
        folder: this.folder,
      });
    },
  },

  watch: {
    category() {
      this.reload();
    },
  },

  mounted() {
    this.reload();
    this.loadCategories();
  },

  beforeDestroy() {
    this.observer?.disconnect();
    this.observer = null;
  },

  methods: {
    t,

    sanitize(name: string): string {
      return name.replace(/[^a-zA-Z0-9-_]/g, '');
    },

    async loadCategories() {
      try {
        const res = await dav.getDocumentCategories();
        this.categories = res.categories;
        this.folder = res.folder;
      } catch (e) {
        console.error(e);
      }
    },

    selectCategory(name: string | null) {
      if (this.category === name) return;

      this.$router.push({
        name: _m.routes.Documents.name,
        query: name ? { c: name } : {},
      });
    },

    /** Start the listing over, e.g. after the filter changed */
    reload() {
      this.listing++;
      this.documents = [];
      this.cursor = null;
      this.done = false;
      this.loadMore();
    },

    async loadMore() {
      if (this.done || this.pending) return;

      const listing = this.listing;
      const category = this.category;
      const cursor = this.cursor;

      let page: IDocumentPage | null = null;

      this.pending = true;
      try {
        page = await dav.getDocuments(category, cursor);
      } catch (e) {
        console.error(e);
      } finally {
        this.pending = false;
      }

      // The filter changed while we were loading: discard and start over
      if (listing !== this.listing) {
        this.loadMore();
        return;
      }

      if (!page) {
        this.done = true; // do not hammer the server
        return;
      }

      this.documents.push(...page.files);
      this.cursor = page.next;
      this.done = !page.next;

      // The page may be shorter than the viewport; re-attaching the observer
      // fires it again right away if the sentinel is still visible.
      this.$nextTick(() => this.observeSentinel());
    },

    /** (Re-)attach the infinite scroll observer to the footer sentinel */
    observeSentinel() {
      this.observer?.disconnect();
      this.observer = null;

      const sentinel = this.$refs.sentinel as HTMLElement | undefined;
      if (!sentinel || this.done || typeof IntersectionObserver === 'undefined') return;

      this.observer = new IntersectionObserver(
        (entries) => {
          if (entries.some((entry) => entry.isIntersecting)) {
            this.loadMore();
          }
        },
        { root: this.$el as Element, rootMargin: '400px' },
      );
      this.observer.observe(sentinel);
    },

    /**
     * Documents of this filter that the Nextcloud viewer shows, so the
     * overlay can page through them. Images are left out; those go to the
     * Memories viewer instead.
     */
    overlayList(): dav.IViewerFileInfo[] {
      return this.documents.filter((d) => !dav.isViewableDocument(d)).map(dav.documentAsFileInfo);
    },

    /** Let the overlay page past the documents loaded so far */
    async overlayLoadMore(): Promise<dav.IViewerFileInfo[]> {
      const loaded = this.documents.length;
      await this.loadMore();

      return this.documents
        .slice(loaded)
        .filter((d) => !dav.isViewableDocument(d))
        .map(dav.documentAsFileInfo);
    },

    /**
     * Open a document.
     *
     * Images go to the Memories viewer; everything else (PDFs) is handed to
     * the Nextcloud viewer, which overlays them on the page just the same.
     */
    open(doc: IDocument) {
      if (!dav.isViewableDocument(doc)) {
        dav.openDocument(doc, this.overlayList(), this.overlayLoadMore);
        return;
      }

      const list: IPhoto[] = this.documents.filter(dav.isViewableDocument).map(dav.documentAsPhoto);
      const photo = list.find((p) => p.fileid === doc.fileid);
      if (!photo) return;

      _m.viewer.openStatic(photo, list, 512);
    },
  },
});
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
