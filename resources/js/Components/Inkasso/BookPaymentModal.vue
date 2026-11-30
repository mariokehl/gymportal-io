<template>
  <teleport to="body">
    <div
      class="fixed inset-0 bg-gray-500/75 flex items-center justify-center z-50 p-6 overflow-y-auto"
      @click.self="$emit('close')"
    >
      <div class="bg-surface rounded-lg shadow-lg w-full max-w-3xl max-h-[90vh] flex flex-col">
        <div class="px-6 pt-6 pb-4 border-b border-line">
          <h2 class="text-lg font-semibold text-ink">Akte aktualisieren · Eine neue Zahlung buchen</h2>
          <p class="text-sm text-ink-muted mt-1">
            Aktenzeichen {{ collectionCase.partner_reference || collectionCase.case_number }}
          </p>
        </div>

        <div class="p-6 overflow-y-auto space-y-5">
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label for="book-payment-amount" class="block text-sm font-medium text-ink-secondary mb-1.5">Zahlungsbetrag *</label>
              <input
                id="book-payment-amount"
                v-model="amount"
                type="number"
                step="0.01"
                min="0"
                :aria-invalid="form.errors.amount ? 'true' : undefined"
                class="field w-full px-3 py-2.5"
              >
              <p class="text-xs text-ink-muted mt-1.5">Betrag laut Meldung des Partners</p>
            </div>
            <div>
              <label for="book-payment-date" class="block text-sm font-medium text-ink-secondary mb-1.5">Buchungsdatum *</label>
              <input id="book-payment-date" v-model="bookedAt" type="date" class="field w-full px-3 py-2.5">
            </div>
          </div>

          <div class="space-y-2.5">
            <div class="text-sm font-medium text-ink-secondary">Verteilungsmethode</div>
            <RadioCard
              :selected="mode === 'auto'"
              title="Automatische Verteilung"
              description="Verteilung von der ältesten zur neuesten Forderung"
              @select="mode = 'auto'"
            />
            <RadioCard
              :selected="mode === 'manual'"
              title="Manuelle Verteilung"
              description="Beträge je Forderung selbst festlegen"
              @select="switchToManual"
            />
          </div>

          <!-- Allocation table -->
          <div class="border border-line rounded-lg overflow-hidden">
            <div class="grid grid-cols-[1fr_110px_120px] gap-3 px-3.5 py-2.5 bg-surface-muted text-xs font-medium uppercase tracking-wider text-ink-muted">
              <span>Forderung</span>
              <span class="text-right">Offen</span>
              <span class="text-right">Zahlung</span>
            </div>
            <div
              v-for="claim in openClaims"
              :key="claim.id"
              class="grid grid-cols-[1fr_110px_120px] gap-3 px-3.5 py-3 border-t border-line-subtle items-center"
            >
              <div>
                <div class="text-sm text-ink">{{ claim.description }}</div>
                <div class="text-xs text-ink-muted">fällig {{ formatDate(claim.due_date) }}</div>
              </div>
              <div class="text-right text-sm text-ink-muted tabular-nums">{{ formatCurrency(claim.open_amount) }}</div>
              <div class="text-right">
                <span
                  v-if="mode === 'auto'"
                  :class="autoAllocation[claim.id] ? 'text-success' : 'text-ink-muted'"
                  class="text-sm font-semibold tabular-nums"
                >
                  {{ formatCurrency(autoAllocation[claim.id] || 0) }}
                </span>
                <input
                  v-else
                  v-model="manualAllocation[claim.id]"
                  type="number"
                  step="0.01"
                  min="0"
                  placeholder="0,00"
                  :aria-label="`Zahlung für ${claim.description}`"
                  class="field w-full px-2.5 py-1.5 text-right"
                >
              </div>
            </div>
            <div
              :class="matches ? 'bg-success-soft text-success-strong' : 'bg-surface-muted text-ink-secondary'"
              class="grid grid-cols-[1fr_110px_120px] gap-3 px-3.5 py-3 border-t border-line text-sm font-semibold"
            >
              <span>{{ matches ? 'Verteilung stimmt mit dem Zahlungsbetrag überein' : 'Summe der Verteilung' }}</span>
              <span />
              <span class="text-right tabular-nums">{{ formatCurrency(allocationSum) }}</span>
            </div>
          </div>

          <div class="flex gap-2.5 items-center cursor-pointer" @click="closeCase = !closeCase">
            <span
              :class="closeCase ? 'bg-brand border-brand text-white' : 'bg-surface border-line-strong'"
              class="w-[18px] h-[18px] rounded border flex items-center justify-center flex-none"
            >
              <Check v-if="closeCase" class="w-3 h-3" />
            </span>
            <span class="text-sm text-ink-secondary">
              Inkassofall mit dieser Zahlung schließen (setzt die Mahnstufe zurück)
            </span>
          </div>

          <p v-if="form.errors.amount" class="text-sm text-danger">{{ form.errors.amount }}</p>
        </div>

        <div class="px-6 py-4 border-t border-line bg-surface-muted rounded-b-lg flex justify-end gap-2.5 items-center">
          <span class="mr-auto text-xs" :class="matches ? 'text-success' : 'text-ink-muted'">
            <template v-if="targetAmount > 0 && !matches">
              Differenz: {{ formatCurrency(targetAmount - allocationSum) }}
            </template>
            <template v-else-if="targetAmount <= 0">Zahlungsbetrag erfassen</template>
          </span>
          <button type="button" class="px-4 py-2 bg-surface border border-line-strong text-ink-secondary rounded-lg text-sm font-medium hover:bg-surface-muted transition-colors" @click="$emit('close')">Abbrechen</button>
          <button
            type="button"
            :disabled="!matches || form.processing"
            class="px-4 py-2 bg-brand text-white rounded-lg text-sm font-medium hover:bg-brand-strong transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
            @click="submit"
          >
            {{ form.processing ? 'Bucht …' : 'Zahlung buchen' }}
          </button>
        </div>
      </div>
    </div>
  </teleport>
