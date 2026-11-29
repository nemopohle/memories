<template>
  <div class="mapping">
    <div class="toolbar">
      <div class="filters">
        <NcButton
          v-for="option of filters"
          :key="option.key"
          :variant="filter === option.key ? 'primary' : 'tertiary'"
          @click="setFilter(option.key)"
        >
          {{ option.label }}
          <!-- The count belongs to the filter that produced it, not to "All" -->
          <span v-if="option.key === filter" class="count">{{ total }}</span>
        </NcButton>
      </div>

      <NcTextField
        class="search"
        v-model="search"
        :label="t('memories', 'Search by name')"
        trailing-button-icon="close"
        :show-trailing-button="search !== ''"
        @trailing-button-click="search = ''"
      >
        <template #icon><MagnifyIcon :size="16" /></template>
      </NcTextField>
    </div>

    <XLoadingIcon v-if="loading && !people.length" class="fill-block" />

    <NcEmptyContent
      v-else-if="!people.length"
      :name="t('memories', 'Nothing to show here')"
      :description="emptyDescription"
    >
      <template #icon><AccountIcon /></template>
    </NcEmptyContent>

    <template v-else>
      <div class="rows">
        <div v-for="{ person, suggestion } of rows" :key="person.id" class="row" :class="{ inactive: !person.active }">
          <div class="side gedcom">
            <div class="name">
              {{ person.name }}
              <span v-if="!person.active" class="tag">{{ t('memories', 'not in file') }}</span>
            </div>
            <div class="meta">
              <span v-if="lifeOf(person)">{{ lifeOf(person) }}</span>
              <span v-if="person.birth.place">{{ person.birth.place }}</span>
            </div>
          </div>

          <div class="arrow" aria-hidden="true"><ChevronRightIcon :size="18" /></div>

          <div class="side memories">
            <!-- Already connected -->
            <template v-if="person.mapping">
              <div class="mapped">
                <img class="face" :src="portraitOf(person)" alt="" loading="lazy" @error="hide" />
                <div class="info">
                  <div class="name">{{ person.mapping.cluster_name }}</div>
                  <div class="meta">
                    <CheckIcon :size="12" />
                    {{ mappedLabel(person) }}
                  </div>
                </div>
              </div>
            </template>

            <!-- A proposal we are reasonably sure about -->
            <template v-else-if="suggestion">
              <div class="suggestion" :class="`confidence-${suggestion.confidence}`">
                <img class="face" :src="portraitOfSuggestion(suggestion)" alt="" loading="lazy" @error="hide" />
                <div class="info">
                  <div class="name">{{ suggestion.name }}</div>
                  <div class="meta">
                    {{ n('memories', '%n photo', '%n photos', suggestion.count) }}
                    <span class="confidence">{{ confidenceLabel(suggestion.confidence) }}</span>
                  </div>
                </div>
              </div>
            </template>

            <div v-else class="unmapped">{{ t('memories', 'Not assigned') }}</div>
          </div>

          <div class="actions" v-if="writable">
            <template v-if="person.mapping">
              <NcButton variant="tertiary" :aria-label="t('memories', 'Change')" @click="pick(person)">
                <template #icon><PencilIcon :size="18" /></template>
              </NcButton>
              <NcButton variant="tertiary" :aria-label="t('memories', 'Remove assignment')" @click="unmap(person)">
                <template #icon><LinkOffIcon :size="18" /></template>
              </NcButton>
            </template>

            <template v-else-if="suggestion">
              <NcButton variant="primary" @click="accept(person)">
                {{ t('memories', 'Assign') }}
              </NcButton>
              <NcButton variant="tertiary" :aria-label="t('memories', 'Choose another')" @click="pick(person)">
                <template #icon><AccountSearchIcon :size="18" /></template>
              </NcButton>
            </template>

            <NcButton v-else variant="secondary" @click="pick(person)">
              {{ t('memories', 'Select person') }}
            </NcButton>
          </div>
        </div>
      </div>

      <div class="pager" v-if="total > people.length || offset > 0">
        <NcButton variant="tertiary" :disabled="offset === 0" @click="page(-1)">
          {{ t('memories', 'Previous') }}
        </NcButton>
        <span class="position">{{ positionLabel }}</span>
        <NcButton variant="tertiary" :disabled="offset + people.length >= total" @click="page(1)">
          {{ t('memories', 'Next') }}
        </NcButton>
      </div>
    </template>

    <MemoriesPersonPicker
      :open="picking !== null"
      :person="picking"
      :candidates="candidates"
      @close="picking = null"
      @select="applyPick"
    />
  </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

import NcButton from '@nextcloud/vue/components/NcButton';
import NcTextField from '@nextcloud/vue/components/NcTextField';
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent';

import XLoadingIcon from '@components/XLoadingIcon.vue';
import MemoriesPersonPicker from './MemoriesPersonPicker.vue';

import { t, n } from '@services/l10n';
import { showError, showSuccess } from '@services/utils/dialog';
import * as dav from '@services/dav';

