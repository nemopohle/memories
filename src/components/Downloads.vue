<template>
  <div class="downloads-outer">
    <div class="title">{{ t('memories', 'Downloads') }}</div>

    <p class="intro">
      {{
        t(
          'memories',
          'Each download is one ZIP file with the folders as they are in the cloud. It is put together while it downloads, so it starts right away; the size below is what to expect.',
        )
      }}
    </p>

    <XLoadingIcon v-if="loading" class="fill-block" />

    <ul v-else class="options">
      <li v-for="option of options" :key="option.kind" class="option">
        <component :is="option.icon" class="icon" :size="36" />

        <div class="text">
          <div class="name">{{ option.title }}</div>
          <div class="meta" v-if="summary">
            {{ n('memories', '%n file', '%n files', summary[option.kind].count) }}
            · {{ humanFileSize(summary[option.kind].size) }}
          </div>
        </div>

        <NcButton
          variant="primary"
          :href="url(option.kind)"
          :disabled="!!summary && !summary[option.kind].count"
          download
        >
          <template #icon><DownloadIcon :size="20" /></template>
          {{ t('memories', 'Download') }}
        </NcButton>
      </li>
    </ul>
  </div>
</template>

<script setup lang="ts">
import { markRaw, onMounted, ref } from 'vue';
import axios from '@nextcloud/axios';

import NcButton from '@nextcloud/vue/components/NcButton';

import XLoadingIcon from '@components/XLoadingIcon.vue';

import { translate as t, translatePlural as n } from '@services/l10n';
import { API } from '@services/API';
import { humanFileSize } from '@services/utils/algo';
import { showError } from '@services/utils/dialog';

import DownloadIcon from 'vue-material-design-icons/TrayArrowDown.vue';
import VideoIcon from 'vue-material-design-icons/PlayCircleOutline.vue';
import ImageIcon from 'vue-material-design-icons/ImageMultipleOutline.vue';
import DocumentIcon from 'vue-material-design-icons/FileDocumentMultipleOutline.vue';
import AllIcon from 'vue-material-design-icons/PackageVariantClosed.vue';

/**
 * Download every video, photo or document of the family archive, or all
 * of it, as one ZIP each. The server streams the ZIP while writing it,
 * so the buttons are plain links: the browser saves straight to disk.
 */
defineOptions({
  name: 'Downloads',
});

type Kind = 'videos' | 'photos' | 'documents' | 'all';
type Summary = Record<Kind, { count: number; size: number }>;

const options: { kind: Kind; title: string; icon: any }[] = [
  { kind: 'videos', title: t('memories', 'All videos'), icon: markRaw(VideoIcon) },
  { kind: 'photos', title: t('memories', 'All photos'), icon: markRaw(ImageIcon) },
  { kind: 'documents', title: t('memories', 'All documents'), icon: markRaw(DocumentIcon) },
  { kind: 'all', title: t('memories', 'Everything together'), icon: markRaw(AllIcon) },
];

const loading = ref(true);
const summary = ref<Summary | null>(null);

onMounted(async () => {
  try {
    summary.value = (await axios.get<Summary>(API.BULK_DOWNLOAD_SUMMARY())).data;
  } catch (e) {
    console.error(e);
    showError(t('memories', 'Could not load the downloads'));
  } finally {
    loading.value = false;
  }
});

function url(kind: Kind): string {
  return API.BULK_DOWNLOAD(kind);
}
</script>

<style lang="scss" scoped>
.downloads-outer {
  height: 100%;
  overflow-y: auto;
  padding: 8px 14px 14px 14px;

  .title {
    padding-bottom: 2px;
    font-size: 1.3em;
    font-weight: 400;
    line-height: 42px;
    border-bottom: 1px solid var(--color-border-dark);
  }

  .intro {
    margin: 12px 0;
    max-width: 640px;
    color: var(--color-text-maxcontrast);
  }

  .options {
    display: flex;
    flex-direction: column;
    gap: 10px;
    max-width: 640px;
    list-style: none;
    margin: 0;
    padding: 0;
  }

  .option {
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 12px 14px;
    border-radius: var(--border-radius-large, 12px);
    background-color: var(--color-background-hover);

    .icon {
      color: var(--color-primary-element);
      flex: 0 0 auto;
    }

    .text {
      flex: 1 1 auto;
      min-width: 0;

      .name {
        font-weight: 600;
      }

      .meta {
        font-size: 0.9em;
        color: var(--color-text-maxcontrast);
      }
    }
  }
}
</style>
