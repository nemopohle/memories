<template>
  <div class="admin-section">
    <h2>{{ $options.title }}</h2>

    {{
      t(
        'memories',
        'Import family trees from GEDCOM exports and show them in their own view. A tree belongs to one archive folder, and only people who can open that folder can see it.',
      )
    }}

    <NcCheckboxRadioSwitch
      :checked.sync="config['memories.genealogy.enabled']"
      type="switch"
      @update:checked="update('memories.genealogy.enabled')"
      >{{ t('memories', 'Enable family trees') }}
    </NcCheckboxRadioSwitch>

    <template v-if="config['memories.genealogy.enabled']">
      {{
        t(
          'memories',
          'Users create and update trees themselves in the Family tree view. Nothing else has to be configured here.',
        )
      }}
      <br />
      <br />

      {{ t('memories', 'To inspect a GEDCOM file before importing it, or to compare two exports of the same tree:') }}
      <br />
      <code>occ memories:genealogy:inspect family.ged [older-export.ged]</code>
      <br />
      <br />

      {{ t('memories', 'Very large files are easier to import from the server:') }}
      <br />
      <code>occ memories:genealogy:import family.ged --tree=1 --dry-run</code>

      <NcNoteCard type="info">
        {{
          t(
            'memories',
            'Updating a tree never deletes people. Anyone missing from a new export is hidden and keeps the photos assigned to them, so nothing is lost if they turn up again.',
          )
        }}
      </NcNoteCard>
    </template>
  </div>
</template>

<script lang="ts">
import { defineComponent } from 'vue';

import { translate as t } from '@services/l10n';

import AdminMixin from '../AdminMixin';

export default defineComponent({
  name: 'Genealogy',
  title: t('memories', 'Family tree'),
  mixins: [AdminMixin],
});
</script>
