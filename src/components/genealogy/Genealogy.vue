<template>
  <div class="genealogy-outer">
    <div class="header">
      <div class="title">{{ t('memories', 'Family tree') }}</div>

      <!-- Only the trees of archives this user can open are ever listed -->
      <NcSelect
        v-if="trees.length > 1"
        class="tree-select"
        :value="tree"
        :options="trees"
        label="name"
        :clearable="false"
        :aria-label="t('memories', 'Select a family tree')"
        @input="selectTree"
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
          :type="tab === option.key ? 'primary' : 'tertiary'"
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
      <NcEmptyContent
        v-if="!setupOpen"
        :name="t('memories', 'No family tree yet')"
        :description="emptyDescription"
      >
        <template #icon><FamilyTreeIcon /></template>
        <template #action v-if="writableArchives.length">
          <NcButton type="primary" @click="setupOpen = true">{{ t('memories', 'Set one up') }}</NcButton>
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
            <NcButton type="primary" @click="tab = 'manage'">{{ t('memories', 'Import GEDCOM') }}</NcButton>
          </template>
        </NcEmptyContent>

        <div class="tree-area" v-else>
          <div class="graph-wrap">
            <div class="notice" v-if="graph.truncated">
              {{ t('memories', 'This tree is large; a section around one person is shown. Open somebody to move the view.') }}
            </div>

            <TreeGraph
              :people="graph.people"
              :families="graph.families"
              :focus-id="focusId"
              :root-id="graphRoot"
              @select="openPerson"
            />
          </div>

          <PersonDetail
            v-if="selected"
            class="detail"
            :person="selected"
            :tree="tree"
            :people="graph.people"
            :families="graph.families"
            @close="selected = null"
            @center="centerOn"
            @focus="openPerson"
            @assign="assign"
          />
        </div>
      </template>

      <!-- Assignments to Memories people -->
      <MappingTable v-else-if="tab === 'mapping'" ref="mapping" :tree="tree" @changed="onMappingChanged" />

      <!-- Open questions from the last import -->
      <ConflictList v-else-if="tab === 'conflicts'" :tree="tree" @changed="onConflictResolved" />

      <!-- Import and history -->
      <TreeManager v-else :tree="tree" :archives="archives" @changed="reload" />
    </div>

    <MemoriesPersonPicker
      :open="assigning !== null"
      :person="assigning"
      @close="assigning = null"
      @select="applyAssignment"
    />
  </div>
</template>

<script lang="ts">
import { defineComponent } from 'vue';

import NcButton from '@nextcloud/vue/dist/Components/NcButton.js';
import NcSelect from '@nextcloud/vue/dist/Components/NcSelect.js';
import NcEmptyContent from '@nextcloud/vue/dist/Components/NcEmptyContent.js';

import XLoadingIcon from '@components/XLoadingIcon.vue';

import TreeGraph from './TreeGraph.vue';
import PersonDetail from './PersonDetail.vue';
import MappingTable from './MappingTable.vue';
import ConflictList from './ConflictList.vue';
import TreeManager from './TreeManager.vue';
import MemoriesPersonPicker from './MemoriesPersonPicker.vue';

import { translate as t } from '@services/l10n';
import { showError, showSuccess } from '@nextcloud/dialogs';
import * as dav from '@services/dav';

import type { IArchive, IGenealogyGraph, IGenealogyPerson, IMemoriesPerson, ITree } from '@typings';

import FamilyTreeIcon from 'vue-material-design-icons/FamilyTree.vue';

type Tab = 'tree' | 'mapping' | 'conflicts' | 'manage';

/** Generations loaded around a person when the tree is too large for one page */
const GENERATIONS = 4;

/** The view never shrinks below this, however the measurement turns out. */
const MIN_HEIGHT = 320;

