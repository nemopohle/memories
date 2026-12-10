<template>
  <div class="tree-graph" ref="viewport" @wheel.prevent="onWheel" @pointerdown="onPointerDown">
    <div class="canvas" :style="canvasStyle">
      <svg class="edges" :width="view.width" :height="view.height" aria-hidden="true">
        <path
          v-for="(link, index) of view.couples"
          :key="`c${index}`"
          class="edge couple"
          :class="{ divorced: link.divorced }"
          :d="`M ${link.x1} ${link.y} L ${link.x2} ${link.y}`"
        />
        <!-- A halo under each family's lines, so a crossing reads as one line passing over another -->
        <g v-for="(link, index) of view.children" :key="`k${index}`">
          <path class="edge halo" :d="link.path" />
          <path class="edge child" :d="link.path" />
        </g>
      </svg>

      <div
        v-for="label of view.labels"
        :key="label.key"
        class="group-label"
        :style="{ left: `${label.x}px`, top: `${label.y}px` }"
      >
        {{ labelText(label) }}
      </div>

      <PersonCard
        v-for="node of view.nodes"
        :key="node.id"
        :person="node.person"
        :x="node.x"
        :y="node.y"
        :focused="node.id === focusId"
        :class="{ 'is-center': node.id === centerOf }"
        @click="emit('select', $event)"
      />

      <button
        v-for="item of view.expanders"
        :key="`e${item.id}${item.dir}`"
        type="button"
        class="expander"
        :class="item.dir"
        :style="{ left: `${item.x}px`, top: `${item.y}px` }"
        :title="expanderTitle(item)"
        :aria-label="expanderTitle(item)"
        @click.stop="onExpander(item)"
      >
        <ChevronUpIcon v-if="item.dir === 'up'" :size="18" />
        <ChevronDownIcon v-else :size="18" />
      </button>

      <button
        v-for="badge of view.badges"
        :key="`b${badge.id}`"
        type="button"
        class="partner-badge"
        :style="{ left: `${badge.x}px`, top: `${badge.y}px` }"
        :title="badgeTitle(badge)"
        :aria-label="badgeTitle(badge)"
        @click.stop="onBadge(badge)"
      >
        <AccountMultipleIcon :size="14" />
        +{{ badge.count }}
      </button>
    </div>

    <div class="controls">
      <NcButton
        variant="tertiary"
        :aria-label="t('memories', 'Zoom in')"
        :title="t('memories', 'Zoom in')"
        @click="zoomBy(1.25)"
      >
        <template #icon><PlusIcon :size="20" /></template>
      </NcButton>
      <NcButton
        variant="tertiary"
        :aria-label="t('memories', 'Zoom out')"
        :title="t('memories', 'Zoom out')"
        @click="zoomBy(0.8)"
      >
        <template #icon><MinusIcon :size="20" /></template>
      </NcButton>
      <NcButton
        variant="tertiary"
        :aria-label="t('memories', 'Fit to screen')"
        :title="t('memories', 'Fit to screen')"
        @click="fit()"
      >
        <template #icon><FitIcon :size="20" /></template>
      </NcButton>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue';

import NcButton from '@nextcloud/vue/components/NcButton';

import PersonCard from './PersonCard.vue';

import { t } from '@services/l10n';

import type { IGenealogyFamily, IGenealogyPerson } from '@typings';

import PlusIcon from 'vue-material-design-icons/MagnifyPlusOutline.vue';
import MinusIcon from 'vue-material-design-icons/MagnifyMinusOutline.vue';
import FitIcon from 'vue-material-design-icons/FitToPageOutline.vue';

import ChevronUpIcon from 'vue-material-design-icons/ChevronUp.vue';
import ChevronDownIcon from 'vue-material-design-icons/ChevronDown.vue';
import AccountMultipleIcon from 'vue-material-design-icons/AccountMultiple.vue';

import {
  CARD_HEIGHT,
  CARD_WIDTH,
  defaultFocus,
  layout,
  type Expander,
  type GroupLabel,
  type Layout,
  type PartnerBadge,
} from './layout';

const MIN_SCALE = 0.15;
const MAX_SCALE = 2.5;

defineOptions({
  name: 'TreeGraph',
});

