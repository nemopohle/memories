<template>
  <NcModal v-if="open" :name="t('memories', 'Select a person from Memories')" size="normal" @close="emit('close')">
    <div class="picker">
      <div class="head">
        <h2>{{ t('memories', 'Select a person from Memories') }}</h2>
        <p v-if="person" class="subject">
          {{ person.name }}
          <span v-if="life" class="life">{{ life }}</span>
        </p>
      </div>

      <NcTextField
        class="search"
        v-model="query"
        :label="t('memories', 'Search people')"
        trailing-button-icon="close"
        :show-trailing-button="query !== ''"
        @trailing-button-click="query = ''"
      >
        <template #icon><MagnifyIcon :size="16" /></template>
      </NcTextField>

      <XLoadingIcon v-if="loading" class="fill-block" />

      <NcEmptyContent v-else-if="!results.length" :name="t('memories', 'No people found')">
        <template #icon><AccountSearchIcon /></template>
      </NcEmptyContent>

      <ul v-else class="results">
        <li v-for="candidate of results" :key="`${candidate.backend}:${candidate.id}`">
          <button class="result" type="button" @click="emit('select', candidate)">
            <img class="face" :src="portrait(candidate)" alt="" loading="lazy" @error="hide" />
            <span class="info">
              <span class="name">{{ candidate.name }}</span>
              <span class="meta">
                {{ n('memories', '%n photo', '%n photos', candidate.count) }}
                <span class="backend">{{ backendLabel(candidate.backend) }}</span>
              </span>
            </span>
          </button>
        </li>
      </ul>

      <div class="footer">
        <NcButton variant="tertiary" @click="emit('close')">{{ t('memories', 'Cancel') }}</NcButton>
      </div>
    </div>
  </NcModal>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue';

import NcModal from '@nextcloud/vue/components/NcModal';
import NcButton from '@nextcloud/vue/components/NcButton';
import NcTextField from '@nextcloud/vue/components/NcTextField';
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent';

import XLoadingIcon from '@components/XLoadingIcon.vue';

import { t, n } from '@services/l10n';
import * as dav from '@services/dav';

import type { IGenealogyBackend, IGenealogyPerson, IMemoriesPerson } from '@typings';

import MagnifyIcon from 'vue-material-design-icons/Magnify.vue';
import AccountSearchIcon from 'vue-material-design-icons/AccountSearch.vue';

defineOptions({
  name: 'MemoriesPersonPicker',
});

const props = withDefaults(
  defineProps<{
    open?: boolean;
    /** The genealogical person a Memories person is being picked for */
    person?: IGenealogyPerson | null;
    /** Already loaded candidates; fetched here when not given */
    candidates?: IMemoriesPerson[] | null;
  }>(),
  {
    open: false,
    person: null,
    candidates: null,
  },
);

const emit = defineEmits<{
  close: [];
  select: [candidate: IMemoriesPerson];
}>();

const query = ref('');
const loading = ref(false);
const people = ref<IMemoriesPerson[]>([]);

/**
 * Candidates matching the search, best first.
 *
 * With an empty search the person's own name is used as the query, so the
 * list opens on the people they are most likely to be.
 */
const results = computed((): IMemoriesPerson[] => {
  const source = props.candidates ?? people.value;
  const needle = normalize(query.value || props.person?.name || '');

  if (!needle) return source.slice(0, 100);

  const scored = source
    .map((candidate) => ({ candidate, score: matchScore(normalize(candidate.name), needle) }))
    .filter((entry) => entry.score > 0);

  scored.sort((a, b) => b.score - a.score || b.candidate.count - a.candidate.count);

  // With no hit at all, fall back to everything rather than an empty list
  if (!scored.length) return source.slice(0, 100);

  return scored.slice(0, 100).map((entry) => entry.candidate);
});

const life = computed((): string => {
  const birth = props.person?.birth.y ?? '';
  const death = props.person?.death.y ?? '';
  return birth || death ? `${birth} – ${death}` : '';
});

watch(
  () => props.open,
  (value: boolean) => {
    if (value) {
      query.value = '';
      load();
    }
  },
);

async function load() {
  if (props.candidates || people.value.length) return;

  loading.value = true;
  try {
    people.value = await dav.getMemoriesPeople();
  } catch (e) {
    console.error(e);
  } finally {
    loading.value = false;
  }
}

function portrait(candidate: IMemoriesPerson): string {
  return dav.personPortraitUrl(candidate.backend, String(candidate.id));
}

function hide(event: Event) {
  (event.target as HTMLElement).style.visibility = 'hidden';
}

function normalize(value: string): string {
  return value
    .toLowerCase()
    .replace(/ä/g, 'ae')
    .replace(/ö/g, 'oe')
    .replace(/ü/g, 'ue')
    .replace(/ß/g, 'ss')
    .normalize('NFD')
    .replace(/[̀-ͯ]/g, '')
    .replace(/[^a-z0-9]+/g, ' ')
    .trim();
}

/** How well a name matches a query, counting whole words. */
function matchScore(name: string, needle: string): number {
  if (name === needle) return 100;

  const words = needle.split(' ').filter(Boolean);
  let score = 0;

  for (const word of words) {
    if (name.split(' ').includes(word)) score += 10;
    else if (name.includes(word)) score += 4;
  }

  return score;
}

function backendLabel(backend: IGenealogyBackend): string {
  switch (backend) {
    case 'recognize':
      return t('memories', 'Recognize');
    case 'facerecognition':
      return t('memories', 'Face Recognition');
    default:
      return t('memories', 'Metadata');
  }
}
</script>

<style lang="scss" scoped>
.picker {
  display: flex;
  flex-direction: column;
  padding: 16px;
  max-height: 80vh;

  .head {
    h2 {
      margin: 0 0 2px 0;
      font-size: 1.2em;
    }

    .subject {
      margin: 0 0 10px 0;
      color: var(--color-text-maxcontrast);

      .life {
        margin-left: 6px;
      }
    }
  }

  .search {
    margin-bottom: 10px;
  }

  .results {
    flex: 1 1 auto;
    overflow-y: auto;
    list-style: none;
    margin: 0;
    padding: 0;

    .result {
      display: flex;
      align-items: center;
      gap: 10px;
      width: 100%;
      padding: 6px 8px;
      border: none;
      border-radius: var(--border-radius, 8px);
      background: transparent;
      text-align: left;
      cursor: pointer;

      &:hover,
      &:focus-visible {
        background-color: var(--color-background-hover);
      }

      // Same reason as on the person card: the row is the click target, so
      // the face and the name must not fall back to the default cursor.
      * {
        cursor: inherit;
      }

      .face {
        width: 44px;
        height: 44px;
        border-radius: 50%;
        object-fit: cover;
        background-color: var(--color-background-dark);
        flex: 0 0 auto;
      }

      .info {
        display: flex;
        flex-direction: column;
        min-width: 0;

        .name {
          font-weight: 500;
        }

        .meta {
          font-size: 0.85em;
          color: var(--color-text-maxcontrast);

          .backend {
            margin-left: 8px;
            opacity: 0.8;
          }
        }
      }
    }
  }

  .footer {
    display: flex;
    justify-content: flex-end;
    padding-top: 10px;
  }
}
</style>
