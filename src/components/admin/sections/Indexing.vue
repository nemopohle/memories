<template>
  <div class="admin-section">
    <h2>{{ $options.title }}</h2>

    <template v-if="status">
      <NcNoteCard :type="status.indexed_count > 0 ? 'success' : 'warning'">
        {{ t('memories', '{n} media files have been indexed', { n: status.indexed_count }) }}
      </NcNoteCard>

      <div v-if="status.failure_count > 0">
        <NcNoteCard type="warning">
          {{ t('memories', '{n} media files failed indexing and were skipped.', { n: status.failure_count }) }}
          <a :href="API.FAILURE_LOGS()" target="_blank">{{ t('memories', 'View failure logs.') }}</a>
        </NcNoteCard>

        {{ t('memories', 'Files that failed indexing will not be indexed again unless they change.') }}
        {{ t('memories', 'You can manually retry files that failed indexing.') }}
        <br />
        <code>occ memories:index --retry</code>
      </div>

      <NcNoteCard :type="status.last_index_job_status_type">
        {{ t('memories', 'Automatic Indexing status: {status}', { status: status.last_index_job_status }) }}
      </NcNoteCard>
      <NcNoteCard v-if="status.last_index_job_start" :type="status.last_index_job_duration ? 'success' : 'warning'">
        {{ t('memories', 'Last index job was run {t} seconds ago.', { t: status.last_index_job_start }) }}
        {{
          status.last_index_job_duration
            ? t('memories', 'It took {t} seconds to complete.', { t: status.last_index_job_duration })
            : t('memories', 'It is still running or was interrupted.')
        }}
      </NcNoteCard>
      <NcNoteCard v-if="status.last_index_job_start > 3600" type="error">
        {{
          t(
            'memories',
            'Looks like it has been more than an hour since the last index job was run. Make sure Nextcloud cron is configured correctly.',
          )
        }}
      </NcNoteCard>
      <NcNoteCard type="error" v-if="status.bad_encryption">
        {{
          t(
            'memories',
            'Only server-side encryption (OC_DEFAULT_MODULE) is supported, but another encryption module is enabled.',
          )
        }}
      </NcNoteCard>
    </template>

    <div>
      {{
        t(
          'memories',
          'The EXIF indexes are built and checked in a periodic background task. Be careful when selecting anything other than automatic indexing. For example, setting the indexing to only timeline folders may cause delays before media becomes available to users, since the user configures the timeline only after logging in.',
        )
      }}
      <NcCheckboxRadioSwitch
        :checked.sync="config['memories.index.mode']"
        value="1"
        name="idxm_radio"
        type="radio"
        @update:checked="update('memories.index.mode')"
        >{{ t('memories', 'Index all media automatically (recommended)') }}
      </NcCheckboxRadioSwitch>
      <NcCheckboxRadioSwitch
        :checked.sync="config['memories.index.mode']"
        value="2"
        name="idxm_radio"
        type="radio"
        @update:checked="update('memories.index.mode')"
        >{{ t('memories', 'Index per-user timeline folders (not recommended)') }}
      </NcCheckboxRadioSwitch>
      <NcCheckboxRadioSwitch
        :checked.sync="config['memories.index.mode']"
        value="3"
        name="idxm_radio"
        type="radio"
        @update:checked="update('memories.index.mode')"
        >{{ t('memories', 'Index a fixed relative path') }}
      </NcCheckboxRadioSwitch>
      <NcCheckboxRadioSwitch
        :checked.sync="config['memories.index.mode']"
        value="0"
        name="idxm_radio"
        type="radio"
        @update:checked="update('memories.index.mode')"
        >{{ t('memories', 'Disable background indexing') }}
      </NcCheckboxRadioSwitch>

      <NcTextField
        :label="t('memories', 'Indexing path (relative, all users)')"
        :label-visible="true"
        :value="config['memories.index.path']"
        @change="update('memories.index.path', $event.target.value)"
        v-if="config['memories.index.mode'] === '3'"
      />
    </div>

    <br />

    <div>
      <h3>{{ t('memories', 'People from file metadata') }}</h3>

      {{
        t(
          'memories',
          'Software such as digiKam, Lightroom or Picasa can tag people directly inside the image file. Memories reads these tags while indexing and shows the people under People, so an existing library keeps its names without any face detection.',
        )
      }}
      {{
        t(
          'memories',
          'This needs no additional app and no machine learning. Indexing stays about as fast as before, since the tags are read from metadata that is parsed anyway.',
        )
      }}
      <br />
      <br />

      {{ t('memories', 'The file stays the source of truth: rename or remove a person in your photo manager, and the change is applied the next time the file is indexed.') }}

      <NcCheckboxRadioSwitch
        :checked.sync="config['memories.xmp_faces.enabled']"
        type="switch"
        @update:checked="update('memories.xmp_faces.enabled')"
        >{{ t('memories', 'Import people tagged in file metadata') }}
      </NcCheckboxRadioSwitch>

      <template v-if="config['memories.xmp_faces.enabled']">
        {{ t('memories', 'Files already indexed are not read again automatically. To import people from your existing photos, run:') }}
        <br />
        <code>occ memories:index --force</code>

        <NcNoteCard v-if="sconfig.recognize_enabled || sconfig.facerecognition_installed" type="info">
          {{
            t(
              'memories',
              'Another face recognition app is enabled. Both sets of people are shown, each in its own view in the sidebar.',
            )
          }}
        </NcNoteCard>
      </template>
    </div>

    <div>
      {{ t('memories', 'Folders with a ".nomedia" or a ".nomemories" file are always excluded from indexing.') }}
      {{ t('memories', 'You can optionally use a regular expression to exclude matching paths from being indexed.') }}
      {{ t('memories', 'For example, to exclude special QNAP folders:') }}
      <br />
      <code>\/@(Recycle|eaDir)\/</code>
      <br />
      {{ t('memories', 'Or, exclude all files starting with "private-" or "backup-":') }}
      <br />
      <code>\/(private|backup)-[^\/]*$</code>
      <br />
      {{ t('memories', 'You can use the regex101 website to validate and test the pattern:') }}
      <a target="_blank" href="https://regex101.com/">
        {{ t('memories', 'External Link') }}
      </a>

      <NcTextField
        class="regex-field"
        :label="t('memories', 'Exclude paths matching regular expression')"
        :label-visible="true"
        :value.sync="config['memories.index.path.blacklist']"
        :error="!blacklistRegexValid"
        @change="blacklistRegexValid && update('memories.index.path.blacklist', $event.target.value)"
      />
    </div>

    <br />

    <div>
      {{ t('memories', 'For advanced usage, perform a run of indexing by running:') }}
      <br />
      <code>occ memories:index</code>
      <br />
      {{ t('memories', 'Run index in parallel with 4 threads:') }}
      <br />
      <code>bash -c 'for i in {1..4}; do (occ memories:index &amp;); done'</code>
      <br />
      {{ t('memories', 'Force re-indexing of all files:') }}
      <br />
      <code>occ memories:index --force</code>
      <br />
      {{ t('memories', 'You can limit indexing by user and/or folder:') }}
      <br />
      <code>occ memories:index --user=admin --path=/Photos/</code>
      <br />
      {{ t('memories', 'Clear all existing index tables:') }}
      <br />
      <code>occ memories:index --clear</code>
    </div>
  </div>
</template>

<script lang="ts">
import { defineComponent } from 'vue';

import { translate as t } from '@services/l10n';
import { API } from '@services/API';

import AdminMixin from '../AdminMixin';

export default defineComponent({
  name: 'Indexing',
  title: t('memories', 'Media Indexing'),
  mixins: [AdminMixin],

  data: () => ({ API }),

  computed: {
    blacklistRegexValid(): boolean {
      console.log(this.config['memories.index.path.blacklist']);
      try {
        return !!new RegExp(this.config['memories.index.path.blacklist']);
      } catch {
        return false;
      }
    },
  },
});
</script>

<style scoped lang="scss">
.regex-field {
  :deep input {
    font-family: monospace;
  }
}
</style>
