<template>
  <teleport to="body">
    <div
      class="fixed inset-0 bg-gray-500/75 flex items-center justify-center z-50 p-6 overflow-y-auto"
      @click.self="$emit('close')"
    >
      <div class="bg-surface rounded-lg shadow-lg w-full max-w-xl max-h-[90vh] flex flex-col">
        <div class="px-6 pt-6 pb-4 border-b border-line">
          <h2 class="text-lg font-semibold text-ink">Inkassofall stornieren</h2>
          <p class="text-sm text-ink-muted mt-1">
            Aktenzeichen {{ collectionCase.partner_reference || collectionCase.case_number }}
          </p>
        </div>

        <div class="p-6 overflow-y-auto space-y-4">
          <div class="bg-danger-subtle border border-danger-line rounded-lg px-4 py-3.5 text-danger-strong">
            <div class="font-semibold text-sm mb-1.5">Was passiert bei der Stornierung</div>
            <div class="space-y-1 text-sm">
              <div>· Das Inkasso wird vollständig gestoppt.</div>
              <div>· Die Forderungen werden zur erneuten Bearbeitung oder Übergabe freigegeben.</div>
              <div>· Bereits verbuchte Zahlungen bleiben im Mitgliederkonto erhalten.</div>
              <div>· Sie sind verpflichtet, den Inkassopartner über die Stornierung zu informieren.</div>
            </div>
          </div>

          <p class="text-sm text-ink-secondary">
            Wird eine Akte innerhalb von 14 Tagen nach Übergabe zurückgezogen, ohne bearbeitet worden
            zu sein, entfällt die Vergütungspflicht des Partners.
          </p>

          <div>
            <label for="cancel-case-comment" class="block text-sm font-medium text-ink-secondary mb-1.5">Kommentar zur Akte</label>
            <textarea
              id="cancel-case-comment"
              v-model="form.comment"
              rows="2"
              class="field w-full px-3 py-2.5 resize-y"
            />
          </div>
        </div>

        <div class="px-6 py-4 border-t border-line bg-surface-muted rounded-b-lg flex justify-end gap-2.5">
          <button type="button" class="px-4 py-2 bg-surface border border-line-strong text-ink-secondary rounded-lg text-sm font-medium hover:bg-surface-muted transition-colors" @click="$emit('close')">Abbrechen</button>
          <button type="button" :disabled="form.processing" class="px-4 py-2 bg-danger-solid text-white rounded-lg text-sm font-medium hover:bg-danger-solid-strong transition-colors disabled:opacity-50 disabled:cursor-not-allowed" @click="submit">
            {{ form.processing ? 'Storniert …' : 'Fall stornieren' }}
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

const form = useForm({ comment: '' })

const submit = () => {
  form.post(route('inkasso.cases.cancel', props.collectionCase.id), {
    preserveScroll: true,
    onSuccess: () => emit('done'),
  })
}
</script>
