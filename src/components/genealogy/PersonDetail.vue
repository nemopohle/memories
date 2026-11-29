<template>
  <aside class="person-detail" v-if="person">
    <div class="head">
      <h3>{{ person.name }}</h3>
      <NcButton type="tertiary" :aria-label="t('memories', 'Close')" @click="$emit('close')">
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
        <NcButton type="secondary" @click="showMedia">
          <template #icon><ImageIcon :size="18" /></template>
          {{ t('memories', 'Show media') }}
        </NcButton>
      </div>

      <div class="mapping unmapped" v-else>
        <div class="name">{{ t('memories', 'No photos assigned') }}</div>
        <NcButton v-if="tree && tree.writable" type="secondary" @click="$emit('assign', person)">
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
            <button type="button" class="relative" @click="$emit('focus', relative)">
              {{ relative.name }}
              <span class="life" v-if="lifeOf(relative)">{{ lifeOf(relative) }}</span>
            </button>
          </li>
        </ul>
      </div>
    </div>

    <div class="footer">
      <NcButton type="tertiary" @click="$emit('center', person)">
        {{ t('memories', 'Centre the tree here') }}
      </NcButton>
    </div>
  </aside>
</template>

<script lang="ts">
import { defineComponent, type PropType } from 'vue';

import NcButton from '@nextcloud/vue/dist/Components/NcButton.js';

import { translate as t } from '@services/l10n';
import * as dav from '@services/dav';

import type { IGenealogyFamily, IGenealogyPerson, ITree } from '@typings';

import CloseIcon from 'vue-material-design-icons/Close.vue';
import ImageIcon from 'vue-material-design-icons/Image.vue';
import AccountIcon from 'vue-material-design-icons/Account.vue';

export default defineComponent({
  name: 'PersonDetail',

  components: { NcButton, CloseIcon, AccountIcon, ImageIcon },

  props: {
    person: { type: Object as PropType<IGenealogyPerson | null>, default: null },
    tree: { type: Object as PropType<ITree | null>, default: null },
    /** Everybody currently in the graph, to resolve relations against */
    people: { type: Array as PropType<IGenealogyPerson[]>, default: () => [] },
    families: { type: Array as PropType<IGenealogyFamily[]>, default: () => [] },
  },

  emits: {
    close: () => true,
    center: (person: IGenealogyPerson) => true,
    focus: (person: IGenealogyPerson) => true,
    assign: (person: IGenealogyPerson) => true,
  },

  data: () => ({
    portraitFailed: false,
  }),

  computed: {
    byId(): Map<number, IGenealogyPerson> {
      return new Map(this.people.map((p) => [p.id, p]));
    },

    portrait(): string | null {
      const mapping = this.person?.mapping;
      return mapping ? dav.personPortraitUrl(mapping.backend, mapping.cluster_id) : null;
    },

    /**
     * Parents, partners, children and siblings of this person.
     *
     * Siblings are everybody who shares a family with them as a child, which
     * is why half siblings appear here without needing a rule of their own.
     */
    relations(): { label: string; people: IGenealogyPerson[] }[] {
      const person = this.person;
      if (!person) return [];

      const parents: number[] = [];
      const partners: number[] = [];
      const children: number[] = [];
      const siblings: number[] = [];

      for (const family of this.families) {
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
        [...new Set(ids)]
          .map((id) => this.byId.get(id))
          .filter((p): p is IGenealogyPerson => !!p);

      return [
        { label: t('memories', 'Parents'), people: resolve(parents) },
        { label: t('memories', 'Partners'), people: resolve(partners) },
        { label: t('memories', 'Siblings'), people: resolve(siblings) },
        { label: t('memories', 'Children'), people: resolve(children) },
      ].filter((group) => group.people.length > 0);
    },
  },

  watch: {
    person() {
      this.portraitFailed = false;
    },
  },

  methods: {
    t,

    /** Open the Memories page of the person this one is mapped to. */
    showMedia() {
      const mapping = this.person?.mapping;
      if (!mapping) return;

      this.$router.push(dav.personRouteFor(mapping.backend, mapping.cluster_id, mapping.cluster_name));
    },

    lifeOf(person: IGenealogyPerson): string {
      const birth = person.birth.y ?? '';
      const death = person.death.y ?? '';
      return birth || death ? `${birth} – ${death}` : '';
    },
  },
});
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

  .footer {
    margin-top: auto;
  }
}
</style>
