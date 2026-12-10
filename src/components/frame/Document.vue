<template>
  <div
    ref="root"
    class="doc"
    :class="{
      [`doc--${data.fileid}`]: true,
      'has-preview': showPreview,
    }"
    :title="tooltip"
    role="button"
    tabindex="0"
    @click="$emit('click', data)"
    @keydown.enter="$emit('click', data)"
  >
    <div class="thumb">
      <XImg
        v-if="showPreview"
        class="ximg fill-block"
        :class="`memories-thumb-${data.fileid}`"
        :src="previewUrl"
        :alt="data.basename"
        @error="onPreviewError"
      />

      <component v-else :is="icon" class="icon" :size="42" />

      <span class="text-badge" v-if="data.text" :title="t('memories', 'With transcription')">
        <TextIcon :size="14" />
        {{ t('memories', 'Text') }}
      </span>
    </div>

    <div class="name">{{ title }}</div>
    <div class="subtitle" v-if="data.label">{{ data.label }}</div>
  </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue';

import XImg from '@components/frame/XImg.vue';

import { getPreviewUrl } from '@services/utils/preview';
import { documentTitle } from '@services/dav/documents';
import { translate as t } from '@services/l10n';

import type { IDocument, IPhoto } from '@typings';

import FileDocumentIcon from 'vue-material-design-icons/FileDocumentOutline.vue';
import FileImageIcon from 'vue-material-design-icons/FileImageOutline.vue';
import FilePdfIcon from 'vue-material-design-icons/FilePdfBox.vue';
import TextIcon from 'vue-material-design-icons/TextBoxOutline.vue';

defineOptions({
  name: 'Document',
});

const props = defineProps<{
  data: IDocument;
}>();

defineEmits<{
  click: [doc: IDocument];
}>();

const root = useTemplateRef<HTMLDivElement>('root');

/** Card is (or was) close enough to the viewport to load its preview */
const visible = ref(false);
/** Nextcloud has no preview for this file after all */
const previewFailed = ref(false);
let observer: IntersectionObserver | null = null;

onMounted(() => {
  // Only fetch previews for cards the user can actually see. The grid may
  // hold thousands of documents, so this is what keeps the page cheap.
  if (typeof IntersectionObserver === 'undefined' || !root.value) {
    visible.value = true;
    return;
  }

  observer = new IntersectionObserver(
    (entries) => {
      if (entries.some((entry) => entry.isIntersecting)) {
        visible.value = true;
        disconnect();
      }
    },
    { rootMargin: '200px' },
  );
  observer.observe(root.value);
});

onBeforeUnmount(disconnect);

const showPreview = computed(() => visible.value && props.data.haspreview && !previewFailed.value);

const previewUrl = computed(() =>
  getPreviewUrl({
    photo: { fileid: props.data.fileid, etag: props.data.etag } as IPhoto,
    sqsize: 512,
  }),
);

/** File name without the extension, which is just noise in a gallery */
const title = computed(() => documentTitle(props.data));

const tooltip = computed(() => (props.data.label ? `${props.data.label}${props.data.filename}` : props.data.filename));

const icon = computed(() => {
  if (props.data.mimetype === 'application/pdf') return FilePdfIcon;
  if (props.data.mimetype.startsWith('image/')) return FileImageIcon;
  return FileDocumentIcon;
});

function onPreviewError() {
  // Nextcloud claimed a preview was available but could not make one
  // (e.g. PDF previews without ghostscript). Fall back to the icon.
  previewFailed.value = true;
}

function disconnect() {
  observer?.disconnect();
  observer = null;
}
</script>

<style lang="scss" scoped>
.doc {
  cursor: pointer;
  display: flex;
  flex-direction: column;
  outline: none;

  > .thumb {
    position: relative;
    width: 100%;
    aspect-ratio: 1 / 1;
    border-radius: 10px;
    overflow: hidden;
    background-color: var(--color-background-dark);
    display: flex;
    align-items: center;
    justify-content: center;

    :deep img {
      object-fit: cover;
      width: 100%;
      height: 100%;
    }

    > .icon {
      opacity: 0.4;
    }

    > .text-badge {
      position: absolute;
      right: 6px;
      bottom: 6px;
      display: flex;
      align-items: center;
      gap: 3px;
      padding: 1px 7px 1px 5px;
      border-radius: 10px;
      font-size: 11px;
      font-weight: 600;
      color: var(--color-primary-element-text);
      background-color: var(--color-primary-element);
    }
  }

  &:hover > .thumb,
  &:focus-visible > .thumb {
    outline: 2px solid var(--color-primary-element);
  }

  > .name {
    margin-top: 4px;
    font-size: 0.9em;
    line-height: 1.2em;
    max-height: 2.4em;
    overflow: hidden;
    word-break: break-word;
  }

  > .subtitle {
    font-size: 0.8em;
    opacity: 0.6;
    line-height: 1.2em;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}
</style>
