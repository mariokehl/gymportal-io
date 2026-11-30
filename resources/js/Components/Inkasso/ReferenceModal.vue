<template>
  <teleport to="body">
    <div
      class="fixed inset-0 bg-gray-500/75 flex items-center justify-center z-50 p-6"
      @click.self="$emit('close')"
    >
      <div class="bg-surface rounded-lg shadow-lg w-full max-w-lg">
        <div class="px-6 pt-6 pb-4 border-b border-line">
          <h2 class="text-lg font-semibold text-ink">Aktenzeichen bearbeiten</h2>
          <p class="text-sm text-ink-muted mt-1">Fälle mit demselben Aktenzeichen werden gruppiert.</p>
        </div>

        <div class="p-6">
          <label for="case-partner-reference" class="block text-sm font-medium text-ink-secondary mb-1.5">Aktenzeichen des Partners</label>
          <input
            id="case-partner-reference"
            v-model="form.partner_reference"
            type="text"
            maxlength="36"
            :aria-invalid="form.errors.partner_reference ? 'true' : undefined"
            class="field w-full px-3 py-2.5"
          >
          <p class="text-xs text-ink-muted mt-1.5">Vom Inkassopartner je Übergabe bereitgestellt</p>
          <p v-if="form.errors.partner_reference" class="mt-1 text-sm text-danger">
            {{ form.errors.partner_reference }}
          </p>
        </div>

        <div class="px-6 py-4 border-t border-line bg-surface-muted rounded-b-lg flex justify-end gap-2.5">
          <button type="button" class="px-4 py-2 bg-surface border border-line-strong text-ink-secondary rounded-lg text-sm font-medium hover:bg-surface-muted transition-colors" @click="$emit('close')">Abbrechen</button>
          <button type="button" :disabled="form.processing" class="px-4 py-2 bg-brand text-white rounded-lg text-sm font-medium hover:bg-brand-strong transition-colors disabled:opacity-50 disabled:cursor-not-allowed" @click="submit">
            Speichern
          </button>
        </div>
      </div>
    </div>
  </teleport>
</template>

<script setup>
import { useForm } from '@inertiajs/vue3'

const props = defineProps({
  collectionCase: { type: Object, required: true },
})

const emit = defineEmits(['close', 'done'])

const form = useForm({
  partner_reference: props.collectionCase.partner_reference ?? '',
})

const submit = () => {
  form.put(route('inkasso.cases.reference.update', props.collectionCase.id), {
    preserveScroll: true,
    onSuccess: () => emit('done'),
  })
}
</script>
