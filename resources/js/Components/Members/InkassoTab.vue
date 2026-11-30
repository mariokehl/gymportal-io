<template>
  <div class="space-y-5">
    <div v-if="loading" class="bg-surface rounded-lg shadow-sm p-12 text-center text-ink-muted text-sm">
      Inkassodaten werden geladen …
    </div>

    <template v-else>
      <!-- Dunning notices can only be sent by email -->
      <div v-if="!emailDeliverable && !activeCase" class="flex gap-3 p-4 rounded-lg bg-warning-subtle border border-warning-line text-warning-strong">
        <AlertTriangle class="w-5 h-5 flex-none text-warning" />
        <div class="text-sm">
          <div class="font-semibold">Mahnungen nicht zustellbar</div>
          <div>
            Für dieses Mitglied ist keine gültige E-Mail-Adresse hinterlegt. Fällige Mahnstufen werden deshalb nicht erreicht
            und es werden keine Mahngebühren gebucht. Mahnen Sie postalisch oder tragen Sie eine E-Mail-Adresse nach.
          </div>
        </div>
      </div>

      <!-- Dunning levels -->
      <div class="bg-surface rounded-lg shadow-sm p-6">
        <div class="flex items-center justify-between mb-4">
          <div class="text-lg font-semibold text-ink">Mahnstufe</div>
          <div class="text-sm text-ink-muted">
            {{ activeCase
              ? 'Stufe 4 erreicht · Änderung während des Inkassos gesperrt'
              : `Aktuelle Stufe: ${currentLevel}` }}
          </div>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
          <div
            v-for="level in levelCards"
            :key="level.number"
            :class="[
              level.current ? 'bg-brand-subtle border-brand' : level.done ? 'bg-surface border-line' : 'bg-surface-muted border-line',
            ]"
            class="rounded-lg px-4 py-3.5 border"
          >
            <div class="flex items-center gap-2">
              <span
                :class="level.current
                  ? 'bg-brand text-white'
                  : level.done ? 'bg-success-soft text-success-strong' : 'bg-fill-strong text-ink-muted'"
                class="w-[22px] h-[22px] rounded-full flex items-center justify-center text-xs font-semibold"
              >
                {{ level.number }}
              </span>
              <span
                :class="level.current ? 'text-brand-ink-strong' : level.done ? 'text-ink' : 'text-ink-muted'"
                class="text-sm font-semibold"
              >
                {{ level.name }}
              </span>
            </div>
            <div class="text-xs text-ink-muted mt-2">{{ level.meta }}</div>
            <div class="text-xs text-ink-muted mt-0.5">{{ level.date }}</div>
          </div>
        </div>
      </div>

      <!-- No case yet -->
      <div v-if="!activeCase" class="bg-surface rounded-lg shadow-sm p-6">
        <div class="flex flex-wrap items-center justify-between gap-4">
          <div>
            <div class="text-lg font-semibold text-ink">Kein aktiver Inkassofall</div>
            <div class="text-sm text-ink-muted mt-0.5">
              <template v-if="!settings.active">
                Es ist kein Inkassopartner aktiv. Aktivieren Sie ihn in den
                <Link :href="route('settings.index', { tab: 'inkasso' })" class="font-medium text-brand-ink underline underline-offset-2 hover:text-brand-ink-strong">Einstellungen</Link>.
              </template>
              <template v-else>
                Das Mitglied kann bei offenen Forderungen an den Inkassopartner übergeben werden.
              </template>
            </div>
          </div>
          <button
            type="button"
            :disabled="!settings.active"
            class="px-4 py-2.5 bg-brand text-white rounded-lg text-sm font-medium hover:bg-brand-strong transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
            @click="showHandover = true"
          >
            Zum Inkasso übergeben
          </button>
        </div>
      </div>

      <!-- Active case -->
      <template v-else>
        <div
          class="flex gap-3 px-4 py-3.5 rounded-lg bg-info-subtle border border-info-line text-info-strong"
        >
          <Info class="w-5 h-5 flex-none text-info" />
          <div class="text-sm">
            <div class="font-semibold">Mitglied befindet sich im Inkasso</div>
            <div>
              Die Mahnstufe kann nicht verändert werden. Zahlungen, die direkt im Studio erfolgen,
              können hier nicht verbucht werden – informieren Sie den Inkassopartner darüber.
            </div>
          </div>
        </div>

        <div class="bg-surface rounded-lg shadow-sm p-6 space-y-5">
          <div class="flex flex-wrap items-start justify-between gap-5">
            <div>
              <div class="flex flex-wrap items-center gap-2.5">
                <span class="text-lg font-semibold text-ink">
                  Aktenzeichen {{ activeCase.partner_reference || '—' }}
                </span>
                <button
                  type="button"
                  class="text-xs text-brand-ink font-semibold hover:text-brand-ink-strong"
                  @click="openReference"
                >
                  bearbeiten
                </button>
                <StatusPill :label="activeCase.status_text" :color="activeCase.status_color" />
              </div>
              <div class="text-sm text-ink-muted mt-1">
                Fall {{ activeCase.case_number }} · übergeben am {{ formatDate(activeCase.handed_over_at) }}
                <template v-if="activeCase.run"> mit Lauf
                  <Link
                    :href="route('finances.inkasso.show', activeCase.collection_run_id)"
                    class="text-brand-ink font-semibold hover:text-brand-ink-strong"
                  >{{ activeCase.run.run_number }}</Link>
                </template>
              </div>
            </div>
            <div class="flex flex-wrap gap-2.5 justify-end">
              <button type="button" class="px-4 py-2.5 bg-brand text-white rounded-lg text-sm font-medium hover:bg-brand-strong transition-colors disabled:opacity-50 disabled:cursor-not-allowed" @click="showPayment = true">Akte aktualisieren</button>
              <button type="button" class="px-4 py-2.5 bg-surface border border-line-strong text-ink-secondary rounded-lg text-sm font-medium hover:bg-surface-muted transition-colors" @click="showClose = true">Fall abschließen</button>
              <button type="button" class="px-4 py-2.5 bg-surface border border-danger-line text-danger rounded-lg text-sm font-medium hover:bg-danger-subtle transition-colors" @click="showCancel = true">Fall stornieren</button>
            </div>
          </div>

          <!-- Totals -->
          <div class="grid grid-cols-2 lg:grid-cols-5 gap-px bg-line border border-line rounded-lg overflow-hidden">
            <div class="bg-surface-muted p-4">
              <div class="text-xs uppercase tracking-wider text-ink-muted">Hauptforderung</div>
              <div class="text-lg font-bold text-ink tabular-nums mt-1">{{ formatCurrency(activeCase.principal_amount) }}</div>
            </div>
            <div class="bg-surface-muted p-4">
              <div class="text-xs uppercase tracking-wider text-ink-muted">Mahngebühren</div>
              <div class="text-lg font-bold text-ink tabular-nums mt-1">{{ formatCurrency(activeCase.dunning_amount) }}</div>
            </div>
            <div class="bg-surface-muted p-4">
              <div class="text-xs uppercase tracking-wider text-ink-muted">Inkassokosten</div>
              <div class="text-lg font-bold text-ink tabular-nums mt-1">{{ formatCurrency(activeCase.flat_amount) }}</div>
            </div>
            <div class="bg-surface-muted p-4">
              <div class="text-xs uppercase tracking-wider text-ink-muted">Gezahlt</div>
              <div class="text-lg font-bold text-success tabular-nums mt-1">{{ formatCurrency(activeCase.paid_amount) }}</div>
            </div>
            <div class="bg-surface p-4">
              <div class="text-xs uppercase tracking-wider text-ink-muted">Offen</div>
              <div class="text-lg font-bold text-danger tabular-nums mt-1">{{ formatCurrency(activeCase.open_amount) }}</div>
            </div>
          </div>

          <!-- Claims -->
          <div>
            <div class="text-sm font-semibold text-ink mb-2.5">Forderungen im Fall</div>
            <div class="overflow-x-auto">
              <table class="w-full border border-line rounded-lg overflow-hidden">
                <thead class="bg-surface-muted">
                  <tr>
                    <th class="text-left px-4 py-2.5 text-xs font-medium uppercase tracking-wider text-ink-muted">Beschreibung</th>
                    <th class="text-left px-3 py-2.5 text-xs font-medium uppercase tracking-wider text-ink-muted">Fällig</th>
                    <th class="text-right px-3 py-2.5 text-xs font-medium uppercase tracking-wider text-ink-muted">Betrag</th>
                    <th class="text-right px-3 py-2.5 text-xs font-medium uppercase tracking-wider text-ink-muted">Gezahlt</th>
                    <th class="text-right px-3 py-2.5 text-xs font-medium uppercase tracking-wider text-ink-muted">Offen</th>
                    <th class="text-left px-4 py-2.5 text-xs font-medium uppercase tracking-wider text-ink-muted">Status</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="claim in activeCase.claims" :key="claim.id" class="border-t border-line-subtle">
                    <td class="px-4 py-3 text-sm text-ink">{{ claim.description }}</td>
                    <td class="px-3 py-3 text-sm text-ink-muted">{{ formatDate(claim.due_date) }}</td>
                    <td class="px-3 py-3 text-sm text-ink-secondary text-right">{{ formatCurrency(claim.amount) }}</td>
                    <td class="px-3 py-3 text-sm text-success text-right">
                      {{ Number(claim.paid_amount) > 0 ? formatCurrency(claim.paid_amount) : '–' }}
                    </td>
                    <td class="px-3 py-3 text-sm font-semibold text-ink text-right">{{ formatCurrency(claim.open_amount) }}</td>
                    <td class="px-4 py-3">
                      <StatusPill :label="claim.status_text" :color="claim.status_color" />
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>

          <!-- Payments -->
          <div v-if="activeCase.payments?.length">
            <div class="text-sm font-semibold text-ink mb-2.5">Zahlungen im Fall</div>
            <div class="overflow-x-auto">
              <table class="w-full border border-line rounded-lg overflow-hidden">
                <thead class="bg-surface-muted">
                  <tr>
                    <th class="text-left px-4 py-2.5 text-xs font-medium uppercase tracking-wider text-ink-muted">Buchungsdatum</th>
                    <th class="text-right px-3 py-2.5 text-xs font-medium uppercase tracking-wider text-ink-muted">Betrag</th>
                    <th class="text-left px-3 py-2.5 text-xs font-medium uppercase tracking-wider text-ink-muted">Verteilung</th>
                    <th class="text-left px-4 py-2.5 text-xs font-medium uppercase tracking-wider text-ink-muted">Quelle</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="payment in activeCase.payments" :key="payment.id" class="border-t border-line-subtle">
                    <td class="px-4 py-3 text-sm text-ink">{{ formatDate(payment.booked_at) }}</td>
                    <td class="px-3 py-3 text-sm font-semibold text-ink text-right">{{ formatCurrency(payment.amount) }}</td>
                    <td class="px-3 py-3 text-sm text-ink-muted">{{ payment.allocation_mode_text }}</td>
                    <td class="px-4 py-3 text-sm text-ink-muted">{{ payment.source }}</td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </template>

      <!-- Closed cases -->
      <div v-if="closedCases.length" class="bg-surface rounded-lg shadow-sm p-6">
        <div class="text-lg font-semibold text-ink mb-3.5">Abgeschlossene Fälle</div>
        <div class="space-y-3">
          <div
            v-for="entry in closedCases"
            :key="entry.id"
            class="border border-line rounded-lg px-4 py-4 flex flex-wrap items-center justify-between gap-5"
          >
            <div>
              <div class="flex items-center gap-2.5">
                <span class="text-sm font-semibold text-ink">
                  Aktenzeichen {{ entry.partner_reference || '—' }}
                </span>
                <StatusPill :label="entry.status_text" :color="entry.status_color" />
              </div>
              <div class="text-sm text-ink-muted mt-0.5">
                Fall {{ entry.case_number }} · übergeben {{ formatDate(entry.handed_over_at) }}
                <template v-if="entry.closed_at"> · geschlossen {{ formatDate(entry.closed_at) }}</template>
                · {{ formatCurrency(entry.open_amount) }} offen
              </div>
            </div>
            <button
              v-if="entry.rejection_reason"
              type="button"
              class="px-4 py-2.5 bg-surface border border-line-strong text-ink-secondary rounded-lg text-sm font-medium hover:bg-surface-muted transition-colors whitespace-nowrap"
              @click="rejectionReason = entry.rejection_reason"
            >
              Ablehnungsgrund anzeigen
            </button>
          </div>
        </div>
      </div>
    </template>

    <!-- Modals -->
    <HandoverModal
      v-if="showHandover"
      :member="member"
      :settings="settings"
      @close="showHandover = false"
      @done="reload"
    />
    <BookPaymentModal
      v-if="showPayment && activeCase"
      :collection-case="activeCase"
      @close="showPayment = false"
      @done="reload"
    />
    <CloseCaseModal
      v-if="showClose && activeCase"
      :collection-case="activeCase"
      :settings="settings"
      @close="showClose = false"
      @done="reload"
    />
    <CancelCaseModal
      v-if="showCancel && activeCase"
      :collection-case="activeCase"
      @close="showCancel = false"
      @done="reload"
    />
    <ReferenceModal
      v-if="showReference && activeCase"
      :collection-case="activeCase"
      @close="showReference = false"
      @done="reload"
    />

    <!-- Rejection reason -->
    <teleport to="body">
      <div
        v-if="rejectionReason"
        class="fixed inset-0 bg-gray-500/75 flex items-center justify-center z-50 p-6"
        @click.self="rejectionReason = null"
      >
        <div class="bg-surface rounded-lg shadow-lg w-full max-w-xl">
          <div class="px-6 pt-6 pb-4 border-b border-line">
            <h2 class="text-lg font-semibold text-ink">Ablehnung durch den Inkassopartner</h2>
          </div>
          <div class="p-6 space-y-4">
            <div class="border border-line rounded-lg p-4 text-sm text-ink-secondary">
              {{ rejectionReason }}
            </div>
            <p class="text-sm text-ink-secondary">
              Durch die Ablehnung wurde die Akte geschlossen und die Forderungen wurden an das Studio
              zurückübertragen. Prüfen Sie die Adressdaten des Mitglieds, bevor Sie die Forderung erneut übergeben.
            </p>
          </div>
          <div class="px-6 py-4 border-t border-line bg-surface-muted flex justify-end">
            <button type="button" class="px-4 py-2.5 bg-brand text-white rounded-lg text-sm font-medium hover:bg-brand-strong transition-colors disabled:opacity-50 disabled:cursor-not-allowed" @click="rejectionReason = null">Schließen</button>
          </div>
        </div>
      </div>
    </teleport>
  </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Info, AlertTriangle } from '@lucide/vue'
