<template>
  <Teleport to="body">
    <div class="document-viewer" role="dialog" aria-modal="true" :aria-label="title" v-if="doc">
      <header class="bar">
        <div class="title" :title="doc.basename">
          {{ title }}
          <span class="count" v-if="docs.length > 1">{{ index + 1 }} / {{ docs.length }}{{ hasMore ? '+' : '' }}</span>
        </div>

        <!-- Original, text, or both next to each other -->
        <div class="modes" v-if="doc.text">
          <NcButton
            v-if="wide"
            :variant="mode === 'both' ? 'primary' : 'tertiary'"
            :aria-label="t('memories', 'Side by side')"
            @click="setMode('both')"
          >
            <template #icon><SplitIcon :size="18" /></template>
            {{ t('memories', 'Side by side') }}
          </NcButton>
          <NcButton
            :variant="shown === 'original' ? 'primary' : 'tertiary'"
            :aria-label="t('memories', 'Original')"
            @click="setMode('original')"
          >
            <template #icon><ScanIcon :size="18" /></template>
            {{ t('memories', 'Original') }}
          </NcButton>
          <NcButton
            :variant="shown === 'text' ? 'primary' : 'tertiary'"
            :aria-label="t('memories', 'Text')"
            @click="setMode('text')"
          >
            <template #icon><TextIcon :size="18" /></template>
            {{ t('memories', 'Text') }}
          </NcButton>
        </div>

        <div class="actions">
          <NcButton
            variant="tertiary"
            :aria-label="t('memories', 'Previous')"
            :title="t('memories', 'Previous')"
            :disabled="index <= 0"
            @click="go(-1)"
          >
            <template #icon><PrevIcon :size="22" /></template>
          </NcButton>
          <NcButton
            variant="tertiary"
            :aria-label="t('memories', 'Next')"
            :title="t('memories', 'Next')"
            :disabled="index >= docs.length - 1 && !hasMore"
            @click="go(1)"
          >
            <template #icon><NextIcon :size="22" /></template>
          </NcButton>
          <NcButton variant="tertiary" :aria-label="t('memories', 'Close')" @click="emit('close')">
            <template #icon><CloseIcon :size="22" /></template>
          </NcButton>
        </div>
      </header>

      <div class="panes" :class="`mode-${shown}`">
        <section class="pane" v-if="shown !== 'text'">
          <div class="label" v-if="shown === 'both'">{{ t('memories', 'Original') }}</div>
          <iframe :key="`o${doc.fileid}`" :src="originalUrl" :title="t('memories', 'Original')" @load="onFrameLoad" />
        </section>
        <section class="pane" v-if="doc.text && shown !== 'original'">
          <div class="label" v-if="shown === 'both'">{{ t('memories', 'Text') }}</div>
          <iframe :key="`t${doc.text.fileid}`" :src="textUrl" :title="t('memories', 'Text')" @load="onFrameLoad" />
        </section>
      </div>
    </div>
  </Teleport>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

import NcButton from '@nextcloud/vue/components/NcButton';

import { translate as t } from '@services/l10n';
import { documentTitle, pdfViewerUrl } from '@services/dav/documents';

import type { IDocument } from '@typings';

import CloseIcon from 'vue-material-design-icons/Close.vue';
import PrevIcon from 'vue-material-design-icons/ChevronLeft.vue';
import NextIcon from 'vue-material-design-icons/ChevronRight.vue';
import SplitIcon from 'vue-material-design-icons/BookOpenPageVariantOutline.vue';
import ScanIcon from 'vue-material-design-icons/FileImageOutline.vue';
import TextIcon from 'vue-material-design-icons/TextBoxOutline.vue';

/**
 * Viewer for PDF documents, showing a scanned original and its
 * transcription next to each other.
 *
 * The PDFs themselves are rendered by the Nextcloud PDF viewer, one
 * instance per pane, so zoom, search and print work as everywhere else.
 */
defineOptions({
  name: 'DocumentViewer',
});

type Mode = 'both' | 'original' | 'text';

const MODE_KEY = 'memories_document_mode';

/** Below this width two pages next to each other are unreadable */
const WIDE = 900;

const props = withDefaults(
  defineProps<{
    /** PDF documents to page through */
    docs: IDocument[];
    /** More documents can be loaded after the last one */
    hasMore?: boolean;
  }>(),
  { hasMore: false },
);

const index = defineModel<number>('index', { required: true });

const emit = defineEmits<{
  close: [];
  /** Asked for the document after the last one loaded */
  more: [];
}>();

const mode = ref<Mode>((localStorage.getItem(MODE_KEY) as Mode) || 'both');
const wide = ref(window.innerWidth >= WIDE);

const doc = computed((): IDocument | null => props.docs[index.value] ?? null);
const title = computed(() => (doc.value ? documentTitle(doc.value) : ''));

/** What is actually shown, given the document and the screen */
const shown = computed((): Mode => {
  if (!doc.value?.text) return 'original';
  if (mode.value === 'both' && !wide.value) return 'original';
  return mode.value;
});

