<template>
  <div class="genealogy-outer" ref="root">
    <div class="header">
      <div class="title">{{ t('memories', 'Family tree') }}</div>

      <!-- Only the trees of archives this user can open are ever listed -->
      <NcSelect
        v-if="trees.length > 1"
        class="tree-select"
        :model-value="tree"
        :options="trees"
        label="name"
        :clearable="false"
        :aria-label="t('memories', 'Select a family tree')"
        @update:model-value="selectTree"
      >
        <template #option="option">
          <span class="option">
            {{ option.name }}
            <span class="archive">{{ option.archive }}</span>
          </span>
        </template>
      </NcSelect>

      <div v-else-if="tree" class="single-tree">{{ tree.archive }}</div>

      <div class="spacer" />

      <div class="tabs" v-if="tree">
        <NcButton
          v-for="option of tabs"
          :key="option.key"
          :variant="tab === option.key ? 'primary' : 'tertiary'"
          @click="tab = option.key"
        >
          {{ option.label }}
          <span v-if="option.key === 'conflicts' && conflictCount" class="badge">{{ conflictCount }}</span>
        </NcButton>
      </div>
    </div>

    <XLoadingIcon v-if="loading" class="fill-block" />

    <!-- Nothing set up yet: either no archive at all, or no tree in one -->
    <template v-else-if="!trees.length">
      <NcEmptyContent v-if="!setupOpen" :name="t('memories', 'No family tree yet')" :description="emptyDescription">
        <template #icon><FamilyTreeIcon /></template>
        <template #action v-if="writableArchives.length">
          <NcButton variant="primary" @click="setupOpen = true">{{ t('memories', 'Set one up') }}</NcButton>
        </template>
      </NcEmptyContent>

      <TreeManager v-else :tree="null" :archives="archives" @changed="reload" />
    </template>

    <div class="body" v-else-if="tree" ref="body" :style="bodyStyle">
      <!-- The tree itself -->
      <template v-if="tab === 'tree'">
        <XLoadingIcon v-if="graphLoading" class="fill-block" />

        <NcEmptyContent
          v-else-if="!graph.people.length"
          :name="t('memories', 'This tree is empty')"
          :description="t('memories', 'Import a GEDCOM file to fill it.')"
        >
          <template #icon><FamilyTreeIcon /></template>
          <template #action v-if="tree.writable">
            <NcButton variant="primary" @click="tab = 'manage'">{{ t('memories', 'Import GEDCOM') }}</NcButton>
          </template>
        </NcEmptyContent>

        <div class="tree-area" v-else>
          <div class="graph-wrap">
            <!-- Admins can look at what they hid, everybody else never gets it -->
            <NcCheckboxRadioSwitch
              v-if="graph.can_hide && hiddenCount"
              class="show-hidden"
              type="switch"
              :model-value="showHidden"
              @update:model-value="showHidden = $event"
            >
              {{ t('memories', 'Show hidden people ({n})', { n: hiddenCount }) }}
            </NcCheckboxRadioSwitch>

            <div class="notice" v-if="graph.truncated">
              {{
                t(
                  'memories',
                  'This tree is large; a section around one person is shown. Open somebody to move the view.',
                )
              }}
            </div>

            <TreeGraph
              :people="visiblePeople"
              :families="graph.families"
              :focus-id="focusId"
              :center-id="centerId"
              @select="openPerson"
              @center="centerOn"
            />
          </div>

          <PersonDetail
            v-if="selected"
            class="detail"
            :person="selected"
            :tree="tree"
            :people="visiblePeople"
            :families="graph.families"
            :can-hide="!!graph.can_hide"
            @close="selected = null"
            @center="centerOn"
            @focus="openPerson"
            @assign="assign"
            @hide="setHidden"
            @portrait="portraitOf = $event"
          />
        </div>
      </template>

      <!-- Assignments to Memories people -->
      <MappingTable v-else-if="tab === 'mapping'" :tree="tree" @changed="onMappingChanged" />

      <!-- Open questions from the last import -->
      <ConflictList v-else-if="tab === 'conflicts'" :tree="tree" @changed="onConflictResolved" />

      <!-- Import and history -->
      <TreeManager v-else :tree="tree" :archives="archives" @changed="reload" />
    </div>

    <PortraitPicker :person="portraitOf" @close="portraitOf = null" />

    <MemoriesPersonPicker
      :open="assigning !== null"
      :person="assigning"
      @close="assigning = null"
      @select="applyAssignment"
    />
  </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, onUpdated, ref, useTemplateRef } from 'vue';