const props = withDefaults(
  defineProps<{
    people: IGenealogyPerson[];
    families: IGenealogyFamily[];
    /** Person selected and highlighted */
    focusId?: number;
    /**
     * Person the drawing is built around: their ancestors above, siblings
     * beside and children below. 0 picks the home person of the tree.
     */
    centerId?: number;
  }>(),
  {
    focusId: 0,
    centerId: 0,
  },
);

const emit = defineEmits<{
  select: [person: IGenealogyPerson];
  /** The reader asked to move the middle of the tree to a person */
  center: [person: IGenealogyPerson];
}>();

const viewport = useTemplateRef<HTMLElement>('viewport');

const scale = ref(1);
const offsetX = ref(0);
const offsetY = ref(0);

/** Pointers currently down, for drag and pinch */
const pointers = new Map<number, { x: number; y: number }>();
let dragFrom: { x: number; y: number; offsetX: number; offsetY: number } | null = null;
let pinchFrom: { distance: number; scale: number } | null = null;

/** Branches the reader opened, and partners they switched to. */
const expandedUp = ref(new Set<number>());
const expandedDown = ref(new Set<number>());
const partnerFamily = ref(new Map<number, number>());

/** The person actually in the middle, after falling back to the default. */
const centerOf = computed((): number => {
  if (props.centerId && props.people.some((p) => p.id === props.centerId)) return props.centerId;
  return defaultFocus(props.people, props.families) ?? 0;
});

/**
 * The geometry of the tree.
 *
 * A plain computed value: whenever the people, the person in the middle or
 * what the reader opened changes, the layout is recomputed.
 */
const view = computed((): Layout => {
  return layout(props.people, props.families, centerOf.value || null, {
    expandedUp: expandedUp.value,
    expandedDown: expandedDown.value,
    partnerFamily: partnerFamily.value,
  });
});

const nameOf = (id: number) => props.people.find((p) => p.id === id)?.name ?? '';

function labelText(label: GroupLabel): string {
  const name = label.name;

  switch (label.kind) {
    case 'ancestors':
      if (label.level === 1) return t('memories', 'Parents of {name}', { name });
      if (label.level === 2) return t('memories', 'Grandparents of {name}', { name });
      if (label.level === 3) return t('memories', 'Great-grandparents of {name}', { name });
      return t('memories', 'Ancestors of {name}', { name });
    case 'siblings':
      return t('memories', 'Siblings of {name}', { name });
    case 'half-siblings':
      return t('memories', 'Half siblings of {name}', { name });
    case 'children':
      return t('memories', 'Children of {name}', { name });
    case 'children-with':
      return t('memories', 'Children of {name} with {partner}', { name, partner: label.partner ?? '' });
    case 'nephews':
      return t('memories', 'Nieces and nephews of {name}', { name });
  }
}

function expanderTitle(item: Expander): string {
  const name = nameOf(item.id);
  if (!item.inPlace) return t('memories', 'Show the family of {name}', { name });
  return item.dir === 'up'
    ? t('memories', 'Show the parents of {name}', { name })
    : t('memories', 'Show the children of {name}', { name });
}

function badgeTitle(badge: PartnerBadge): string {
  const name = nameOf(badge.id);
  return badge.inPlace
    ? t('memories', 'Show another partner of {name}', { name })
    : t('memories', 'Show the family of {name}', { name });
}

function moveTo(id: number) {
  const person = props.people.find((p) => p.id === id);
  if (person) emit('center', person);
}

function onExpander(item: Expander) {
  if (!item.inPlace) return moveTo(item.id);

  const set = item.dir === 'up' ? expandedUp : expandedDown;
  set.value = new Set([...set.value, item.id]);
}

/** Show the next partner of a person, in file order. */
function onBadge(badge: PartnerBadge) {
  if (!badge.inPlace) return moveTo(badge.id);

  const families = props.families.filter(
    (f) =>
      f.spouses.includes(badge.id) && f.spouses.some((s) => s !== badge.id && props.people.some((p) => p.id === s)),
  );
  if (families.length < 2) return;

  const current = partnerFamily.value.get(badge.id) ?? families[0].id;
  const index = families.findIndex((f) => f.id === current);
  const next = families[(index + 1) % families.length];

  partnerFamily.value = new Map([...partnerFamily.value, [badge.id, next.id]]);
}

