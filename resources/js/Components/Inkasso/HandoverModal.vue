<template>
  <teleport to="body">
    <div
      class="fixed inset-0 bg-gray-500/75 flex items-center justify-center z-50 p-6 overflow-y-auto"
      @click.self="$emit('close')"
    >
      <div class="bg-surface rounded-lg shadow-lg w-full max-w-2xl max-h-[90vh] flex flex-col">
        <div class="px-6 pt-6 pb-4 border-b border-line">
          <h2 class="text-lg font-semibold text-ink">Zum Inkasso übergeben</h2>
          <p class="text-sm text-ink-muted mt-1">
            {{ member.first_name }} {{ member.last_name }} · {{ member.member_number }}
          </p>
        </div>

        <div class="p-6 overflow-y-auto space-y-5">
          <div>
            <div class="text-sm font-medium text-ink-secondary mb-2.5">Mahngebühr bei Übergabe</div>
            <div class="flex flex-col gap-2.5">
              <RadioCard
                :selected="feeMode === 'level'"
                :title="`Gebühr aus Mahnstufe 3 (${formatCurrency(levelThreeFee)})`"
                description="Aus den Einstellungen dieser Organisation"
                @select="feeMode = 'level'"
              />
              <RadioCard
                :selected="feeMode === 'none'"
                title="Keine Mahngebühr"
                description="Nur Hauptforderung und Übergabepauschale"
                @select="feeMode = 'none'"
              />
            </div>
          </div>

          <div class="bg-warning-subtle border border-warning-line rounded-lg px-4 py-3.5 text-warning-strong">
            <div class="font-semibold text-sm mb-1.5">Diese Aktion wirkt sofort</div>
            <div class="space-y-1 text-sm">
              <div>· Mitglied erhält Mahnstufe 4 (Inkasso) und eine Zugangssperre.</div>
              <div>· Die Mahnstufe kann während des Inkassos nicht verändert werden.</div>
              <div>· Die Übergabepauschale erhebt DIAGONAL direkt beim Mitglied.</div>
            </div>
          </div>

          <p v-if="form.errors.inkasso" class="text-sm text-danger">{{ form.errors.inkasso }}</p>
        </div>

        <div class="px-6 py-4 border-t border-line bg-surface-muted rounded-b-lg flex justify-end gap-2.5">
          <button type="button" class="px-4 py-2 bg-surface border border-line-strong text-ink-secondary rounded-lg text-sm font-medium hover:bg-surface-muted transition-colors" @click="$emit('close')">Abbrechen</button>
          <button type="button" :disabled="form.processing" class="px-4 py-2 bg-brand text-white rounded-lg text-sm font-medium hover:bg-brand-strong transition-colors disabled:opacity-50 disabled:cursor-not-allowed" @click="submit">
            {{ form.processing ? 'Wird übergeben …' : 'Übergeben' }}
          </button>
        </div>
      </div>
    </div>
  </teleport>
</template>

<script setup>
import { computed, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import RadioCard from '@/Components/Inkasso/RadioCard.vue'
import { formatCurrency } from '@/utils/formatters'

const props = defineProps({
  member: { type: Object, required: true },
  settings: { type: Object, default: () => ({}) },
})

const emit = defineEmits(['close', 'done'])

const feeMode = ref('level')

const levelThreeFee = computed(() => {
  const level = (props.settings.levels ?? []).find(entry => Number(entry.level) === 3)

  return Number(level?.fee ?? 0)
})

const form = useForm({ dunning_fee: null })

const submit = () => {
  form.dunning_fee = feeMode.value === 'level' ? levelThreeFee.value : 0
  form.post(route('members.inkasso.handover', props.member.id), {
    preserveScroll: true,
    onSuccess: () => emit('done'),
  })
}
</script>