import NcButton from '@nextcloud/vue/components/NcButton';
import NcSelect from '@nextcloud/vue/components/NcSelect';
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent';
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch';

import XLoadingIcon from '@components/XLoadingIcon.vue';

import TreeGraph from './TreeGraph.vue';
import PersonDetail from './PersonDetail.vue';
import PortraitPicker from './PortraitPicker.vue';
import MappingTable from './MappingTable.vue';
import ConflictList from './ConflictList.vue';
import TreeManager from './TreeManager.vue';
import MemoriesPersonPicker from './MemoriesPersonPicker.vue';

import { t } from '@services/l10n';
import { showError, showSuccess } from '@services/utils/dialog';
import * as dav from '@services/dav';

import type { IArchive, IGenealogyGraph, IGenealogyPerson, IMemoriesPerson, ITree } from '@typings';

import FamilyTreeIcon from 'vue-material-design-icons/FamilyTree.vue';

type Tab = 'tree' | 'mapping' | 'conflicts' | 'manage';

/** Generations loaded around a person when the tree is too large for one page */
const GENERATIONS = 4;

/** The view never shrinks below this, however the measurement turns out. */
const MIN_HEIGHT = 320;

defineOptions({
  name: 'Genealogy',
});

const root = useTemplateRef<HTMLElement>('root');
const body = useTemplateRef<HTMLElement>('body');

const loading = ref(true);
const graphLoading = ref(false);

const archives = ref<IArchive[]>([]);
const trees = ref<ITree[]>([]);
const tree = ref<ITree | null>(null);
const tab = ref<Tab>('tree');

/** The setup form is open because there is no tree to show yet */
const setupOpen = ref(false);

const graph = ref<IGenealogyGraph>({ people: [], families: [], truncated: false } as unknown as IGenealogyGraph);
const selected = ref<IGenealogyPerson | null>(null);
const focusId = ref(0);

/** Person in the middle of the drawing; 0 is the home person of the tree */
const centerId = ref(0);

/** Height the view may use, measured rather than inherited (see measure) */
const availableHeight = ref<number | null>(null);
let observer: ResizeObserver | null = null;
const conflictCount = ref(0);

const assigning = ref<IGenealogyPerson | null>(null);

/** Person whose portrait is being chosen */
const portraitOf = ref<IGenealogyPerson | null>(null);

/** Admins only: draw the hidden branches too, dimmed */
const showHidden = ref(false);

/**
 * The people to draw.
 *
 * The server leaves hidden branches out for everybody but admins, so this
 * filter only matters for them; it is a view setting, not access control.
 */
const visiblePeople = computed((): IGenealogyPerson[] => {
  if (showHidden.value) return graph.value.people;
  return graph.value.people.filter((p) => !p.hidden);
});

const hiddenCount = computed((): number => graph.value.people.filter((p) => p.hidden).length);

const bodyStyle = computed((): Record<string, string> => {
  return availableHeight.value === null ? {} : { minHeight: `${availableHeight.value}px` };
});

const tabs = computed((): { key: Tab; label: string }[] => {
  return [
    { key: 'tree', label: t('memories', 'Tree') },
    { key: 'mapping', label: t('memories', 'Assignments') },
    { key: 'conflicts', label: t('memories', 'To review') },
    { key: 'manage', label: t('memories', 'Manage') },
  ];
});

const writableArchives = computed((): IArchive[] => {
  return archives.value.filter((archive) => archive.writable);
});

const emptyDescription = computed((): string => {
  if (!archives.value.length) {
    return t('memories', 'No archive of yours can hold a family tree yet.');
  }

  if (!writableArchives.value.length) {
    return t('memories', 'You can view family trees, but not create one in these archives.');
  }

  return t('memories', 'Pick an archive and import a GEDCOM export into it.');
});

onMounted(() => {
  reload();

  measure();
  window.addEventListener('resize', measure);

  // The header wraps on a narrow window, which changes where the body starts
  if (typeof ResizeObserver !== 'undefined' && root.value) {
    observer = new ResizeObserver(() => measure());
    observer.observe(root.value);
  }
});

onUpdated(() => {
  measure();
});