const canvasStyle = computed((): Record<string, string> => {
  return {
    transform: `translate(${offsetX.value}px, ${offsetY.value}px) scale(${scale.value})`,
    width: `${view.value.width}px`,
    height: `${view.value.height}px`,
  };
});

watch(
  () => props.people,
  () => {
    nextTick(() => fit());
  },
);

// A new person in the middle starts from the default view around them,
// and the view moves to them without changing the zoom.
watch(centerOf, () => {
  expandedUp.value = new Set();
  expandedDown.value = new Set();
  partnerFamily.value = new Map();
  nextTick(() => centerOn(centerOf.value));
});

onMounted(() => {
  nextTick(() => fit());
  window.addEventListener('resize', fit);
});

onBeforeUnmount(() => {
  window.removeEventListener('resize', fit);
  releasePointers();
});

/** Scale and centre the tree so all of it is visible. */
function fit() {
  const el = viewport.value;
  if (!el || !view.value.width || !view.value.height) return;

  const padding = 40;
  const width = el.clientWidth - padding * 2;
  const height = el.clientHeight - padding * 2;
  if (width <= 0 || height <= 0) return;

  scale.value = Math.min(
    MAX_SCALE,
    Math.max(MIN_SCALE, Math.min(width / view.value.width, height / view.value.height, 1)),
  );

  offsetX.value = (el.clientWidth - view.value.width * scale.value) / 2;
  offsetY.value = padding;

  // The whole tree rarely fits at a readable size; keep the person in the
  // middle in view
  if (scale.value < 0.6) {
    scale.value = Math.min(1, Math.max(0.6, scale.value));
    centerOn(centerOf.value);
  }
}

/** Put one person in the middle of the viewport. */
function centerOn(id: number) {
  const el = viewport.value;
  const node = view.value.byId.get(id);
  if (!el || !node) return;

  offsetX.value = el.clientWidth / 2 - (node.x + CARD_WIDTH / 2) * scale.value;
  offsetY.value = el.clientHeight / 2 - (node.y + CARD_HEIGHT / 2) * scale.value;
}

/** Zoom around the middle of the viewport. */
function zoomBy(factor: number) {
  const el = viewport.value;
  if (!el) return;

  zoomAt(factor, el.clientWidth / 2, el.clientHeight / 2);
}

/**
 * Zoom around a point of the viewport, keeping what is under it in place.
 */
function zoomAt(factor: number, px: number, py: number) {
  const next = Math.min(MAX_SCALE, Math.max(MIN_SCALE, scale.value * factor));
  const applied = next / scale.value;

  offsetX.value = px - (px - offsetX.value) * applied;
  offsetY.value = py - (py - offsetY.value) * applied;
  scale.value = next;
}

function onWheel(event: WheelEvent) {
  const el = viewport.value;
  if (!el) return;

  const rect = el.getBoundingClientRect();

  // A trackpad two finger scroll pans; ctrl or a mouse wheel zooms, which
  // is what both kinds of input device expect.
  if (event.ctrlKey || event.deltaMode !== 0 || Math.abs(event.deltaX) < 1) {
    const factor = Math.exp(-event.deltaY * 0.0015);
    zoomAt(factor, event.clientX - rect.left, event.clientY - rect.top);
    return;
  }

  offsetX.value -= event.deltaX;
  offsetY.value -= event.deltaY;
}

function onPointerDown(event: PointerEvent) {
  // A click on a card must still reach the card
  if ((event.target as HTMLElement)?.closest?.('.person-card, .controls, .expander, .partner-badge')) return;

  const el = viewport.value;
  if (!el) return;

  el.setPointerCapture(event.pointerId);
  pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });

  if (pointers.size === 1) {
    dragFrom = {
      x: event.clientX,
      y: event.clientY,
      offsetX: offsetX.value,
      offsetY: offsetY.value,
    };
  } else if (pointers.size === 2) {
    dragFrom = null;
    pinchFrom = { distance: pointerDistance(), scale: scale.value };
  }

  el.addEventListener('pointermove', onPointerMove);
  el.addEventListener('pointerup', onPointerUp);
  el.addEventListener('pointercancel', onPointerUp);
}

