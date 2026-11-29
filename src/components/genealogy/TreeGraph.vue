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
        <path v-for="(link, index) of view.children" :key="`k${index}`" class="edge child" :d="link.path" />
      </svg>

      <PersonCard
        v-for="node of view.nodes"
        :key="node.id"
        :person="node.person"
        :x="node.x"
        :y="node.y"
        :focused="node.id === focusId"
        @click="emit('select', $event)"
      />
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

import { CARD_HEIGHT, CARD_WIDTH, layout, type Layout } from './layout';

const MIN_SCALE = 0.15;
const MAX_SCALE = 2.5;

defineOptions({
  name: 'TreeGraph',
});

const props = withDefaults(
  defineProps<{
    people: IGenealogyPerson[];
    families: IGenealogyFamily[];
    /** Person the view is centred on and highlighted */
    focusId?: number;
    /**
     * Person the drawing is built around.
     *
     * Deliberately separate from the selection: the anchor decides the shape
     * of the whole tree, so it may only change when the data does. If it
     * followed every click, opening somebody would rearrange the tree under
     * the reader's eyes.
     */
    rootId?: number;
  }>(),
  {
    focusId: 0,
    rootId: 0,
  },
);

const emit = defineEmits<{
  select: [person: IGenealogyPerson];
}>();

const viewport = useTemplateRef<HTMLElement>('viewport');

const scale = ref(1);
const offsetX = ref(0);
const offsetY = ref(0);

/** Pointers currently down, for drag and pinch */
const pointers = new Map<number, { x: number; y: number }>();
let dragFrom: { x: number; y: number; offsetX: number; offsetY: number } | null = null;
let pinchFrom: { distance: number; scale: number } | null = null;

/**
 * The geometry of the tree.
 *
 * This is a plain computed value: whenever the people or the families
 * change, the layout is recomputed and Vue re-renders. There is no
 * separate lifecycle to keep in sync.
 */
const view = computed((): Layout => {
  return layout(props.people, props.families, props.rootId || null);
});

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

watch(
  () => props.focusId,
  (id: number) => {
    if (id) centerOn(id);
  },
);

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

  if (props.focusId) centerOn(props.focusId);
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
  if ((event.target as HTMLElement)?.closest?.('.person-card, .controls')) return;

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

    &.couple {
      stroke: var(--color-primary-element);
      stroke-width: 3;

      &.divorced {
        stroke-dasharray: 6 4;
      }
    }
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