import type { IGenealogyPerson, IMappingSuggestion, IMemoriesPerson, ITree } from '@typings';

import MagnifyIcon from 'vue-material-design-icons/Magnify.vue';
import AccountIcon from 'vue-material-design-icons/Account.vue';
import AccountSearchIcon from 'vue-material-design-icons/AccountSearch.vue';
import ChevronRightIcon from 'vue-material-design-icons/ChevronRight.vue';
import CheckIcon from 'vue-material-design-icons/Check.vue';
import PencilIcon from 'vue-material-design-icons/Pencil.vue';
import LinkOffIcon from 'vue-material-design-icons/LinkOff.vue';

type Filter = 'all' | 'unmapped' | 'mapped' | 'inactive';

const PAGE_SIZE = 50;

defineOptions({
  name: 'MappingTable',
});

const props = defineProps<{
  tree: ITree;
}>();

const emit = defineEmits<{
  changed: [];
}>();

const loading = ref(false);
const filter = ref<Filter>('unmapped');
const search = ref('');
const offset = ref(0);
const total = ref(0);
const people = ref<IGenealogyPerson[]>([]);
const suggestions = ref<Record<number, IMappingSuggestion[]>>({});
const candidates = ref<IMemoriesPerson[] | null>(null);
const picking = ref<IGenealogyPerson | null>(null);
let searchTimer = 0;

const writable = computed((): boolean => props.tree.writable);

/**
 * The people to draw, each with the best proposal the server made.
 *
 * Pairing them here keeps the template free of repeated lookups that
 * TypeScript cannot narrow.
 */
const rows = computed((): { person: IGenealogyPerson; suggestion: IMappingSuggestion | null }[] => {
  return people.value.map((person) => ({
    person,
    suggestion: person.mapping ? null : (suggestions.value[person.id]?.[0] ?? null),
  }));
});

const filters = computed((): { key: Filter; label: string }[] => {
  return [
    { key: 'all', label: t('memories', 'All') },
    { key: 'unmapped', label: t('memories', 'Not assigned') },
    { key: 'mapped', label: t('memories', 'Assigned') },
    { key: 'inactive', label: t('memories', 'No longer in file') },
  ];
});

const emptyDescription = computed((): string => {
  if (search.value) return t('memories', 'No person of that name is in this tree.');
  if (filter.value === 'unmapped') return t('memories', 'Every person in this tree is assigned.');
  return '';
});

const positionLabel = computed((): string => {
  const from = offset.value + 1;
  const to = offset.value + people.value.length;
  return t('memories', '{from}–{to} of {total}', { from, to, total: total.value });
});

watch(
  () => props.tree.id,
  () => {
    offset.value = 0;
    reload();
  },
);

watch(filter, () => {
  offset.value = 0;
  reload();
});

watch(search, () => {
  // Wait for the typing to stop before asking the server
  window.clearTimeout(searchTimer);
  searchTimer = window.setTimeout(() => {
    offset.value = 0;
    reload();
  }, 300);
});

onMounted(() => {
  reload();
  loadCandidates();
});

onBeforeUnmount(() => {
  window.clearTimeout(searchTimer);
});

async function reload() {
  loading.value = true;

  try {
    const page = await dav.getPeople(props.tree.id, {
      filter: filter.value,
      search: search.value,
      offset: offset.value,
      limit: PAGE_SIZE,
      suggest: true,
    });

    people.value = page.people;
    total.value = page.total;
    suggestions.value = page.suggestions;
  } catch (e) {
    console.error(e);
    showError(t('memories', 'Could not load the people of this tree'));
  } finally {
    loading.value = false;
  }
}

/** The picker is much faster when the cluster list is already here */
async function loadCandidates() {
  try {
    candidates.value = await dav.getMemoriesPeople();
  } catch (e) {
    console.error(e);
  }
}

function setFilter(value: Filter) {
  filter.value = value;
}

function page(direction: number) {
  offset.value = Math.max(0, offset.value + direction * PAGE_SIZE);
  reload();
}

function lifeOf(person: IGenealogyPerson): string {
  const birth = person.birth.y ?? '';
  const death = person.death.y ?? '';
  return birth || death ? `${birth} – ${death}` : '';
}

function portraitOf(person: IGenealogyPerson): string {
  return dav.personPortraitUrl(person.mapping!.backend, person.mapping!.cluster_id);
}

function portraitOfSuggestion(suggestion: IMappingSuggestion): string {
  return dav.personPortraitUrl(suggestion.backend, String(suggestion.id));
}

function confidenceLabel(confidence: string): string {
  switch (confidence) {
    case 'high':
      return t('memories', 'match: certain');
    case 'medium':
      return t('memories', 'match: likely');
    default:
      return t('memories', 'match: possible');
  }
}

function mappedLabel(person: IGenealogyPerson): string {
  return person.mapping?.source === 'auto' ? t('memories', 'assigned automatically') : t('memories', 'assigned');
}