function onPointerMove(event: PointerEvent) {
  if (!pointers.has(event.pointerId)) return;

  pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });

  if (pinchFrom && pointers.size >= 2) {
    const distance = pointerDistance();
    const el = viewport.value;
    if (distance > 0 && el) {
      const rect = el.getBoundingClientRect();
      const centre = pointerCentre();

      const target = Math.min(MAX_SCALE, Math.max(MIN_SCALE, (pinchFrom.scale * distance) / pinchFrom.distance));

      zoomAt(target / scale.value, centre.x - rect.left, centre.y - rect.top);
    }
    return;
  }

  if (dragFrom) {
    offsetX.value = dragFrom.offsetX + (event.clientX - dragFrom.x);
    offsetY.value = dragFrom.offsetY + (event.clientY - dragFrom.y);
  }
}

function onPointerUp(event: PointerEvent) {
  pointers.delete(event.pointerId);

  if (pointers.size < 2) pinchFrom = null;
  if (pointers.size === 0) {
    dragFrom = null;
    releasePointers();
  }
}

function releasePointers() {
  const el = viewport.value;
  if (!el) return;

  el.removeEventListener('pointermove', onPointerMove);
  el.removeEventListener('pointerup', onPointerUp);
  el.removeEventListener('pointercancel', onPointerUp);
  pointers.clear();
}

function pointerDistance(): number {
  const [a, b] = [...pointers.values()];
  if (!a || !b) return 0;

  return Math.hypot(a.x - b.x, a.y - b.y);
}

function pointerCentre(): { x: number; y: number } {
  const points = [...pointers.values()];
  const sum = points.reduce((acc, p) => ({ x: acc.x + p.x, y: acc.y + p.y }), { x: 0, y: 0 });

  return { x: sum.x / points.length, y: sum.y / points.length };
}
</script>

<style lang="scss" scoped>
.tree-graph {
  position: relative;
  width: 100%;
  height: 100%;
  overflow: hidden;
  touch-action: none;
  cursor: grab;
  background-color: var(--color-background-dark);

  &:active {
    cursor: grabbing;
  }

  .canvas {
    position: absolute;
    top: 0;
    left: 0;
    transform-origin: 0 0;
    will-change: transform;
  }

  .edges {
    position: absolute;
    top: 0;
    left: 0;
    overflow: visible;
    pointer-events: none;
  }

  .edge {
    fill: none;
    stroke: var(--color-border-dark);
    stroke-width: 2;
    stroke-linejoin: round;

    &.halo {
      stroke: var(--color-background-dark);
      stroke-width: 8;
    }

    &.couple {
      stroke: var(--color-primary-element);
      stroke-width: 3;

      &.divorced {
        stroke-dasharray: 6 4;
      }
    }
  }

  .group-label {
    position: absolute;
    transform: translate(-50%, -50%);
    padding: 1px 8px;
    border-radius: 10px;
    white-space: nowrap;
    font-size: 12px;
    font-weight: 600;
    color: var(--color-text-maxcontrast);
    background-color: var(--color-background-dark);
    pointer-events: none;
  }

  .expander,
  .partner-badge {
    position: absolute;
    z-index: 2;
    display: flex;
    align-items: center;
    justify-content: center;
    border: 1px solid var(--color-border-dark);
    background-color: var(--color-main-background);
    color: var(--color-main-text);
    cursor: pointer;
    box-shadow: 0 1px 3px var(--color-box-shadow);

    &:hover {
      background-color: var(--color-background-hover);
    }
  }

  .expander {
    width: 24px;
    height: 24px;
    min-height: 0;
    padding: 0;
    margin: 0;
    border-radius: 50%;
    transform: translate(-50%, -50%);
  }

  .partner-badge {
    gap: 2px;
    height: 22px;
    min-height: 0;
    padding: 0 6px;
    margin: 0;
    border-radius: 11px;
    font-size: 11px;
    font-weight: 600;
    transform: translate(-50%, -50%);
  }

  :deep(.person-card.is-center) {
    outline: 3px solid var(--color-primary-element);
    outline-offset: 2px;
  }

  .controls {
    position: absolute;
    right: 12px;
    bottom: 12px;
    display: flex;
    flex-direction: column;
    gap: 4px;
    padding: 4px;
    border-radius: var(--border-radius-large, 12px);
    background-color: var(--color-main-background);
    box-shadow: 0 1px 6px var(--color-box-shadow);
  }
}
</style>
