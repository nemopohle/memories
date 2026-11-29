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
        <NcTextField v-model="newName" :label="t('memories', 'Name of the tree')" />
        <NcButton variant="primary" :disabled="!newArchive || creating" @click="create">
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

          <NcButton variant="primary" :disabled="uploading" @click="chooseFile">
            <template #icon><UploadIcon :size="18" /></template>
            {{ lastImport ? t('memories', 'Update GEDCOM') : t('memories', 'Import GEDCOM') }}
          </NcButton>

          <NcButton variant="tertiary" @click="confirmDelete">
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
            {{
              n(
                'memories',
                '%n person no longer in the file',
                '%n people no longer in the file',
                preview.summary.removed,
              )
            }}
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
            {{
              t('memories', 'They are hidden, not deleted. Their photo assignments are kept and come back with them.')
            }}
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
          <summary>
            {{
              n(
                'memories',
                '%n warning while reading the file',
                '%n warnings while reading the file',
                preview.warnings.length,
              )
            }}
          </summary>
          <ul class="rows">
            <li v-for="(warning, index) of preview.warnings" :key="index">{{ warning }}</li>
          </ul>
        </details>

        <div class="actions">
          <NcButton variant="primary" :disabled="applying" @click="apply">
            {{ t('memories', 'Apply changes') }}
          </NcButton>
          <NcButton variant="tertiary" :disabled="applying" @click="cancel">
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

<script setup lang="ts">
import { computed, onMounted, ref, useTemplateRef, watch } from 'vue';

import NcButton from '@nextcloud/vue/components/NcButton';
import NcTextField from '@nextcloud/vue/components/NcTextField';
import NcSelect from '@nextcloud/vue/components/NcSelect';
import NcProgressBar from '@nextcloud/vue/components/NcProgressBar';

import { t, n } from '@services/l10n';
import { showError, showSuccess, confirmDestructive } from '@services/utils/dialog';
import { getLongDateStr } from '@services/utils/date';
import * as dav from '@services/dav';

import type { IArchive, IGenealogyImport, IImportPreview, ITree } from '@typings';

import UploadIcon from 'vue-material-design-icons/Upload.vue';
import DeleteIcon from 'vue-material-design-icons/Delete.vue';

defineOptions({
  name: 'TreeManager',
});

const props = withDefaults(
  defineProps<{
    tree?: ITree | null;
    archives?: IArchive[];
  }>(),
  {
    tree: null,
    archives: () => [],
  },
);

const emit = defineEmits<{
  /** A tree was created, imported into or deleted */
  changed: [];
}>();

const file = useTemplateRef<HTMLInputElement>('file');

const newArchive = ref<IArchive | null>(null);
const newName = ref('');
const creating = ref(false);

const uploading = ref(false);
const progress = ref(0);
const preview = ref<IImportPreview | null>(null);
const applying = ref(false);

const imports = ref<IGenealogyImport[]>([]);

const writableArchives = computed((): IArchive[] => {
  return props.archives.filter((archive) => archive.writable);
});

const lastImport = computed((): IGenealogyImport | null => {
  return imports.value[0] ?? props.tree?.last_import ?? null;
});

watch(
  () => props.tree?.id,
  () => {
    preview.value = null;
    loadHistory();
  },
);

watch(newArchive, (archive: IArchive | null) => {
  // Offer the archive name as the tree name, but let it be edited
  if (archive && !newName.value) newName.value = archive.name;
});

onMounted(() => {
  loadHistory();
});

function formatDate(seconds: number): string {
  return getLongDateStr(new Date(seconds * 1000), false, true);
}

async function loadHistory() {
  if (!props.tree) {
    imports.value = [];
    return;
  }

  try {
    imports.value = await dav.getImports(props.tree.id);
  } catch (e) {
    console.error(e);
  }
}

async function create() {
  if (!newArchive.value) return;

  creating.value = true;
  try {
    await dav.createTree(newName.value || newArchive.value.name, newArchive.value.folder_id);
    newName.value = '';
    newArchive.value = null;
    emit('changed');
  } catch (e) {
    console.error(e);
    showError(t('memories', 'Could not create the tree'));
  } finally {
    creating.value = false;
  }
}

function chooseFile() {
  file.value?.click();
}

/**
 * Upload the file and show what it would change.
 *
 * The server writes nothing at this point; it parses the file, works out
 * the differences and keeps the file aside until the change is confirmed.
 */
async function onFile(event: Event) {
  const input = event.target as HTMLInputElement;
  const selected = input.files?.[0];
  input.value = ''; // so the same file can be picked again
  if (!selected || !props.tree) return;

  uploading.value = true;
  progress.value = 0;
  preview.value = null;

  try {
    preview.value = await dav.previewImport(props.tree.id, selected, (percent) => (progress.value = percent));
  } catch (e: any) {
    console.error(e);
    showError(e?.response?.data?.message || t('memories', 'The file could not be read as a GEDCOM export'));
  } finally {
    uploading.value = false;
  }
}

async function apply() {
  if (!preview.value) return;

  applying.value = true;
  try {
    await dav.applyImport(preview.value.import_id);
    showSuccess(t('memories', 'The family tree was updated'));
    preview.value = null;
    await loadHistory();
    emit('changed');
  } catch (e: any) {
    console.error(e);
    showError(e?.response?.data?.message || t('memories', 'The update could not be applied'));
  } finally {
    applying.value = false;
  }
}

async function cancel() {
  if (!preview.value) return;

  try {
    await dav.cancelImport(preview.value.import_id);
  } catch (e) {
    console.error(e);
  } finally {
    preview.value = null;
  }
}

async function confirmDelete() {
  if (!props.tree) return;

  const confirmed = await confirmDestructive({
    title: t('memories', 'Delete the family tree "{name}"?', { name: props.tree.name }),
    message: t(
      'memories',
      'This removes all its people and the photo assignments made for them. The photos themselves are not touched. This cannot be undone.',
    ),
    confirm: t('memories', 'Delete'),
    cancel: t('memories', 'Cancel'),
  });

  if (!confirmed) return;

  try {
    await dav.deleteTree(props.tree.id);
    emit('changed');
  } catch (e) {
    console.error(e);
    showError(t('memories', 'Could not delete the tree'));
  }
}

function fieldLabels(fields: string[]): string {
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
}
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
