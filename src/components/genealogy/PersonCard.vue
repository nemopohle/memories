<template>
  <div
    class="person-card"
    :class="{
      'is-mapped': !!person.mapping,
      'is-inactive': !person.active,
      'is-hidden': !!person.hidden,
      'is-focused': focused,
      [`sex-${sexClass}`]: true,
    }"
    :style="style"
    role="button"
    tabindex="0"
    :aria-label="ariaLabel"
    @click="emit('click', person)"
    @keydown.enter="emit('click', person)"
    @keydown.space.prevent="emit('click', person)"
  >
    <div class="portrait">
      <img v-if="portrait && !portraitFailed" :src="portrait" :alt="person.name" @error="portraitFailed = true" />
      <AccountIcon v-else :size="26" />
    </div>

    <div class="text">
      <div class="name" :title="person.name">{{ displayName }}</div>
      <div class="life" v-if="life">{{ life }}</div>
      <div class="place" v-if="place" :title="person.birth.place">{{ place }}</div>
    </div>

    <div class="badges">
      <span class="badge photos" v-if="photoCount" :title="photosTitle">
        <ImageIcon :size="12" />
        {{ photoCount }}
      </span>
      <span class="badge inactive" v-if="!person.active" :title="inactiveTitle">
        {{ t('memories', 'not in file') }}
      </span>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue';

import { t } from '@services/l10n';
import * as dav from '@services/dav';

import type { IGenealogyPerson } from '@typings';

import AccountIcon from 'vue-material-design-icons/Account.vue';
import ImageIcon from 'vue-material-design-icons/Image.vue';

import { CARD_HEIGHT, CARD_WIDTH } from './layout';

defineOptions({
  name: 'PersonCard',
});

const props = withDefaults(
  defineProps<{
    person: IGenealogyPerson;
    /** Position in the layout; omitted when the card is used outside the graph */
    x?: number | null;
    y?: number | null;
    /** Number of photos of the mapped Memories person, if known */
    photoCount?: number;
    /** Highlighted as the person the view is centred on */
    focused?: boolean;
  }>(),
  {
    x: null,
    y: null,
    photoCount: 0,
    focused: false,
  },
);

const emit = defineEmits<{
  click: [person: IGenealogyPerson];
}>();

const portraitFailed = ref(false);

const style = computed((): Record<string, string> => {
  if (props.x === null || props.y === null) return {};

  return {
    position: 'absolute',
    left: `${props.x}px`,
    top: `${props.y}px`,
    width: `${CARD_WIDTH}px`,
    height: `${CARD_HEIGHT}px`,
  };
});

/**
 * The portrait comes from the mapped Memories person, cropped to their
 * face by the same endpoint the people views use. Without a mapping the
 * card shows a neutral icon; a person is drawn either way.
 */
const portrait = computed((): string | null => {
  const mapping = props.person.mapping;
  if (!mapping) return null;

  return dav.personPortraitUrl(mapping.backend, mapping.cluster_id);
});

const displayName = computed((): string => {
  return props.person.name || t('memories', 'Unknown');
});

const life = computed((): string => {
  const birth = props.person.birth.y?.toString() ?? '';
  const death = props.person.death.y?.toString() ?? '';

  if (!birth && !death) return '';
  if (birth && !death) return props.person.death.date ? `${birth} – ` : `* ${birth}`;
  if (!birth && death) return `† ${death}`;

  return `${birth} – ${death}`;
});

/** Only the first part of the place, so the card stays readable */
const place = computed((): string => {
  return (props.person.birth.place || '').split(',')[0].trim();
});

const sexClass = computed((): string => {
  return props.person.sex === 'M' ? 'm' : props.person.sex === 'F' ? 'f' : 'u';
});

const ariaLabel = computed((): string => {
  return [displayName.value, life.value].filter(Boolean).join(', ');
});

const photosTitle = computed((): string => {
  return t('memories', '{n} photos in Memories', { n: props.photoCount });
});

const inactiveTitle = computed((): string => {
  return t('memories', 'This person was not in the last imported GEDCOM file');
});

watch(
  () => props.person.mapping,
  () => {
    portraitFailed.value = false;
  },
);
</script>

<style lang="scss" scoped>
.person-card {
  // Also the containing block for the badges when the card is not laid out
  // by the graph and therefore has no inline position.
  position: relative;
  display: flex;
  align-items: center;
  gap: 8px;
  box-sizing: border-box;
  padding: 8px;
  border-radius: var(--border-radius-large, 12px);
  background-color: var(--color-main-background);
  border: 2px solid var(--color-border);
  cursor: pointer;
  overflow: hidden;
  transition:
    border-color 0.15s ease,
    box-shadow 0.15s ease;

  &:hover,
  &:focus-visible {
    border-color: var(--color-primary-element);
    box-shadow: 0 2px 10px var(--color-box-shadow);
    outline: none;
  }

  // The whole card is the click target, so the whole card shows the hand.
  // `cursor` is inherited, but a rule that names an element directly beats
  // inheritance, and the server stylesheet sets one on images among others.
  // Claiming it for every descendant keeps the pointer from disappearing
  // over the portrait and the text.
  * {
    cursor: inherit;
  }

  &.is-focused {
    border-color: var(--color-primary-element);
    box-shadow: 0 0 0 2px var(--color-primary-element-light);
  }

  &.is-inactive {
    opacity: 0.55;
    border-style: dashed;
  }

  // Only admins see hidden people, and only when they ask to
  &.is-hidden {
    opacity: 0.4;
    border-style: dotted;
  }

  // A quiet hint, not a statement about the person
  &.sex-m {
    border-left-width: 6px;
    border-left-color: var(--color-info, #4271a6);
  }
  &.sex-f {
    border-left-width: 6px;
    border-left-color: var(--color-warning, #a65c42);
  }

  .portrait {
    flex: 0 0 auto;
    width: 54px;
    height: 68px;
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

  .text {
    flex: 1 1 auto;
    min-width: 0;

    .name {
      font-weight: 600;
      font-size: 0.85em;
      line-height: 1.2;
      // Three lines: German given names run long, and "Wilhelmine Auguste
      // Friederike Knabe" is not a name you want to see cut in half.
      display: -webkit-box;
      -webkit-line-clamp: 3;
      -webkit-box-orient: vertical;
      overflow: hidden;
    }

    .life,
    .place {
      font-size: 0.8em;
      color: var(--color-text-maxcontrast);
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }
  }

  .badges {
    position: absolute;
    right: 6px;
    bottom: 4px;
    display: flex;
    gap: 4px;

    .badge {
      display: inline-flex;
      align-items: center;
      gap: 2px;
      font-size: 0.68em;
      line-height: 1;
      padding: 2px 5px;
      border-radius: 8px;
      background-color: var(--color-background-dark);
      color: var(--color-text-maxcontrast);
    }
  }
}
</style>