onBeforeUnmount(() => {
  window.removeEventListener('resize', measure);
  observer?.disconnect();
  observer = null;
});

/**
 * Work out how much room this view actually has.
 *
 * The view is meant to fill the window, which normally follows from the
 * chain of `height: 100%` above it. That chain turned out not to hold in
 * this app, so the height is measured instead: from the top of the body
 * down to the bottom of the area Nextcloud gives the app. Measuring is
 * what Timeline does for the same reason, so this is not a new idea here.
 */
function measure() {
  const el = body.value;
  if (!el) return;

  const top = el.getBoundingClientRect().top;

  // Prefer the container the app was given, so that any margin Nextcloud
  // keeps at the bottom is respected; fall back to the window when that
  // container has no height of its own either.
  const host = el.closest('.app-content-wrapper') ?? el.closest('#content-vue');
  const hostBottom = host?.getBoundingClientRect().bottom ?? 0;
  const bottom = hostBottom > top + MIN_HEIGHT ? hostBottom : window.innerHeight;

  const height = Math.max(MIN_HEIGHT, Math.round(bottom - top));
  if (height !== availableHeight.value) availableHeight.value = height;
}

async function reload() {
  loading.value = true;

  try {
    const [archiveList, treeList] = await Promise.all([dav.getArchives(), dav.getTrees()]);
    archives.value = archiveList;
    trees.value = treeList;

    // Keep the current tree selected across a reload where possible
    const current = tree.value?.id;
    tree.value = treeList.find((entry) => entry.id === current) ?? treeList[0] ?? null;

    // Once a tree exists, open on the tab where it can be filled
    if (tree.value) {
      setupOpen.value = false;
    } else {
      tab.value = 'manage';
    }
  } catch (e) {
    console.error(e);
    showError(t('memories', 'Could not load the family trees'));
  } finally {
    loading.value = false;
  }

  if (tree.value) {
    await Promise.all([loadAroundCenter(), loadConflictCount()]);
  }
}

function selectTree(next: ITree | null) {
  if (!next || next.id === tree.value?.id) return;

  tree.value = next;
  selected.value = null;
  focusId.value = 0;
  loadAroundCenter();
  loadConflictCount();
}

/**
 * Fetch the graph.
 *
 * With a person in focus the server sends only the generations around
 * them, which is what keeps a tree of a few thousand people from being
 * loaded whole on a small server.
 */
async function loadGraph(rootId?: number) {
  if (!tree.value) return;

  graphLoading.value = true;

  try {
    graph.value = await dav.getGraph(tree.value.id, rootId ?? null, GENERATIONS, GENERATIONS);

    // Keep the open detail panel in sync with the new data
    if (selected.value) {
      const id = selected.value.id;
      selected.value = graph.value.people.find((p) => p.id === id) ?? null;
    }
  } catch (e) {
    console.error(e);
    showError(t('memories', 'Could not load this family tree'));
  } finally {
    graphLoading.value = false;
  }
}

async function loadConflictCount() {
  if (!tree.value) return;

  try {
    const res = await dav.getConflicts(tree.value.id);
    conflictCount.value = res.conflicts.length;
  } catch (e) {
    console.error(e);
    conflictCount.value = 0;
  }
}

/** Open a person's details and move the middle of the tree to them. */
function openPerson(person: IGenealogyPerson) {
  selected.value = person;
  centerOn(person);
}

function centerKey(): string {
  return `memories_genealogy_center_${tree.value?.id ?? 0}`;
}

/**
 * Load the tree around the person last in the middle of it.
 *
 * A large tree only comes as a section, so the section has to be the one
 * around that person; a small one comes whole either way.
 */
async function loadAroundCenter() {
  centerId.value = Number(localStorage.getItem(centerKey()) || 0);

  await loadGraph();
  if (graph.value.truncated && centerId.value) await loadGraph(centerId.value);
}

/**
 * Move the view to a person.
 *
 * When only a section of the tree is loaded, this also fetches the
 * generations around them, so walking along a branch keeps working.
 */
async function centerOn(person: IGenealogyPerson) {
  if (graph.value.truncated) {
    await loadGraph(person.id);
    if (selected.value) selected.value = graph.value.people.find((p) => p.id === person.id) ?? person;
  }

  focusId.value = person.id;
  centerId.value = person.id;
  localStorage.setItem(centerKey(), String(person.id));
}

