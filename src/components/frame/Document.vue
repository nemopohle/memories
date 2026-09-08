<template>
  <div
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
    </div>

    <div class="name">{{ title }}</div>
    <div class="subtitle" v-if="data.label">{{ data.label }}</div>
  </div>
</template>

<script lang="ts">
import { defineComponent, type PropType } from 'vue';

import * as utils from '@services/utils';

import type { IDocument, IPhoto } from '@typings';

import FileDocumentIcon from 'vue-material-design-icons/FileDocumentOutline.vue';
import FileImageIcon from 'vue-material-design-icons/FileImageOutline.vue';
import FilePdfIcon from 'vue-material-design-icons/FilePdfBox.vue';

export default defineComponent({
  name: 'Document',

  props: {
    data: {
      type: Object as PropType<IDocument>,
      required: true,
    },
  },

  emits: {
    click: (doc: IDocument) => true,
  },

  data: () => ({
    /** Card is (or was) close enough to the viewport to load its preview */
    visible: false,
    /** Nextcloud has no preview for this file after all */
    previewFailed: false,
    observer: null as IntersectionObserver | null,
  }),

  mounted() {
    // Only fetch previews for cards the user can actually see. The grid may
    // hold thousands of documents, so this is what keeps the page cheap.
    if (typeof IntersectionObserver === 'undefined') {
      this.visible = true;
      return;
    }

    this.observer = new IntersectionObserver(
      (entries) => {
        if (entries.some((entry) => entry.isIntersecting)) {
          this.visible = true;
          this.disconnect();
        }
      },
      { rootMargin: '200px' },
    );
    this.observer.observe(this.$el);
  },

  beforeDestroy() {
    this.disconnect();
  },

  computed: {
    showPreview(): boolean {
      return this.visible && this.data.haspreview && !this.previewFailed;
    },

    previewUrl(): string {
      return utils.getPreviewUrl({
        photo: { fileid: this.data.fileid, etag: this.data.etag } as IPhoto,
        sqsize: 512,
      });
    },

    /** File name without the extension, which is just noise in a gallery */
    title(): string {
      const name = this.data.basename;
      const dot = name.lastIndexOf('.');
      return dot > 0 ? name.substring(0, dot) : name;
    },

    tooltip(): string {
      return this.data.label ? `${this.data.label}${this.data.filename}` : this.data.filename;
    },

    icon() {
      if (this.data.mimetype === 'application/pdf') return FilePdfIcon;
      if (this.data.mimetype.startsWith('image/')) return FileImageIcon;
      return FileDocumentIcon;
    },
  },

  methods: {
    onPreviewError() {
      // Nextcloud claimed a preview was available but could not make one
      // (e.g. PDF previews without ghostscript). Fall back to the icon.
      this.previewFailed = true;
    },

    disconnect() {
      this.observer?.disconnect();
      this.observer = null;
    },
  },
});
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
