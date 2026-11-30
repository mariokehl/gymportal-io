<template>
  <span
    :class="classes"
    class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-semibold whitespace-nowrap"
  >
    {{ label }}
  </span>
</template>

<script setup>
import { computed } from 'vue'

const props = defineProps({
  label: { type: String, required: true },
  // Colour name as delivered by the backend status accessors.
  color: { type: String, default: 'gray' },
})

// Tailwind needs the full class names in the source, so they are listed
// explicitly instead of being interpolated. Mirrors utils/memberStatus.js:
// status roles where one exists, orange stays a (dark-remapped) category hue.
const TONES = {
  green: 'bg-success-soft text-success',
  gray: 'bg-fill text-ink-secondary',
  yellow: 'bg-warning-soft text-warning',
  orange: 'bg-orange-100 text-orange-700',
  red: 'bg-danger-soft text-danger',
  indigo: 'bg-info-soft text-info',
  dark: 'bg-inverse text-white',
}

const classes = computed(() => TONES[props.color] ?? TONES.gray)
</script>