import StatusPill from '@/Components/Inkasso/StatusPill.vue'
import HandoverModal from '@/Components/Inkasso/HandoverModal.vue'
import BookPaymentModal from '@/Components/Inkasso/BookPaymentModal.vue'
import CloseCaseModal from '@/Components/Inkasso/CloseCaseModal.vue'
import CancelCaseModal from '@/Components/Inkasso/CancelCaseModal.vue'
import ReferenceModal from '@/Components/Inkasso/ReferenceModal.vue'
import { formatCurrency, formatDate } from '@/utils/formatters'

const props = defineProps({
  member: { type: Object, required: true },
})

const emit = defineEmits(['case-count'])

const OPEN_STATUSES = ['in_progress', 'partial_payment']

const LEVEL_NAMES = {
  1: 'Zahlungserinnerung',
  2: '1. Mahnung',
  3: '2. Mahnung',
  4: 'Inkasso',
}

const loading = ref(true)
const cases = ref([])
const notices = ref([])
const currentLevel = ref(0)
const emailDeliverable = ref(true)
const settings = ref({ active: false })
const rejectionReason = ref(null)

const showHandover = ref(false)
const showPayment = ref(false)
const showClose = ref(false)
const showCancel = ref(false)
const showReference = ref(false)

const activeCase = computed(() => cases.value.find(entry => OPEN_STATUSES.includes(entry.status)) ?? null)
const closedCases = computed(() => cases.value.filter(entry => !OPEN_STATUSES.includes(entry.status)))

