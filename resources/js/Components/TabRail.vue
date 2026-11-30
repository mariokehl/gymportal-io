<template>
  <!-- Pill-style tab rail (consistent across all breakpoints). When `sticky`
       is enabled the rail sticks below the app header once the page is
       scrolled on mobile; on desktop it always stays in normal flow. -->
  <div
    class="relative"
    :class="sticky
      ? '-mx-4 px-4 py-2 sm:mx-0 sm:px-0 sm:py-1 sticky z-20 bg-fill border-b border-line lg:static lg:z-auto lg:bg-transparent lg:border-b-0'
      : 'py-1'"
    :style="sticky ? { top: 'var(--gp-header-height, 56px)' } : undefined"
  >
    <nav
      ref="rail"
      class="flex gap-2 overflow-x-auto gp-tab-rail"
      :class="{
        'gp-fade-start': canScrollStart && !canScrollEnd,
        'gp-fade-end': canScrollEnd && !canScrollStart,
        'gp-fade-both': canScrollStart && canScrollEnd,
      }"
      @scroll.passive="updateScrollState"
      @wheel="onWheel"
    >
      <button
        v-for="tab in normalizedTabs"
        :key="tab.id"
        :ref="el => setTabRef(tab.id, el)"
        type="button"
        @click="$emit('update:modelValue', tab.id)"
        :class="[
          modelValue === tab.id
            ? 'bg-brand text-white border-transparent'
            : 'bg-surface text-ink-secondary border-line shadow-sm hover:border-line-strong',
          'flex-none whitespace-nowrap flex items-center gap-1.5 px-4 py-2.5 rounded-full border text-sm font-medium transition-colors'
        ]"
      >
        <component :is="tab.icon" v-if="tab.icon" class="w-4 h-4" />
        {{ tab.name }}
        <!-- Per-tab badge; parents render badge content via a scoped slot and
             receive the active state so they can style it to match the rail. -->
        <slot name="badge" :tab="tab" :active="modelValue === tab.id" />
      </button>
    </nav>

    <!-- Scroll buttons for mouse users; touch devices swipe the rail. They
         only appear while there is more rail in that direction. -->
    <button
      v-if="canScrollStart"
      type="button"
      tabindex="-1"
      aria-hidden="true"
      class="hidden pointer-fine:flex absolute left-0 top-1/2 -translate-y-1/2 size-8 items-center justify-center rounded-full bg-surface border border-line shadow-sm text-ink-secondary hover:text-ink hover:border-line-strong transition-colors"
      @click="scrollByPage(-1)"
    >
      <ChevronLeft class="w-4 h-4" />
    </button>
    <button
      v-if="canScrollEnd"
      type="button"
      tabindex="-1"
      aria-hidden="true"
      class="hidden pointer-fine:flex absolute right-0 top-1/2 -translate-y-1/2 size-8 items-center justify-center rounded-full bg-surface border border-line shadow-sm text-ink-secondary hover:text-ink hover:border-line-strong transition-colors"
      @click="scrollByPage(1)"
    >
      <ChevronRight class="w-4 h-4" />
    </button>
  </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { ChevronLeft, ChevronRight } from '@lucide/vue'

const props = defineProps({
  // Currently active tab id (v-model).
  modelValue: {
    type: [String, Number],
    default: null,
  },
  // Tab definitions. Each tab accepts either `id`/`name` or `key`/`label`
  // so existing pages can pass their current shape unchanged.
  tabs: {
    type: Array,
    required: true,
  },
  // Enable the sticky-below-header behaviour used on the member detail page.
  sticky: {
    type: Boolean,
    default: false,
  },
})

defineEmits(['update:modelValue'])

// Normalize the two supported tab shapes into a single { id, name, icon, ... }
// form while keeping the original fields available for slot consumers.
const normalizedTabs = computed(() =>
  props.tabs.map(tab => ({
    ...tab,
    id: tab.id ?? tab.key,
    name: tab.name ?? tab.label,
    icon: tab.icon,
  }))
)

const rail = ref(null)
const tabRefs = new Map()
const canScrollStart = ref(false)
const canScrollEnd = ref(false)

const setTabRef = (id, el) => {
  if (el) {
    tabRefs.set(id, el)
  } else {
    tabRefs.delete(id)
  }
}

// Sub-pixel widths on zoomed displays leave a remainder of up to one pixel.
const EDGE_TOLERANCE = 1

const updateScrollState = () => {
  const el = rail.value
  if (!el) return

  canScrollStart.value = el.scrollLeft > EDGE_TOLERANCE
  canScrollEnd.value = el.scrollLeft + el.clientWidth < el.scrollWidth - EDGE_TOLERANCE
}

// A plain mouse wheel only reports vertical deltas, which a horizontal
// scroller ignores. Translate them, but hand the wheel back to the page once
// the rail reached its end in that direction.
const onWheel = (event) => {
  const el = rail.value
  if (!el || Math.abs(event.deltaY) <= Math.abs(event.deltaX)) return

  const before = el.scrollLeft
  el.scrollLeft += event.deltaY
  if (el.scrollLeft !== before) {
    event.preventDefault()
  }
}

const scrollByPage = (direction) => {
  const el = rail.value
  if (!el) return

  el.scrollBy({ left: direction * el.clientWidth * 0.8, behavior: 'smooth' })
}

// Keep the active tab visible, e.g. when a deep link (?tab=…) selects a tab
// beyond the visible part of the rail.
const revealActiveTab = (behavior = 'smooth') => {
  tabRefs.get(props.modelValue)?.scrollIntoView({ behavior, block: 'nearest', inline: 'nearest' })
}

watch(() => props.modelValue, () => nextTick(() => revealActiveTab()))
watch(normalizedTabs, () => nextTick(updateScrollState))

let resizeObserver = null

onMounted(() => {
  revealActiveTab('instant')
  updateScrollState()

  if (typeof ResizeObserver !== 'undefined') {
    resizeObserver = new ResizeObserver(updateScrollState)
    resizeObserver.observe(rail.value)
  }
})

onBeforeUnmount(() => resizeObserver?.disconnect())
</script>

<style scoped>
/* Hide the horizontal scrollbar on the tab rail */
.gp-tab-rail {
  scrollbar-width: none;
  -ms-overflow-style: none;
}
.gp-tab-rail::-webkit-scrollbar {
  display: none;
}

/* Fade the edge where more tabs are hidden, so the overflow is visible. */
.gp-fade-start {
  mask-image: linear-gradient(to right, transparent, #000 48px);
}
.gp-fade-end {
  mask-image: linear-gradient(to left, transparent, #000 48px);
}
.gp-fade-both {
  mask-image: linear-gradient(to right, transparent, #000 48px, #000 calc(100% - 48px), transparent);
}
</style>
