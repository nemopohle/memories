<template>
  <aside class="person-detail" v-if="person">
    <div class="head">
      <h3>{{ person.name }}</h3>
      <NcButton variant="tertiary" :aria-label="t('memories', 'Close')" @click="emit('close')">
        <template #icon><CloseIcon :size="20" /></template>
      </NcButton>
    </div>

    <div class="portrait-row">
      <div class="portrait">
        <img v-if="portrait && !portraitFailed" :src="portrait" :alt="person.name" @error="portraitFailed = true" />
        <AccountIcon v-else :size="40" />
      </div>

      <div class="mapping" v-if="person.mapping">
        <div class="name">{{ person.mapping.cluster_name }}</div>
        <NcButton variant="secondary" @click="showMedia">
          <template #icon><ImageIcon :size="18" /></template>
          {{ t('memories', 'Show media') }}
        </NcButton>
        <NcButton variant="tertiary" @click="emit('portrait', person)">
          <template #icon><PortraitIcon :size="18" /></template>
          {{ t('memories', 'Change portrait') }}
        </NcButton>
      </div>

      <div class="mapping unmapped" v-else>
        <div class="name">{{ t('memories', 'No photos assigned') }}</div>
        <NcButton v-if="tree && tree.writable" variant="secondary" @click="emit('assign', person)">
          {{ t('memories', 'Assign a person') }}
        </NcButton>
      </div>
    </div>

    <dl class="facts">
      <template v-if="person.birth.date || person.birth.place">
        <dt>{{ t('memories', 'Born') }}</dt>
        <dd>{{ [person.birth.date, person.birth.place].filter(Boolean).join(', ') }}</dd>
      </template>

      <template v-if="person.death.date || person.death.place">
        <dt>{{ t('memories', 'Died') }}</dt>
        <dd>{{ [person.death.date, person.death.place].filter(Boolean).join(', ') }}</dd>
      </template>

      <template v-if="person.data.occupation">
        <dt>{{ t('memories', 'Occupation') }}</dt>
        <dd>{{ person.data.occupation }}</dd>
      </template>

      <template v-if="person.data.aka && person.data.aka.length">
        <dt>{{ t('memories', 'Also known as') }}</dt>
        <dd>{{ person.data.aka.join(', ') }}</dd>
      </template>

      <template v-if="person.data.residences && person.data.residences.length">
        <dt>{{ t('memories', 'Lived in') }}</dt>
        <dd>
          <div v-for="(residence, index) of person.data.residences" :key="index">
            {{ [residence.date, residence.place].filter(Boolean).join(' · ') }}
          </div>
        </dd>
      </template>
    </dl>

    <p class="note" v-if="person.data.note">{{ person.data.note }}</p>

    <div class="relations" v-if="relations.length">
      <h4>{{ t('memories', 'Family') }}</h4>
      <div v-for="group of relations" :key="group.label" class="group">
        <div class="label">{{ group.label }}</div>
        <ul>
          <li v-for="relative of group.people" :key="relative.id">
            <button type="button" class="relative" @click="emit('focus', relative)">
              {{ relative.name }}
              <span class="life" v-if="lifeOf(relative)">{{ lifeOf(relative) }}</span>
            </button>
          </li>
        </ul>
      </div>
    </div>

    <div class="hiding" v-if="canHide">
      <p class="note" v-if="person.hidden && !person.hidden_anchor">
        {{ t('memories', 'Hidden because a relative was hidden with their branch.') }}
      </p>
      <NcButton v-if="person.hidden_anchor" variant="secondary" @click="emit('hide', person, false)">
        <template #icon><EyeIcon :size="18" /></template>
        {{ t('memories', 'Show again') }}
      </NcButton>
      <NcButton v-else-if="!person.hidden" variant="secondary" @click="emit('hide', person, true)">
        <template #icon><EyeOffIcon :size="18" /></template>
        {{ t('memories', 'Hide with partners and ancestors') }}
      </NcButton>
    </div>

    <div class="footer">
      <NcButton variant="tertiary" @click="emit('center', person)">
        {{ t('memories', 'Centre the tree here') }}
      </NcButton>
    </div>
  </aside>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';

import NcButton from '@nextcloud/vue/components/NcButton';

import { t } from '@services/l10n';
import * as dav from '@services/dav';

import type { IGenealogyFamily, IGenealogyPerson, ITree } from '@typings';

import CloseIcon from 'vue-material-design-icons/Close.vue';
import ImageIcon from 'vue-material-design-icons/Image.vue';
import AccountIcon from 'vue-material-design-icons/Account.vue';
import EyeIcon from 'vue-material-design-icons/Eye.vue';
import EyeOffIcon from 'vue-material-design-icons/EyeOff.vue';
import PortraitIcon from 'vue-material-design-icons/AccountBoxOutline.vue';

defineOptions({
  name: 'PersonDetail',
});

const props = withDefaults(
  defineProps<{
    person?: IGenealogyPerson | null;
    tree?: ITree | null;
    /** Everybody currently in the graph, to resolve relations against */
    people?: IGenealogyPerson[];
    families?: IGenealogyFamily[];
    /** The user may hide branches (Nextcloud admins) */
    canHide?: boolean;
  }>(),
  {
    person: null,
    tree: null,
    people: () => [],
    families: () => [],
    canHide: false,
  },
);