</template>

<script setup>
import { computed, reactive, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { Check } from '@lucide/vue'
import RadioCard from '@/Components/Inkasso/RadioCard.vue'
import { formatCurrency, formatDate, todayInDisplayTimezone } from '@/utils/formatters'

const props = defineProps({
  collectionCase: { type: Object, required: true },
})

const emit = defineEmits(['close', 'done'])

const EPSILON = 0.005

const amount = ref('')
const bookedAt = ref(todayInDisplayTimezone())
const mode = ref('auto')
const closeCase = ref(false)
const manualAllocation = reactive({})

const form = useForm({
  amount: 0,
  booked_at: '',
  allocation_mode: 'auto',
  allocation: {},
  close_case: false,
})

const round = value => Math.round(value * 100) / 100

// Claims that still carry an open amount, oldest first.
const openClaims = computed(() =>
  [...(props.collectionCase.claims ?? [])]
    .filter(claim => !claim.written_off && Number(claim.open_amount) > EPSILON)
    .sort((a, b) => String(a.due_date ?? '').localeCompare(String(b.due_date ?? '')))
)

const targetAmount = computed(() => round(Number(amount.value) || 0))

// Mirrors the server side allocator: fill the oldest claim first.
const autoAllocation = computed(() => {
  let remaining = targetAmount.value
  const result = {}

  for (const claim of openClaims.value) {
    if (remaining <= EPSILON) break

    const take = round(Math.min(remaining, Number(claim.open_amount)))

    if (take > 0) {
      result[claim.id] = take
      remaining = round(remaining - take)
    }
  }

  return result
})

const currentAllocation = computed(() => {
  if (mode.value === 'auto') return autoAllocation.value

  return Object.fromEntries(
    Object.entries(manualAllocation)
      .map(([claimId, value]) => [claimId, round(Number(value) || 0)])
      .filter(([, value]) => value > 0)
  )
})

const allocationSum = computed(() =>
  round(Object.values(currentAllocation.value).reduce((total, value) => total + value, 0))
)

const matches = computed(() =>
  targetAmount.value > 0 && Math.abs(allocationSum.value - targetAmount.value) < EPSILON
)

const switchToManual = () => {
  mode.value = 'manual'
  Object.keys(manualAllocation).forEach(key => delete manualAllocation[key])
}

const submit = () => {
  form.amount = targetAmount.value
  form.booked_at = bookedAt.value
  form.allocation_mode = mode.value
  form.allocation = currentAllocation.value
  form.close_case = closeCase.value

  form.post(route('inkasso.cases.payments.store', props.collectionCase.id), {
    preserveScroll: true,
    onSuccess: () => emit('done'),
  })
}
</script>
