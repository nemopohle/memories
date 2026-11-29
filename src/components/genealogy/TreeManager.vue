<template>
  <div class="manager">
    <!-- Create the first tree of an archive -->
    <section class="card" v-if="archives.length && writableArchives.length">
      <h3>{{ t('memories', 'Add a family tree') }}</h3>
      <p class="hint">
        {{ t('memories', 'A tree belongs to one archive. Only people who can open that archive can see the tree.') }}
      </p>

      <div class="form">
        <NcSelect
          v-model="newArchive"
          :options="writableArchives"
          label="path"
          :placeholder="t('memories', 'Archive')"
          :clearable="false"
        />
        <NcTextField :value.sync="newName" :label="t('memories', 'Name of the tree')" />
        <NcButton type="primary" :disabled="!newArchive || creating" @click="create">
          {{ t('memories', 'Create') }}
        </NcButton>
      </div>
    </section>

    <template v-if="tree">
      <!-- What is in the tree right now -->
      <section class="card">
        <h3>{{ tree.name }}</h3>

        <dl class="facts">
          <div>
            <dt>{{ t('memories', 'Archive') }}</dt>
            <dd>{{ tree.archive }}</dd>
          </div>
          <template v-if="lastImport">
            <div>
              <dt>{{ t('memories', 'Last import') }}</dt>
              <dd>{{ formatDate(lastImport.imported_at) }}</dd>
            </div>
            <div>
              <dt>{{ t('memories', 'People') }}</dt>
              <dd>{{ lastImport.person_count }}</dd>
            </div>
            <div>
              <dt>{{ t('memories', 'Families') }}</dt>
              <dd>{{ lastImport.family_count }}</dd>
            </div>
          </template>
          <div v-else>
            <dt>{{ t('memories', 'Last import') }}</dt>
            <dd>{{ t('memories', 'never') }}</dd>
          </div>
        </dl>

        <div class="actions" v-if="tree.writable">
          <input ref="file" type="file" accept=".ged,.gedcom,text/plain" hidden @change="onFile" />

          <NcButton type="primary" :disabled="uploading" @click="chooseFile">
            <template #icon><UploadIcon :size="18" /></template>
            {{ lastImport ? t('memories', 'Update GEDCOM') : t('memories', 'Import GEDCOM') }}
          </NcButton>

          <NcButton type="tertiary" @click="confirmDelete">
            <template #icon><DeleteIcon :size="18" /></template>
            {{ t('memories', 'Delete tree') }}
          </NcButton>
        </div>

        <NcProgressBar v-if="uploading" :value="progress" size="medium" />
      </section>

      <!-- The diff, before anything is written -->
      <section class="card preview" v-if="preview">
        <h3>{{ t('memories', 'New version analysed') }}</h3>
        <p class="hint">{{ preview.filename }}</p>

        <ul class="summary">
          <li class="added">
            <span class="sign">+</span>
            {{ n('memories', '%n person added', '%n people added', preview.summary.added) }}
          </li>
          <li class="changed">
            <span class="sign">~</span>
            {{ n('memories', '%n person changed', '%n people changed', preview.summary.changed) }}
          </li>
          <li class="removed">
            <span class="sign">−</span>
            {{ n('memories', '%n person no longer in the file', '%n people no longer in the file', preview.summary.removed) }}
          </li>
          <li class="restored" v-if="preview.summary.restored">
            <span class="sign">↺</span>
            {{ n('memories', '%n person is back', '%n people are back', preview.summary.restored) }}
          </li>
          <li class="conflicts" v-if="preview.summary.conflicts">
            <span class="sign">!</span>
            {{ n('memories', '%n assignment to review', '%n assignments to review', preview.summary.conflicts) }}
          </li>
        </ul>

        <details v-if="preview.preview.changed.length" class="details">
          <summary>{{ t('memories', 'What changed') }}</summary>
          <ul class="rows">
            <li v-for="row of preview.preview.changed" :key="row.id">
              <span class="was">{{ row.was }}</span>
              <span class="arrow">→</span>
              <span class="now">{{ row.now }}</span>
              <span class="fields">{{ fieldLabels(row.fields) }}</span>
            </li>
          </ul>
        </details>

        <details v-if="preview.preview.removed.length" class="details">
          <summary>{{ t('memories', 'No longer in the file') }}</summary>
          <ul class="rows">
            <li v-for="row of preview.preview.removed" :key="row.id">
              {{ row.name }} <span class="life">{{ row.life }}</span>
              <span v-if="row.mapped" class="tag">{{ t('memories', 'has photos assigned') }}</span>
            </li>
          </ul>
          <p class="hint">
            {{ t('memories', 'They are hidden, not deleted. Their photo assignments are kept and come back with them.') }}
          </p>
        </details>

        <details v-if="preview.preview.added.length" class="details">
          <summary>{{ t('memories', 'Newly added') }}</summary>
          <ul class="rows">
            <li v-for="(row, index) of preview.preview.added" :key="index">
              {{ row.name }} <span class="life">{{ row.life }}</span>
            </li>
          </ul>
        </details>

        <details v-if="preview.warnings.length" class="details warnings">
          <summary>{{ n('memories', '%n warning while reading the file', '%n warnings while reading the file', preview.warnings.length) }}</summary>
          <ul class="rows">
            <li v-for="(warning, index) of preview.warnings" :key="index">{{ warning }}</li>
          </ul>
        </details>

        <div class="actions">
          <NcButton type="primary" :disabled="applying" @click="apply">
            {{ t('memories', 'Apply changes') }}
          </NcButton>
          <NcButton type="tertiary" :disabled="applying" @click="cancel">
            {{ t('memories', 'Cancel') }}
          </NcButton>
        </div>
      </section>

      <!-- History -->
      <section class="card" v-if="imports.length">
        <h3>{{ t('memories', 'Import history') }}</h3>

        <table class="history">
          <thead>
            <tr>
              <th>{{ t('memories', 'When') }}</th>
              <th>{{ t('memories', 'File') }}</th>
              <th class="num">{{ t('memories', 'People') }}</th>
              <th class="num">+</th>
              <th class="num">~</th>
              <th class="num">−</th>
              <th class="num">!</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="entry of imports" :key="entry.id">
              <td>{{ formatDate(entry.imported_at) }}</td>
              <td class="file" :title="entry.filename">{{ entry.filename }}</td>
              <td class="num">{{ entry.person_count }}</td>
              <td class="num">{{ entry.added_count }}</td>
              <td class="num">{{ entry.changed_count }}</td>
              <td class="num">{{ entry.removed_count }}</td>
              <td class="num">{{ entry.conflicts_count }}</td>
            </tr>
          </tbody>
        </table>
      </section>
    </template>
  </div>
