<template>
  <div class="conflicts">
    <XLoadingIcon v-if="loading" class="fill-block" />

    <NcEmptyContent
      v-else-if="!conflicts.length"
      :name="t('memories', 'Nothing to review')"
      :description="t('memories', 'The last import could decide everything on its own.')"
    >
      <template #icon><CheckCircleIcon /></template>
    </NcEmptyContent>

    <ul v-else class="list">
      <li v-for="conflict of conflicts" :key="conflict.id" class="conflict" :class="conflict.kind">
        <div class="head">
          <AlertIcon :size="18" />
          <span class="title">{{ titleOf(conflict) }}</span>
        </div>

        <p class="explain">{{ explainOf(conflict) }}</p>

        <!-- Which known person this record might be -->
        <template v-if="conflict.kind === 'ambiguous_match'">
          <div class="subject">
            <strong>{{ conflict.detail.name }}</strong>
            <span v-if="conflict.detail.life" class="life">{{ conflict.detail.life }}</span>
          </div>

          <ul class="candidates">
            <li v-for="candidate of conflict.candidates" :key="candidate.id">
              <div class="candidate">
                <div class="who">
                  <span class="name">{{ candidate.name }}</span>
                  <span class="life">{{ lifeOf(candidate.id) }}</span>
                  <span v-if="isMapped(candidate.id)" class="tag">
                    {{ t('memories', 'has photos assigned') }}
                  </span>
                </div>

                <NcButton v-if="writable" type="secondary" @click="resolve(conflict, 'merge', candidate.id)">
                  <template #icon><MergeIcon :size="18" /></template>
                  {{ t('memories', 'Same person') }}
                </NcButton>
              </div>
            </li>
          </ul>

          <div class="actions" v-if="writable">
            <NcButton type="tertiary" @click="resolve(conflict, 'separate')">
              {{ t('memories', 'Different people, keep both') }}
            </NcButton>
          </div>
        </template>

        <!-- A person whose facts changed a lot but kept their assignment -->
        <template v-else-if="conflict.kind === 'mapping_review'">
          <div class="change">
            <div class="was">
              <span class="label">{{ t('memories', 'Was') }}</span>
              {{ conflict.detail.was.name }} <span class="life">{{ conflict.detail.was.life }}</span>
            </div>
            <div class="now">
              <span class="label">{{ t('memories', 'Now') }}</span>
              {{ conflict.detail.now.name }} <span class="life">{{ conflict.detail.now.life }}</span>
            </div>
          </div>

          <div class="actions" v-if="writable">
            <NcButton type="secondary" @click="resolve(conflict, 'keep')">
              {{ t('memories', 'Assignment is still right') }}
            </NcButton>
            <NcButton type="tertiary" @click="resolve(conflict, 'unmap')">
              {{ t('memories', 'Remove the assignment') }}
            </NcButton>
          </div>
        </template>

        <!-- A person with photos who left the file -->
        <template v-else-if="conflict.kind === 'removed_mapped'">
          <div class="subject">
            <strong>{{ conflict.detail.name }}</strong>
            <span v-if="conflict.detail.life" class="life">{{ conflict.detail.life }}</span>
          </div>

          <div class="actions" v-if="writable">
            <NcButton type="secondary" @click="resolve(conflict, 'keep')">
              {{ t('memories', 'Keep the assignment') }}
            </NcButton>
            <NcButton type="tertiary" @click="resolve(conflict, 'unmap')">
              {{ t('memories', 'Remove the assignment') }}
            </NcButton>
          </div>
        </template>

        <!-- The file itself is inconsistent -->
        <template v-else>
          <pre class="detail">{{ JSON.stringify(conflict.detail, null, 2) }}</pre>

          <div class="actions" v-if="writable">
            <NcButton type="tertiary" @click="resolve(conflict, 'keep')">
              {{ t('memories', 'Understood') }}
            </NcButton>
          </div>
        </template>
      </li>
    </ul>
  </div>
</template>

<script lang="ts">
import { defineComponent, type PropType } from 'vue';

import NcButton from '@nextcloud/vue/dist/Components/NcButton.js';
import NcEmptyContent from '@nextcloud/vue/dist/Components/NcEmptyContent.js';

import XLoadingIcon from '@components/XLoadingIcon.vue';

import { translate as t } from '@services/l10n';
import { showError } from '@nextcloud/dialogs';
import * as dav from '@services/dav';

import type { IGenealogyConflict, IGenealogyPerson, ITree } from '@typings';

import AlertIcon from 'vue-material-design-icons/AlertCircleOutline.vue';
import CheckCircleIcon from 'vue-material-design-icons/CheckCircle.vue';
import MergeIcon from 'vue-material-design-icons/Merge.vue';