const emit = defineEmits<{
  close: [];
  center: [person: IGenealogyPerson];
  focus: [person: IGenealogyPerson];
  assign: [person: IGenealogyPerson];
  hide: [person: IGenealogyPerson, hidden: boolean];
  portrait: [person: IGenealogyPerson];
}>();

const router = useRouter();

const portraitFailed = ref(false);

const byId = computed((): Map<number, IGenealogyPerson> => {
  return new Map(props.people.map((p) => [p.id, p]));
});

const portrait = computed((): string | null => {
  const mapping = props.person?.mapping;
  return mapping ? dav.personPortraitUrl(mapping.backend, mapping.cluster_id) : null;
});

/**
 * Parents, partners, children and siblings of this person.
 *
 * Siblings are everybody who shares a family with them as a child, which
 * is why half siblings appear here without needing a rule of their own.
 */
const relations = computed((): { label: string; people: IGenealogyPerson[] }[] => {
  const person = props.person;
  if (!person) return [];

  const parents: number[] = [];
  const partners: number[] = [];
  const children: number[] = [];
  const siblings: number[] = [];

  for (const family of props.families) {
    if (family.children.includes(person.id)) {
      parents.push(...family.spouses);
      siblings.push(...family.children.filter((id) => id !== person.id));
    }

    if (family.spouses.includes(person.id)) {
      partners.push(...family.spouses.filter((id) => id !== person.id));
      children.push(...family.children);
    }
  }

  const resolve = (ids: number[]) =>
    [...new Set(ids)].map((id) => byId.value.get(id)).filter((p): p is IGenealogyPerson => !!p);

  return [
    { label: t('memories', 'Parents'), people: resolve(parents) },
    { label: t('memories', 'Partners'), people: resolve(partners) },
    { label: t('memories', 'Siblings'), people: resolve(siblings) },
    { label: t('memories', 'Children'), people: resolve(children) },
  ].filter((group) => group.people.length > 0);
});

watch(
  () => props.person,
  () => {
    portraitFailed.value = false;
  },
);

/** Open the Memories page of the person this one is mapped to. */
function showMedia() {
  const mapping = props.person?.mapping;
  if (!mapping) return;

  router.push(dav.personRouteFor(mapping.backend, mapping.cluster_id, mapping.cluster_name));
}

function lifeOf(person: IGenealogyPerson): string {
  const birth = person.birth.y ?? '';
  const death = person.death.y ?? '';
  return birth || death ? `${birth} – ${death}` : '';
}
</script>

<style lang="scss" scoped>
.person-detail {
  display: flex;
  flex-direction: column;
  gap: 12px;
  height: 100%;
  overflow-y: auto;
  padding: 14px;
  border-left: 1px solid var(--color-border);
  background-color: var(--color-main-background);

  .head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 8px;

    h3 {
      margin: 0;
      font-size: 1.15em;
      line-height: 1.3;
    }
  }

  .portrait-row {
    display: flex;
    align-items: center;
    gap: 12px;

    .portrait {
      width: 76px;
      height: 96px;
      flex: 0 0 auto;
      border-radius: var(--border-radius, 8px);
      background-color: var(--color-background-dark);
      display: flex;
      align-items: center;
      justify-content: center;
      color: var(--color-text-maxcontrast);
      overflow: hidden;

      img {
        width: 100%;
        height: 100%;
        object-fit: cover;
      }
    }

    .mapping {
      min-width: 0;
      display: flex;
      flex-direction: column;
      align-items: flex-start;
      gap: 2px;

      .name {
        font-weight: 500;
        margin-bottom: 4px;
      }

      &.unmapped .name {
        color: var(--color-text-maxcontrast);
        font-style: italic;
      }

      .link {
        color: var(--color-primary-element);
        text-decoration: underline;
      }
    }
  }

  .facts {
    display: grid;
    grid-template-columns: auto 1fr;
    gap: 3px 12px;
    margin: 0;
    font-size: 0.92em;

    dt {
      color: var(--color-text-maxcontrast);
      white-space: nowrap;
    }

    dd {
      margin: 0;
    }
  }

  .note {
    margin: 0;
    font-size: 0.9em;
    white-space: pre-wrap;
    color: var(--color-text-maxcontrast);
  }

  .relations {
    h4 {
      margin: 0 0 6px 0;
      font-size: 1em;
    }

    .group {
      margin-bottom: 8px;

      .label {
        font-size: 0.8em;
        color: var(--color-text-maxcontrast);
      }

      ul {
        list-style: none;
        margin: 0;
        padding: 0;
      }

      .relative {
        border: none;
        background: transparent;
        padding: 2px 0;
        cursor: pointer;
        text-align: left;
        color: var(--color-main-text);

        &:hover {
          text-decoration: underline;
        }

        .life {
          margin-left: 6px;
          color: var(--color-text-maxcontrast);
          font-size: 0.9em;
        }
      }
    }
  }

  .hiding {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 6px;
  }

  .footer {
    margin-top: auto;
  }
}
</style>
