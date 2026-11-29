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
        @click="$emit('select', $event)"
      />
    </div>

    <div class="controls">
      <NcButton
        type="tertiary"
        :aria-label="t('memories', 'Zoom in')"
        :title="t('memories', 'Zoom in')"
        @click="zoomBy(1.25)"
      >
        <template #icon><PlusIcon :size="20" /></template>
      </NcButton>
      <NcButton
        type="tertiary"
        :aria-label="t('memories', 'Zoom out')"
        :title="t('memories', 'Zoom out')"
        @click="zoomBy(0.8)"
      >
        <template #icon><MinusIcon :size="20" /></template>
      </NcButton>
      <NcButton
        type="tertiary"
        :aria-label="t('memories', 'Fit to screen')"
        :title="t('memories', 'Fit to screen')"
        @click="fit()"
      >
        <template #icon><FitIcon :size="20" /></template>
      </NcButton>
    </div>
  </div>
</template>

<script lang="ts">
import { defineComponent, type PropType } from 'vue';

import NcButton from '@nextcloud/vue/dist/Components/NcButton.js';

import PersonCard from './PersonCard.vue';

import { translate as t } from '@services/l10n';

import type { IGenealogyFamily, IGenealogyPerson } from '@typings';

import PlusIcon from 'vue-material-design-icons/MagnifyPlusOutline.vue';
import MinusIcon from 'vue-material-design-icons/MagnifyMinusOutline.vue';
import FitIcon from 'vue-material-design-icons/FitToPageOutline.vue';

import { CARD_HEIGHT, CARD_WIDTH, layout, type Layout } from './layout';

const MIN_SCALE = 0.15;
const MAX_SCALE = 2.5;