export default defineComponent({
  name: 'Genealogy',

  components: {
    NcButton,
    NcSelect,
    NcEmptyContent,
    XLoadingIcon,
    TreeGraph,
    PersonDetail,
    MappingTable,
    ConflictList,
    TreeManager,
    MemoriesPersonPicker,
    FamilyTreeIcon,
  },

  data: () => ({
    loading: true,
    graphLoading: false,

    archives: [] as IArchive[],
    trees: [] as ITree[],
    tree: null as ITree | null,
    tab: 'tree' as Tab,

    /** The setup form is open because there is no tree to show yet */
    setupOpen: false,

    graph: { people: [], families: [], truncated: false } as unknown as IGenealogyGraph,
    selected: null as IGenealogyPerson | null,
    focusId: 0,
    /** Person the current graph was loaded around, and is drawn around */
    graphRoot: 0,

    /** Height the view may use, measured rather than inherited (see measure) */
    availableHeight: null as number | null,
    observer: null as ResizeObserver | null,
    conflictCount: 0,

    assigning: null as IGenealogyPerson | null,
  }),

  computed: {
    bodyStyle(): Record<string, string> {
      return this.availableHeight === null ? {} : { minHeight: `${this.availableHeight}px` };
    },

    tabs(): { key: Tab; label: string }[] {
      return [
        { key: 'tree', label: t('memories', 'Tree') },
        { key: 'mapping', label: t('memories', 'Assignments') },
        { key: 'conflicts', label: t('memories', 'To review') },
        { key: 'manage', label: t('memories', 'Manage') },
      ];
    },

    writableArchives(): IArchive[] {
      return this.archives.filter((archive) => archive.writable);
    },

    emptyDescription(): string {
      if (!this.archives.length) {
        return t('memories', 'No archive of yours can hold a family tree yet.');
      }

      if (!this.writableArchives.length) {
        return t('memories', 'You can view family trees, but not create one in these archives.');
      }

      return t('memories', 'Pick an archive and import a GEDCOM export into it.');
    },
  },

  mounted() {
    this.reload();

    this.measure();
    window.addEventListener('resize', this.measure);

    // The header wraps on a narrow window, which changes where the body starts
    if (typeof ResizeObserver !== 'undefined') {
      this.observer = new ResizeObserver(() => this.measure());
      this.observer.observe(this.$el);
    }
  },

  updated() {
    this.measure();
  },

  beforeDestroy() {
    window.removeEventListener('resize', this.measure);
    this.observer?.disconnect();
    this.observer = null;
  },

  methods: {
    t,

    /**
     * Work out how much room this view actually has.
     *
     * The view is meant to fill the window, which normally follows from the
     * chain of `height: 100%` above it. That chain turned out not to hold in
     * this app, so the height is measured instead: from the top of the body
     * down to the bottom of the area Nextcloud gives the app. Measuring is
     * what Timeline does for the same reason, so this is not a new idea here.
     */
    measure() {
      const body = this.$refs.body as HTMLElement | undefined;
      if (!body) return;

      const top = body.getBoundingClientRect().top;

      // Prefer the container the app was given, so that any margin Nextcloud
      // keeps at the bottom is respected; fall back to the window when that
      // container has no height of its own either.
      const host = body.closest('.app-content-wrapper') ?? body.closest('#content-vue');
      const hostBottom = host?.getBoundingClientRect().bottom ?? 0;
      const bottom = hostBottom > top + MIN_HEIGHT ? hostBottom : window.innerHeight;

      const height = Math.max(MIN_HEIGHT, Math.round(bottom - top));
      if (height !== this.availableHeight) this.availableHeight = height;
    },

    async reload() {
      this.loading = true;

      try {
        const [archives, trees] = await Promise.all([dav.getArchives(), dav.getTrees()]);
        this.archives = archives;
        this.trees = trees;

        // Keep the current tree selected across a reload where possible
        const current = this.tree?.id;
        this.tree = trees.find((tree) => tree.id === current) ?? trees[0] ?? null;

        // Once a tree exists, open on the tab where it can be filled
        if (this.tree) {
          this.setupOpen = false;
        } else {
          this.tab = 'manage';
        }
      } catch (e) {
        console.error(e);
        showError(t('memories', 'Could not load the family trees'));
      } finally {
        this.loading = false;
      }

      if (this.tree) {
        await Promise.all([this.loadGraph(), this.loadConflictCount()]);
      }
    },

    selectTree(tree: ITree | null) {
      if (!tree || tree.id === this.tree?.id) return;

      this.tree = tree;
      this.selected = null;
      this.focusId = 0;
      this.loadGraph();
      this.loadConflictCount();
    },

    /**
     * Fetch the graph.
     *
     * With a person in focus the server sends only the generations around
     * them, which is what keeps a tree of a few thousand people from being
     * loaded whole on a small server.
     */
    async loadGraph(root?: number) {
      if (!this.tree) return;

      this.graphLoading = true;

      try {
        this.graph = await dav.getGraph(this.tree.id, root ?? null, GENERATIONS, GENERATIONS);
        this.graphRoot = root ?? 0;

        // Keep the open detail panel in sync with the new data
        if (this.selected) {
          this.selected = this.graph.people.find((p) => p.id === this.selected!.id) ?? null;
        }
      } catch (e) {
        console.error(e);
        showError(t('memories', 'Could not load this family tree'));
      } finally {
        this.graphLoading = false;
      }
    },

    async loadConflictCount() {
      if (!this.tree) return;

      try {
        const res = await dav.getConflicts(this.tree.id);
        this.conflictCount = res.conflicts.length;
      } catch (e) {
        console.error(e);
        this.conflictCount = 0;
      }
    },

    openPerson(person: IGenealogyPerson) {
      this.selected = person;
      this.focusId = person.id;
    },

    /**
     * Move the view to a person.
     *
     * When only a section of the tree is loaded, this also fetches the
     * generations around them, so walking along a branch keeps working.
     */
    async centerOn(person: IGenealogyPerson) {
      if (this.graph.truncated) {
        await this.loadGraph(person.id);
        this.selected = this.graph.people.find((p) => p.id === person.id) ?? person;
      }

      this.focusId = person.id;
    },

    assign(person: IGenealogyPerson) {
      this.assigning = person;
    },

    async applyAssignment(candidate: IMemoriesPerson) {
      const person = this.assigning;
      this.assigning = null;
      if (!person) return;

      try {
        const updated = await dav.setMapping(person.id, candidate.backend, candidate.id);

        const index = this.graph.people.findIndex((p) => p.id === updated.id);
        if (index >= 0) this.$set(this.graph.people, index, updated);
        if (this.selected?.id === updated.id) this.selected = updated;

        showSuccess(t('memories', '{gedcom} is now {memories}', { gedcom: person.name, memories: candidate.name }));
      } catch (e) {
        console.error(e);
        showError(t('memories', 'Could not save the assignment'));
      }
    },

    onMappingChanged() {
      // The portraits in the tree come from the assignments
      this.loadGraph(this.graph.truncated ? this.focusId || undefined : undefined);
    },

    onConflictResolved() {
      this.conflictCount = Math.max(0, this.conflictCount - 1);
      this.loadGraph(this.graph.truncated ? this.focusId || undefined : undefined);
    },
  },
});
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