const levelCards = computed(() =>
  [1, 2, 3, 4].map(number => {
    const notice = notices.value.find(entry => entry.level === number)
    const isCollection = number === 4

    return {
      number,
      name: LEVEL_NAMES[number],
      done: Boolean(notice) && !(isCollection && activeCase.value),
      current: isCollection ? Boolean(activeCase.value) : false,
      meta: isCollection
        ? 'Übergabe an den Inkassopartner'
        : notice
          ? `${formatCurrency(notice.fee)} Mahngebühr`
          : 'noch nicht erreicht',
      date: notice ? `erreicht ${formatDate(notice.triggered_at)}` : '—',
    }
  })
)

const load = async () => {
  loading.value = true

  try {
    const { data } = await axios.get(route('members.inkasso.show', props.member.id))
    cases.value = data.cases ?? []
    notices.value = data.dunning_notices ?? []
    currentLevel.value = data.current_level ?? 0
    emailDeliverable.value = data.email_deliverable ?? true
    settings.value = data.settings ?? { active: false }
    emit('case-count', cases.value.length)
  } finally {
    loading.value = false
  }
}

const reload = () => {
  closeAll()
  load()
}

const closeAll = () => {
  showHandover.value = false
  showPayment.value = false
  showClose.value = false
  showCancel.value = false
  showReference.value = false
}

const openReference = () => {
  showReference.value = true
}

onMounted(load)

defineExpose({ reload })
</script>