export default defineComponent({
  name: 'TreeGraph',

  components: { NcButton, PersonCard, PlusIcon, MinusIcon, FitIcon },

  props: {
    people: {
      type: Array as PropType<IGenealogyPerson[]>,
      required: true,
    },
    families: {
      type: Array as PropType<IGenealogyFamily[]>,
      required: true,
    },
    /** Person the view is centred on and highlighted */
    focusId: { type: Number, default: 0 },
    /**
     * Person the drawing is built around.
     *
     * Deliberately separate from the selection: the anchor decides the shape
     * of the whole tree, so it may only change when the data does. If it
     * followed every click, opening somebody would rearrange the tree under
     * the reader's eyes.
     */
    rootId: { type: Number, default: 0 },
  },

  emits: {
    select: (person: IGenealogyPerson) => true,
  },

  data: () => ({
    scale: 1,
    offsetX: 0,
    offsetY: 0,

    /** Pointers currently down, for drag and pinch */
    pointers: new Map<number, { x: number; y: number }>(),
    dragFrom: null as { x: number; y: number; offsetX: number; offsetY: number } | null,
    pinchFrom: null as { distance: number; scale: number } | null,
  }),

  computed: {
    /**
     * The geometry of the tree.
     *
     * This is a plain computed value: whenever the people or the families
     * change, the layout is recomputed and Vue re-renders. There is no
     * separate lifecycle to keep in sync.
     */
    view(): Layout {
      return layout(this.people, this.families, this.rootId || null);
    },

    canvasStyle(): Record<string, string> {
      return {
        transform: `translate(${this.offsetX}px, ${this.offsetY}px) scale(${this.scale})`,
        width: `${this.view.width}px`,
        height: `${this.view.height}px`,
      };
    },
  },

  watch: {
    people() {
      this.$nextTick(() => this.fit());
    },

    focusId(id: number) {
      if (id) this.centerOn(id);
    },
  },

  mounted() {
    this.$nextTick(() => this.fit());
    window.addEventListener('resize', this.fit);
  },

  beforeDestroy() {
    window.removeEventListener('resize', this.fit);
    this.releasePointers();
  },

  methods: {
    t,

    /** Scale and centre the tree so all of it is visible. */
    fit() {
      const viewport = this.$refs.viewport as HTMLElement | undefined;
      if (!viewport || !this.view.width || !this.view.height) return;

      const padding = 40;
      const width = viewport.clientWidth - padding * 2;
      const height = viewport.clientHeight - padding * 2;
      if (width <= 0 || height <= 0) return;

      this.scale = Math.min(
        MAX_SCALE,
        Math.max(MIN_SCALE, Math.min(width / this.view.width, height / this.view.height, 1)),
      );

      this.offsetX = (viewport.clientWidth - this.view.width * this.scale) / 2;
      this.offsetY = padding;

      if (this.focusId) this.centerOn(this.focusId);
    },

    /** Put one person in the middle of the viewport. */
    centerOn(id: number) {
      const viewport = this.$refs.viewport as HTMLElement | undefined;
      const node = this.view.byId.get(id);
      if (!viewport || !node) return;

      this.offsetX = viewport.clientWidth / 2 - (node.x + CARD_WIDTH / 2) * this.scale;
      this.offsetY = viewport.clientHeight / 2 - (node.y + CARD_HEIGHT / 2) * this.scale;
    },

    /** Zoom around the middle of the viewport. */
    zoomBy(factor: number) {
      const viewport = this.$refs.viewport as HTMLElement | undefined;
      if (!viewport) return;

      this.zoomAt(factor, viewport.clientWidth / 2, viewport.clientHeight / 2);
    },

    /**
     * Zoom around a point of the viewport, keeping what is under it in place.
     */
    zoomAt(factor: number, px: number, py: number) {
      const next = Math.min(MAX_SCALE, Math.max(MIN_SCALE, this.scale * factor));
      const applied = next / this.scale;

      this.offsetX = px - (px - this.offsetX) * applied;
      this.offsetY = py - (py - this.offsetY) * applied;
      this.scale = next;
    },

    onWheel(event: WheelEvent) {
      const viewport = this.$refs.viewport as HTMLElement | undefined;
      if (!viewport) return;

      const rect = viewport.getBoundingClientRect();

      // A trackpad two finger scroll pans; ctrl or a mouse wheel zooms, which
      // is what both kinds of input device expect.
      if (event.ctrlKey || event.deltaMode !== 0 || Math.abs(event.deltaX) < 1) {
        const factor = Math.exp(-event.deltaY * 0.0015);
        this.zoomAt(factor, event.clientX - rect.left, event.clientY - rect.top);
        return;
      }

      this.offsetX -= event.deltaX;
      this.offsetY -= event.deltaY;
    },

    onPointerDown(event: PointerEvent) {
      // A click on a card must still reach the card
      if ((event.target as HTMLElement)?.closest?.('.person-card, .controls')) return;

      const viewport = this.$refs.viewport as HTMLElement;
      viewport.setPointerCapture(event.pointerId);
      this.pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });

      if (this.pointers.size === 1) {
        this.dragFrom = {
          x: event.clientX,
          y: event.clientY,
          offsetX: this.offsetX,
          offsetY: this.offsetY,
        };
      } else if (this.pointers.size === 2) {
        this.dragFrom = null;
        this.pinchFrom = { distance: this.pointerDistance(), scale: this.scale };
      }

      viewport.addEventListener('pointermove', this.onPointerMove);
      viewport.addEventListener('pointerup', this.onPointerUp);
      viewport.addEventListener('pointercancel', this.onPointerUp);
    },

    onPointerMove(event: PointerEvent) {
      if (!this.pointers.has(event.pointerId)) return;

      this.pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });

      if (this.pinchFrom && this.pointers.size >= 2) {
        const distance = this.pointerDistance();
        if (distance > 0) {
          const viewport = this.$refs.viewport as HTMLElement;
          const rect = viewport.getBoundingClientRect();
          const centre = this.pointerCentre();

          const target = Math.min(
            MAX_SCALE,
            Math.max(MIN_SCALE, (this.pinchFrom.scale * distance) / this.pinchFrom.distance),
          );

          this.zoomAt(target / this.scale, centre.x - rect.left, centre.y - rect.top);
        }
        return;
      }

      if (this.dragFrom) {
        this.offsetX = this.dragFrom.offsetX + (event.clientX - this.dragFrom.x);
        this.offsetY = this.dragFrom.offsetY + (event.clientY - this.dragFrom.y);
      }
    },

    onPointerUp(event: PointerEvent) {
      this.pointers.delete(event.pointerId);

      if (this.pointers.size < 2) this.pinchFrom = null;
      if (this.pointers.size === 0) {
        this.dragFrom = null;
        this.releasePointers();
      }
    },

    releasePointers() {
      const viewport = this.$refs.viewport as HTMLElement | undefined;
      if (!viewport) return;

      viewport.removeEventListener('pointermove', this.onPointerMove);
      viewport.removeEventListener('pointerup', this.onPointerUp);
      viewport.removeEventListener('pointercancel', this.onPointerUp);
      this.pointers.clear();
    },

    pointerDistance(): number {
      const [a, b] = [...this.pointers.values()];
      if (!a || !b) return 0;

      return Math.hypot(a.x - b.x, a.y - b.y);
    },

    pointerCentre(): { x: number; y: number } {
      const points = [...this.pointers.values()];
      const sum = points.reduce((acc, p) => ({ x: acc.x + p.x, y: acc.y + p.y }), { x: 0, y: 0 });

      return { x: sum.x / points.length, y: sum.y / points.length };
    },
  },
});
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