function assign(person: IGenealogyPerson) {
  assigning.value = person;
}

async function applyAssignment(candidate: IMemoriesPerson) {
  const person = assigning.value;
  assigning.value = null;
  if (!person) return;

  try {
    const updated = await dav.setMapping(person.id, candidate.backend, candidate.id);

    const index = graph.value.people.findIndex((p) => p.id === updated.id);
    if (index >= 0) graph.value.people[index] = updated;
    if (selected.value?.id === updated.id) selected.value = updated;

    showSuccess(t('memories', '{gedcom} is now {memories}', { gedcom: person.name, memories: candidate.name }));
  } catch (e) {
    console.error(e);
    showError(t('memories', 'Could not save the assignment'));
  }
}

/** Hide a person with their branch, or show them again (admins only). */
async function setHidden(person: IGenealogyPerson, hidden: boolean) {
  try {
    await dav.setHidden(person.id, hidden);

    // Keep the panel open on somebody still drawn
    if (hidden && !showHidden.value) selected.value = null;

    await loadGraph(graph.value.truncated ? focusId.value || undefined : undefined);

    showSuccess(
      hidden
        ? t('memories', '{name} is hidden with partners and ancestors', { name: person.name })
        : t('memories', '{name} is shown again', { name: person.name }),
    );
  } catch (e) {
    console.error(e);
    showError(t('memories', 'Could not change what is hidden'));
  }
}

function onMappingChanged() {
  // The portraits in the tree come from the assignments
  loadGraph(graph.value.truncated ? focusId.value || undefined : undefined);
}

function onConflictResolved() {
  conflictCount.value = Math.max(0, conflictCount.value - 1);
  loadGraph(graph.value.truncated ? focusId.value || undefined : undefined);
}
</script>

<style lang="scss" scoped>
.genealogy-outer {
  display: flex;
  flex-direction: column;
  height: 100%;
  min-height: 0;

  .header {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    padding: 6px 14px;
    border-bottom: 1px solid var(--color-border-dark);

    .title {
      font-size: 1.3em;
      font-weight: 400;
      line-height: 42px;
    }

    .tree-select {
      min-width: 220px;
    }

    .single-tree {
      color: var(--color-text-maxcontrast);
    }

    .spacer {
      flex: 1 1 auto;
    }

    .tabs {
      display: flex;
      flex-wrap: wrap;
      gap: 4px;

      .badge {
        margin-left: 6px;
        padding: 0 6px;
        border-radius: 8px;
        background-color: var(--color-warning, #a65c42);
        color: var(--color-primary-text, #fff);
        font-size: 0.85em;
      }
    }
  }

  .body {
    flex: 1 1 auto;
    min-height: 0;

    // A percentage height inside a flex item without a definite height
    // resolves to auto, which left the tree only as tall as its content.
    // Making this a flex column lets the view fill the window instead.
    display: flex;
    flex-direction: column;

    > * {
      flex: 1 1 auto;
      min-height: 0;
    }
  }

  .tree-area {
    display: flex;
    min-height: 0;

    .graph-wrap {
      position: relative;
      flex: 1 1 auto;
      min-width: 0;
    }

    .detail {
      flex: 0 0 320px;
      max-width: 90vw;
    }

    @media (max-width: 900px) {
      // On a narrow screen the panel takes over rather than squeezing the tree
      position: relative;

      .detail {
        position: absolute;
        inset: 0;
        flex: 1 1 auto;
        z-index: 10;
      }
    }
  }

  .show-hidden {
    position: absolute;
    top: 8px;
    left: 12px;
    z-index: 6;
    padding: 0 10px;
    border-radius: var(--border-radius-pill, 16px);
    background: var(--color-main-background);
    box-shadow: 0 1px 4px var(--color-box-shadow);
  }

  .notice {
    position: absolute;
    top: 8px;
    left: 50%;
    transform: translateX(-50%);
    z-index: 5;
    max-width: 90%;
    padding: 5px 12px;
    border-radius: var(--border-radius-pill, 16px);
    background-color: var(--color-main-background);
    box-shadow: 0 1px 6px var(--color-box-shadow);
    font-size: 0.85em;
    color: var(--color-text-maxcontrast);
  }

  .option {
    display: flex;
    flex-direction: column;

    .archive {
      font-size: 0.82em;
      color: var(--color-text-maxcontrast);
    }
  }
}
</style>
