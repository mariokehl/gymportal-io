<template>
  <div
    :class="selected ? 'border-brand bg-brand-subtle' : 'border-line bg-surface hover:border-brand-line'"
    class="flex gap-3 px-4 py-3.5 border rounded-lg cursor-pointer transition-colors"
    @click="$emit('select')"
  >
    <span
      :class="selected ? 'border-brand' : 'border-line-strong'"
      class="w-[18px] h-[18px] rounded-full border-2 flex-none mt-0.5 flex items-center justify-center"
    >
      <span v-if="selected" class="w-2 h-2 rounded-full bg-brand" />
    </span>
    <div>
      <div class="text-sm font-semibold text-ink">{{ title }}</div>
      <div class="text-sm text-ink-muted mt-0.5">{{ description }}</div>
    </div>
  </div>
</template>

<script setup>
defineProps({
  selected: { type: Boolean, default: false },
  title: { type: String, required: true },
  description: { type: String, default: '' },
})

defineEmits(['select'])
</script>
