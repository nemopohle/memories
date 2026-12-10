<template>
  <NcModal
    v-if="person && person.mapping"
    :name="t('memories', 'Choose a portrait')"
    size="normal"
    @close="emit('close')"
  >
    <div class="portrait-picker">
      <div class="head">
        <h2>{{ t('memories', 'Choose a portrait') }}</h2>
        <p class="subject">{{ person.name }}</p>
      </div>

      <XLoadingIcon v-if="loading" class="fill-block" />

      <NcEmptyContent v-else-if="!choices.length" :name="t('memories', 'No photos of this person')">
        <template #icon><AccountIcon /></template>
      </NcEmptyContent>

      <ul v-else class="choices">
        <li v-for="fileid of choices" :key="fileid">
          <button
            type="button"
            class="choice"
            :class="{ saving: saving === fileid }"
            :disabled="saving !== null"
            :aria-label="t('memories', 'Use this photo')"
            @click="choose(fileid)"
          >
            <img :src="url(fileid)" alt="" loading="lazy" @error="hide($event)" />
          </button>
        </li>
      </ul>
    </div>
  </NcModal>
</template>

<script setup lang="ts">
import { ref, watch } from 'vue';

import NcModal from '@nextcloud/vue/components/NcModal';
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent';

import XLoadingIcon from '@components/XLoadingIcon.vue';

import { t } from '@services/l10n';
import { showError } from '@services/utils/dialog';
import * as dav from '@services/dav';

import type { IGenealogyPerson } from '@typings';

import AccountIcon from 'vue-material-design-icons/Account.vue';

/**
 * Pick the portrait of a person in the family tree from the photos of the
 * Memories person they are mapped to, each cropped to the face.
 */
defineOptions({
  name: 'PortraitPicker',
});

const props = defineProps<{
  person: IGenealogyPerson | null;
}>();

const emit = defineEmits<{
  close: [];
}>();

const loading = ref(false);
const choices = ref<number[]>([]);
const saving = ref<number | null>(null);

watch(
  () => props.person,
  async (person) => {
    choices.value = [];
    const mapping = person?.mapping;
    if (!mapping) return;

    loading.value = true;
    try {
      choices.value = await dav.getPortraitChoices(mapping.backend, mapping.cluster_id);
    } catch (e) {
      console.error(e);
      showError(t('memories', 'Could not load the photos of this person'));
    } finally {
      loading.value = false;
    }
  },
  { immediate: true },
);

function url(fileid: number): string {
  const mapping = props.person!.mapping!;
  return dav.portraitChoiceUrl(mapping.backend, mapping.cluster_id, fileid);
}

async function choose(fileid: number) {
  const mapping = props.person?.mapping;
  if (!mapping) return;

  saving.value = fileid;
  try {
    await dav.setPortrait(mapping.backend, mapping.cluster_id, fileid);
    emit('close');
  } catch (e) {
    console.error(e);
    showError(t('memories', 'Could not change the portrait'));
  } finally {
    saving.value = null;
  }
}

/** A photo whose face could not be cropped is left out */
function hide(event: Event) {
  ((event.target as HTMLElement).closest('li') as HTMLElement | null)?.style.setProperty('display', 'none');
}
</script>

<style lang="scss" scoped>
.portrait-picker {
  padding: 16px;
  min-height: 320px;

  .head {
    h2 {
      margin: 0;
      font-size: 1.2em;
    }

    .subject {
      margin: 2px 0 12px 0;
      color: var(--color-text-maxcontrast);
    }
  }

  .choices {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(96px, 1fr));
    gap: 8px;
    list-style: none;
    margin: 0;
    padding: 0;
    max-height: 60vh;
    overflow-y: auto;
  }

  .choice {
    width: 100%;
    aspect-ratio: 4 / 5;
    padding: 0;
    margin: 0;
    border: 2px solid transparent;
    border-radius: var(--border-radius-large, 10px);
    overflow: hidden;
    cursor: pointer;
    background-color: var(--color-background-dark);

    &:hover,
    &:focus-visible {
      border-color: var(--color-primary-element);
    }

    &.saving {
      opacity: 0.5;
    }

    img {
      width: 100%;
      height: 100%;
      object-fit: cover;
      display: block;
    }
  }
}
</style>