</template>

<script lang="ts">
import { defineComponent, type PropType } from 'vue';

import NcButton from '@nextcloud/vue/dist/Components/NcButton.js';
import NcTextField from '@nextcloud/vue/dist/Components/NcTextField.js';
import NcSelect from '@nextcloud/vue/dist/Components/NcSelect.js';
import NcProgressBar from '@nextcloud/vue/dist/Components/NcProgressBar.js';

import { translate as t, translatePlural as n } from '@services/l10n';
import { showError, showSuccess } from '@nextcloud/dialogs';
import * as dav from '@services/dav';
import * as utils from '@services/utils';

import type { IArchive, IGenealogyImport, IImportPreview, ITree } from '@typings';

import UploadIcon from 'vue-material-design-icons/Upload.vue';
import DeleteIcon from 'vue-material-design-icons/Delete.vue';

export default defineComponent({
  name: 'TreeManager',

  components: { NcButton, NcTextField, NcSelect, NcProgressBar, UploadIcon, DeleteIcon },

  props: {
    tree: { type: Object as PropType<ITree | null>, default: null },
    archives: { type: Array as PropType<IArchive[]>, default: () => [] },
  },

  emits: {
    /** A tree was created, imported into or deleted */
    changed: () => true,
  },

  data: () => ({
    newArchive: null as IArchive | null,
    newName: '',
    creating: false,

    uploading: false,
    progress: 0,
    preview: null as IImportPreview | null,
    applying: false,

    imports: [] as IGenealogyImport[],
  }),

  computed: {
    writableArchives(): IArchive[] {
      return this.archives.filter((archive) => archive.writable);
    },

    lastImport(): IGenealogyImport | null {
      return this.imports[0] ?? this.tree?.last_import ?? null;
    },
  },

  watch: {
    'tree.id'() {
      this.preview = null;
      this.loadHistory();
    },

    newArchive(archive: IArchive | null) {
      // Offer the archive name as the tree name, but let it be edited
      if (archive && !this.newName) this.newName = archive.name;
    },
  },

  mounted() {
    this.loadHistory();
  },

  methods: {
    t,
    n,

    formatDate(seconds: number): string {
      return utils.getLongDateStr(new Date(seconds * 1000), false, true);
    },

    async loadHistory() {
      if (!this.tree) {
        this.imports = [];
        return;
      }

      try {
        this.imports = await dav.getImports(this.tree.id);
      } catch (e) {
        console.error(e);
      }
    },

    async create() {
      if (!this.newArchive) return;

      this.creating = true;
      try {
        await dav.createTree(this.newName || this.newArchive.name, this.newArchive.folder_id);
        this.newName = '';
        this.newArchive = null;
        this.$emit('changed');
      } catch (e) {
        console.error(e);
        showError(t('memories', 'Could not create the tree'));
      } finally {
        this.creating = false;
      }
    },

    chooseFile() {
      (this.$refs.file as HTMLInputElement)?.click();
    },

    /**
     * Upload the file and show what it would change.
     *
     * The server writes nothing at this point; it parses the file, works out
     * the differences and keeps the file aside until the change is confirmed.
     */
    async onFile(event: Event) {
      const input = event.target as HTMLInputElement;
      const file = input.files?.[0];
      input.value = ''; // so the same file can be picked again
      if (!file || !this.tree) return;

      this.uploading = true;
      this.progress = 0;
      this.preview = null;

      try {
        this.preview = await dav.previewImport(this.tree.id, file, (percent) => (this.progress = percent));
      } catch (e: any) {
        console.error(e);
        showError(e?.response?.data?.message || t('memories', 'The file could not be read as a GEDCOM export'));
      } finally {
        this.uploading = false;
      }
    },

    async apply() {
      if (!this.preview) return;

      this.applying = true;
      try {
        await dav.applyImport(this.preview.import_id);
        showSuccess(t('memories', 'The family tree was updated'));
        this.preview = null;
        await this.loadHistory();
        this.$emit('changed');
      } catch (e: any) {
        console.error(e);
        showError(e?.response?.data?.message || t('memories', 'The update could not be applied'));
      } finally {
        this.applying = false;
      }
    },

    async cancel() {
      if (!this.preview) return;

      try {
        await dav.cancelImport(this.preview.import_id);
      } catch (e) {
        console.error(e);
      } finally {
        this.preview = null;
      }
    },

    async confirmDelete() {
      if (!this.tree) return;

      const confirmed = await utils.confirmDestructive({
        title: t('memories', 'Delete the family tree "{name}"?', { name: this.tree.name }),
        message: t(
          'memories',
          'This removes all its people and the photo assignments made for them. The photos themselves are not touched. This cannot be undone.',
        ),
        confirm: t('memories', 'Delete'),
        cancel: t('memories', 'Cancel'),
      });

      if (!confirmed) return;

      try {
        await dav.deleteTree(this.tree.id);
        this.$emit('changed');
      } catch (e) {
        console.error(e);
        showError(t('memories', 'Could not delete the tree'));
      }
    },

    fieldLabels(fields: string[]): string {
      const labels: Record<string, string> = {
        given_name: t('memories', 'first name'),
        surname: t('memories', 'surname'),
        sex: t('memories', 'sex'),
        birth_date: t('memories', 'date of birth'),
        birth_place: t('memories', 'place of birth'),
        death_date: t('memories', 'date of death'),
        death_place: t('memories', 'place of death'),
      };

      return fields.map((field) => labels[field] ?? field).join(', ');
    },
  },
});
</script>