const originalUrl = computed(() => (doc.value ? pdfViewerUrl(doc.value.path) : ''));
const textUrl = computed(() => (doc.value?.text ? pdfViewerUrl(doc.value.text.path) : ''));

onMounted(() => {
  window.addEventListener('keydown', onKeydown);
  window.addEventListener('resize', onResize);
  document.addEventListener('webviewerloaded', onWebviewerLoaded);
});

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKeydown);
  window.removeEventListener('resize', onResize);
  document.removeEventListener('webviewerloaded', onWebviewerLoaded);
});

/**
 * Configure pdf.js in one of our frames before it starts.
 *
 * The page of files_pdfviewer does not load anything on its own: pdf.js
 * announces itself to the parent page with "webviewerloaded", and the
 * parent is expected to set the options (worker, fonts, language) that
 * the page carries as data attributes. This is what the Nextcloud viewer
 * does for its single frame, done here for each of ours.
 */
function onWebviewerLoaded(event: Event) {
  const source = (event as CustomEvent<{ source?: Window }>).detail?.source;
  const frame = [...document.querySelectorAll<HTMLIFrameElement>('.document-viewer iframe')].find(
    (f) => f.contentWindow === source,
  );
  const win = frame?.contentWindow as (Window & { PDFViewerApplicationOptions?: any }) | null | undefined;
  const options = win?.PDFViewerApplicationOptions;
  const head = frame?.contentDocument?.head;
  if (!options || !head) return;

  const param = (name: string) => head.getAttribute(`data-${name}`);

  options.setAll({
    disablePreferences: true,
    externalLinkTarget: 2,
    workerSrc: param('workersrc'),
    cMapUrl: param('cmapurl'),
    sandboxBundleSrc: param('sandbox'),
    enablePermissions: true,
    imageResourcesPath: param('imageresourcespath'),
    standardFontDataUrl: param('standardfontdataurl'),
    iccUrl: param('iccurl'),
    wasmUrl: param('wasmurl'),
    enableScripting: param('enablescripting') === 'true',
  });

  const lang = (document.documentElement.lang || 'en').split('-')[0];
  options.set('localeProperties', { lang });
}

function setMode(next: Mode) {
  mode.value = next;
  localStorage.setItem(MODE_KEY, next);
}

function go(step: number) {
  const next = index.value + step;
  if (next < 0) return;

  if (next >= props.docs.length) {
    if (props.hasMore) emit('more');
    return;
  }

  index.value = next;
}

function onResize() {
  wide.value = window.innerWidth >= WIDE;
}

function onKeydown(event: KeyboardEvent) {
  if (event.defaultPrevented) return;

  if (event.key === 'Escape') {
    emit('close');
  } else if (event.key === 'ArrowLeft') {
    go(-1);
  } else if (event.key === 'ArrowRight') {
    go(1);
  } else {
    return;
  }

  event.preventDefault();
}

/**
 * Key events do not leave an iframe, so once the reader clicked into a
 * PDF, Escape would no longer close the viewer. The frames are same
 * origin, so listen inside them too. Arrow keys stay with pdf.js there,
 * which scrolls the page with them.
 */
function onFrameLoad(event: Event) {
  try {
    const win = (event.target as HTMLIFrameElement).contentWindow;
    // Capture, because pdf.js handles Escape itself and stops it there
    win?.addEventListener(
      'keydown',
      (e: KeyboardEvent) => {
        if (e.key === 'Escape') emit('close');
      },
      true,
    );
  } catch {
    // cross origin; nothing to do
  }
}
</script>

<style lang="scss" scoped>
.document-viewer {
  position: fixed;
  inset: 0;
  z-index: var(--m-z-index-viewer, 10000);
  display: flex;
  flex-direction: column;
  background-color: var(--color-main-background);

  .bar {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 6px 8px 6px 16px;
    border-bottom: 1px solid var(--color-border);

    .title {
      flex: 1 1 auto;
      min-width: 0;
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
      font-weight: 600;

      .count {
        margin-left: 8px;
        font-weight: 400;
        color: var(--color-text-maxcontrast);
      }
    }

    .modes,
    .actions {
      display: flex;
      align-items: center;
      gap: 4px;
      flex: 0 0 auto;
    }

    @media (max-width: 600px) {
      flex-wrap: wrap;

      .title {
        flex-basis: 100%;
        order: -1;
      }
    }
  }

  .panes {
    flex: 1 1 auto;
    min-height: 0;
    display: flex;

    .pane {
      flex: 1 1 0;
      min-width: 0;
      display: flex;
      flex-direction: column;

      & + .pane {
        border-left: 1px solid var(--color-border-dark);
      }

      .label {
        padding: 3px 12px;
        font-size: 0.85em;
        font-weight: 600;
        color: var(--color-text-maxcontrast);
        background-color: var(--color-background-dark);
      }

      iframe {
        flex: 1 1 auto;
        width: 100%;
        border: none;
      }
    }
  }
}
</style>
