<template>
  <teleport to="body">
    <div
      class="fixed inset-0 bg-gray-500/75 flex items-center justify-center z-50 p-6 overflow-y-auto"
      @click.self="$emit('close')"
    >
      <div class="bg-surface rounded-lg shadow-lg w-full max-w-xl max-h-[90vh] flex flex-col">
        <div class="px-6 pt-6 pb-4 border-b border-line">
          <h2 class="text-lg font-semibold text-ink">Inkasso abgeschlossen</h2>
          <p class="text-sm text-ink-muted mt-1">Der Fall wird dauerhaft geschlossen.</p>
        </div>

        <div class="p-6 overflow-y-auto space-y-4">
          <p class="text-sm text-ink-secondary">
            Wählen Sie diese Option, wenn der Inkassopartner die Bemühungen beendet hat – unabhängig davon,
            ob sie erfolgreich waren.
          </p>

          <div>
            <label for="close-case-comment" class="block text-sm font-medium text-ink-secondary mb-1.5">Kommentar zur Akte</label>
            <textarea
              id="close-case-comment"
              v-model="form.comment"
              rows="3"
              placeholder="z. B. Rückmeldung des Partners, Vereinbarung, Restbetrag"
              class="field w-full px-3 py-2.5 resize-y"
            />
          </div>

          <div class="bg-warning-subtle border border-warning-line rounded-lg px-4 py-3.5 text-warning-strong">
            <div class="font-semibold text-sm mb-1.5">Restforderungen</div>
            <div class="space-y-1 text-sm">
              <div v-if="writeOff">
                · Einstellung „Immer ausbuchen“: verbleibende offene Beträge werden ausgebucht.
              </div>
              <div v-else>
                · Einstellung „Nach Entscheidung des Inkassopartners“: Ausbuchung nur bei entsprechender Rückmeldung.
              </div>
              <div>· Diese Aktion kann nicht rückgängig gemacht werden.</div>
            </div>
          </div>
        </div>

        <div class="px-6 py-4 border-t border-line bg-surface-muted rounded-b-lg flex justify-end gap-2.5">
          <button type="button" class="px-4 py-2 bg-surface border border-line-strong text-ink-secondary rounded-lg text-sm font-medium hover:bg-surface-muted transition-colors" @click="$emit('close')">Abbrechen</button>
          <button type="button" :disabled="form.processing" class="px-4 py-2 bg-brand text-white rounded-lg text-sm font-medium hover:bg-brand-strong transition-colors disabled:opacity-50 disabled:cursor-not-allowed" @click="submit">
            {{ form.processing ? 'Schließt …' : 'Fall abschließen' }}
          </button>
        </div>
      </div>
    </div>
  </teleport>
</template>

<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'

const props = defineProps({
  collectionCase: { type: Object, required: true },
  settings: { type: Object, default: () => ({}) },
})

const emit = defineEmits(['close', 'done'])

const form = useForm({ comment: '' })

const writeOff = computed(() =>
  (props.settings.residual_handling ?? 'always_write_off') === 'always_write_off'
)

const submit = () => {
  form.post(route('inkasso.cases.close', props.collectionCase.id), {
    preserveScroll: true,
    onSuccess: () => emit('done'),
  })
}
</script>