<style lang="scss" scoped>
.manager {
  height: 100%;
  overflow-y: auto;
  padding: 12px;
  display: flex;
  flex-direction: column;
  gap: 12px;

  .card {
    border: 1px solid var(--color-border);
    border-radius: var(--border-radius-large, 12px);
    padding: 14px 16px;
    background-color: var(--color-main-background);

    h3 {
      margin: 0 0 4px 0;
      font-size: 1.1em;
    }

    .hint {
      margin: 0 0 10px 0;
      color: var(--color-text-maxcontrast);
      font-size: 0.9em;
      max-width: 70ch;
    }
  }

  .form {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;

    :deep(.v-select) {
      min-width: 240px;
    }
  }

  .facts {
    display: flex;
    flex-wrap: wrap;
    gap: 22px;
    margin: 0 0 12px 0;

    dt {
      font-size: 0.82em;
      color: var(--color-text-maxcontrast);
    }

    dd {
      margin: 0;
      font-weight: 500;
    }
  }

  .actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 6px;
  }

  .preview {
    border-left: 4px solid var(--color-primary-element);

    .summary {
      list-style: none;
      margin: 0 0 10px 0;
      padding: 0;
      display: flex;
      flex-direction: column;
      gap: 3px;

      .sign {
        display: inline-block;
        width: 1.2em;
        font-weight: 700;
      }

      .added .sign {
        color: var(--color-success, #46ba61);
      }
      .removed .sign {
        color: var(--color-error, #d44);
      }
      .conflicts .sign {
        color: var(--color-warning, #a65c42);
      }
    }

    .details {
      margin-bottom: 8px;

      summary {
        cursor: pointer;
        color: var(--color-text-maxcontrast);
      }

      .rows {
        list-style: none;
        margin: 6px 0 0 0;
        padding: 0 0 0 12px;
        max-height: 260px;
        overflow-y: auto;
        font-size: 0.9em;

        li {
          padding: 2px 0;
          display: flex;
          flex-wrap: wrap;
          gap: 6px;
        }

        .arrow,
        .life,
        .fields {
          color: var(--color-text-maxcontrast);
        }

        .tag {
          font-size: 0.85em;
          padding: 0 6px;
          border-radius: 8px;
          background-color: var(--color-primary-element-light);
        }
      }
    }
  }

  .history {
    width: 100%;
    border-collapse: collapse;
    font-size: 0.9em;

    th,
    td {
      text-align: left;
      padding: 5px 8px;
      border-bottom: 1px solid var(--color-border);
    }

    th {
      color: var(--color-text-maxcontrast);
      font-weight: 500;
    }

    .num {
      text-align: right;
      white-space: nowrap;
    }

    .file {
      max-width: 220px;
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
    }
  }
}
</style>