function hide(event: Event) {
  (event.target as HTMLElement).style.visibility = 'hidden';
}

function pick(person: IGenealogyPerson) {
  picking.value = person;
}

async function applyPick(candidate: IMemoriesPerson) {
  const person = picking.value;
  picking.value = null;
  if (!person) return;

  await assign(person, candidate.backend, candidate.id, candidate.name);
}

async function accept(person: IGenealogyPerson) {
  const suggestion = suggestions.value[person.id]?.[0];
  if (!suggestion) return;

  await assign(person, suggestion.backend, suggestion.id, suggestion.name);
}

async function assign(
  person: IGenealogyPerson,
  backend: IMemoriesPerson['backend'],
  clusterId: number | string,
  name: string,
) {
  try {
    const updated = await dav.setMapping(person.id, backend, clusterId);
    replace(updated);
    emit('changed');
    showSuccess(t('memories', '{gedcom} is now {memories}', { gedcom: person.name, memories: name }));
  } catch (e) {
    console.error(e);
    showError(t('memories', 'Could not save the assignment'));
  }
}

async function unmap(person: IGenealogyPerson) {
  try {
    const updated = await dav.deleteMapping(person.id);
    replace(updated);
    emit('changed');
  } catch (e) {
    console.error(e);
    showError(t('memories', 'Could not remove the assignment'));
  }
}

/**
 * Put an updated person back into the list.
 *
 * On the "not assigned" filter the row no longer belongs there, so it is
 * dropped instead; the counts are corrected without another round trip.
 */
function replace(updated: IGenealogyPerson) {
  const index = people.value.findIndex((p) => p.id === updated.id);
  if (index < 0) return;

  const belongs =
    filter.value === 'all' ||
    (filter.value === 'mapped' && updated.mapping) ||
    (filter.value === 'unmapped' && !updated.mapping) ||
    (filter.value === 'inactive' && !updated.active);

  if (belongs) {
    people.value[index] = updated;
    return;
  }

  people.value.splice(index, 1);
  total.value = Math.max(0, total.value - 1);
}
</script>

<style lang="scss" scoped>
.mapping {
  display: flex;
  flex-direction: column;
  height: 100%;
  min-height: 0;

  .toolbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 8px 12px;

    .filters {
      display: flex;
      flex-wrap: wrap;
      gap: 4px;

      .count {
        margin-left: 6px;
        opacity: 0.7;
      }
    }

    .search {
      max-width: 280px;
    }
  }

  .rows {
    flex: 1 1 auto;
    overflow-y: auto;
    padding: 0 12px 12px 12px;
  }

  .row {
    display: grid;
    grid-template-columns: 1fr 28px 1fr auto;
    align-items: center;
    gap: 10px;
    padding: 10px 4px;
    border-bottom: 1px solid var(--color-border);

    &.inactive {
      opacity: 0.6;
    }

    @media (max-width: 700px) {
      grid-template-columns: 1fr;

      .arrow {
        display: none;
      }
    }

    .side {
      min-width: 0;

      .name {
        font-weight: 500;
        overflow: hidden;
        text-overflow: ellipsis;

        .tag {
          margin-left: 6px;
          font-size: 0.75em;
          font-weight: 400;
          padding: 1px 6px;
          border-radius: 8px;
          background-color: var(--color-background-dark);
          color: var(--color-text-maxcontrast);
        }
      }

      .meta {
        font-size: 0.85em;
        color: var(--color-text-maxcontrast);
        display: flex;
        gap: 10px;
        overflow: hidden;
        white-space: nowrap;
      }
    }

    .arrow {
      color: var(--color-text-maxcontrast);
      text-align: center;
    }

    .mapped,
    .suggestion {
      display: flex;
      align-items: center;
      gap: 8px;
      min-width: 0;

      .face {
        width: 36px;
        height: 36px;
        border-radius: 50%;
        object-fit: cover;
        background-color: var(--color-background-dark);
        flex: 0 0 auto;
      }

      .info {
        min-width: 0;

        .name {
          font-weight: 500;
        }

        .meta {
          font-size: 0.82em;
          color: var(--color-text-maxcontrast);
          display: flex;
          align-items: center;
          gap: 4px;
        }
      }
    }

    .suggestion {
      // A proposal must not look like a decision that was already made
      opacity: 0.9;

      .confidence {
        margin-left: 6px;
        padding: 1px 6px;
        border-radius: 8px;
        background-color: var(--color-background-dark);
      }

      &.confidence-high .confidence {
        background-color: var(--color-success, #46ba61);
        color: var(--color-primary-text, #fff);
      }
    }

    .unmapped {
      color: var(--color-text-maxcontrast);
      font-style: italic;
    }

    .actions {
      display: flex;
      gap: 4px;
      justify-content: flex-end;
    }
  }

  .pager {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 10px;
    padding: 8px;

    .position {
      color: var(--color-text-maxcontrast);
      font-size: 0.9em;
    }
  }
}
</style>