export default defineComponent({
  name: 'ConflictList',

  components: { NcButton, NcEmptyContent, XLoadingIcon, AlertIcon, CheckCircleIcon, MergeIcon },

  props: {
    tree: { type: Object as PropType<ITree>, required: true },
  },

  emits: {
    changed: () => true,
  },

  data: () => ({
    loading: false,
    conflicts: [] as IGenealogyConflict[],
    people: {} as Record<number, IGenealogyPerson>,
  }),

  computed: {
    writable(): boolean {
      return this.tree.writable;
    },
  },

  watch: {
    'tree.id'() {
      this.reload();
    },
  },

  mounted() {
    this.reload();
  },

  methods: {
    t,

    async reload() {
      this.loading = true;

      try {
        const res = await dav.getConflicts(this.tree.id);
        this.conflicts = res.conflicts;
        this.people = res.people;
      } catch (e) {
        console.error(e);
        showError(t('memories', 'Could not load the open questions'));
      } finally {
        this.loading = false;
      }
    },

    titleOf(conflict: IGenealogyConflict): string {
      switch (conflict.kind) {
        case 'ambiguous_match':
          return t('memories', 'Is this someone we already know?');
        case 'mapping_review':
          return t('memories', 'Please check this assignment');
        case 'removed_mapped':
          return t('memories', 'A person with photos is no longer in the file');
        default:
          return t('memories', 'The file contradicts itself');
      }
    },

    explainOf(conflict: IGenealogyConflict): string {
      switch (conflict.kind) {
        case 'ambiguous_match':
          return t(
            'memories',
            'This person from the new file resembles somebody already in the tree, but not clearly enough to decide it automatically. Nothing was merged, so you can take your time.',
          );
        case 'mapping_review':
          return t(
            'memories',
            'The name or the dates of this person changed noticeably in the new file. The assignment to their photos was kept; check that it is still the right one.',
          );
        case 'removed_mapped':
          return t(
            'memories',
            'They were not deleted, only hidden, and their photo assignment was kept. If they turn up in a later export, everything comes back.',
          );
        default:
          return t(
            'memories',
            'Two records in the file claim the same identifier. Neither was trusted; both were imported as separate people.',
          );
      }
    },

    lifeOf(personId: number): string {
      const person = this.people[personId];
      if (!person) return '';

      const birth = person.birth.y ?? '';
      const death = person.death.y ?? '';
      return birth || death ? `${birth} – ${death}` : '';
    },

    isMapped(personId: number): boolean {
      return !!this.people[personId]?.mapping;
    },

    async resolve(conflict: IGenealogyConflict, action: 'merge' | 'separate' | 'keep' | 'unmap', target?: number) {
      if (!conflict.id) return;

      try {
        await dav.resolveConflict(conflict.id, action, target);
        this.conflicts = this.conflicts.filter((c) => c.id !== conflict.id);
        this.$emit('changed');
      } catch (e) {
        console.error(e);
        showError(t('memories', 'Could not save that decision'));
      }
    },
  },
});
</script>

<style lang="scss" scoped>
.conflicts {
  height: 100%;
  overflow-y: auto;
  padding: 12px;

  .list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 12px;
  }

  .conflict {
    border: 1px solid var(--color-border);
    border-left: 4px solid var(--color-warning, #a65c42);
    border-radius: var(--border-radius-large, 12px);
    padding: 12px 14px;
    background-color: var(--color-main-background);

    &.removed_mapped {
      border-left-color: var(--color-text-maxcontrast);
    }

    .head {
      display: flex;
      align-items: center;
      gap: 6px;
      font-weight: 600;
    }

    .explain {
      margin: 6px 0 10px 0;
      color: var(--color-text-maxcontrast);
      font-size: 0.9em;
      max-width: 70ch;
    }

    .subject {
      margin-bottom: 8px;

      .life {
        margin-left: 8px;
        color: var(--color-text-maxcontrast);
      }
    }

    .candidates {
      list-style: none;
      margin: 0 0 10px 0;
      padding: 0;
      display: flex;
      flex-direction: column;
      gap: 6px;
    }

    .candidate {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
      flex-wrap: wrap;
      padding: 8px 10px;
      border-radius: var(--border-radius, 8px);
      background-color: var(--color-background-hover);

      .who {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;

        .name {
          font-weight: 500;
        }

        .life {
          color: var(--color-text-maxcontrast);
        }

        .tag {
          font-size: 0.78em;
          padding: 1px 6px;
          border-radius: 8px;
          background-color: var(--color-primary-element-light);
        }
      }
    }

    .change {
      display: flex;
      flex-direction: column;
      gap: 4px;
      margin-bottom: 10px;

      .label {
        display: inline-block;
        min-width: 44px;
        color: var(--color-text-maxcontrast);
        font-size: 0.85em;
      }

      .life {
        color: var(--color-text-maxcontrast);
      }
    }

    .detail {
      font-size: 0.8em;
      background-color: var(--color-background-dark);
      padding: 8px;
      border-radius: var(--border-radius, 8px);
      overflow-x: auto;
    }

    .actions {
      display: flex;
      flex-wrap: wrap;
      gap: 6px;
    }
  }
}
</style>
