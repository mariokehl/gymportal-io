<template>
  <AppLayout title="Add-ons">
    <template #header>
      Add-ons verwalten
    </template>

    <!-- Breadcrumb -->
    <nav class="mb-6 text-sm">
      <Link :href="route('contracts.index')" class="text-brand-ink hover:text-brand-ink-strong">
        Verträge
      </Link>
      <span class="text-ink-muted mx-2">/</span>
      <span class="text-ink">Add-ons</span>
    </nav>

    <!-- Header with Add Button -->
    <div class="mb-4 flex flex-wrap gap-3 justify-between items-start">
      <div class="max-w-3xl">
        <h2 class="text-2xl font-bold text-ink tabular-nums">Add-ons &amp; Leistungen</h2>
        <p class="text-ink-secondary mt-1.5">
          Zusatzleistungen zu einem Vertrag – <strong class="text-ink-secondary">einmalig</strong> zum Vertragsstart
          oder <strong class="text-ink-secondary">wiederkehrend</strong> (monatlich, synchron zum Mitgliedsbeitrag).
          Nutzungsleistungen wie Getränke oder Sauna werden über ein Gerät mit Kontingent verrechnet.
        </p>
      </div>
      <Link
        v-if="isOwnerOrAdmin"
        :href="route('contracts.addons.create')"
        class="shrink-0 bg-brand hover:bg-brand-strong text-white px-4.5 py-2.5 rounded-lg font-semibold flex items-center gap-2 transition-colors"
      >
        <Plus class="w-4 h-4" />
        <span>Neues Add-on</span>
      </Link>
    </div>

    <!-- Service type filter -->
    <div v-if="addons.length > 0" class="flex gap-2 flex-wrap my-4">
      <button
        v-for="filter in serviceTypeFilters"
        :key="filter.value"
        type="button"
        class="border rounded-full px-4 py-1.5 text-sm font-medium transition-colors"
        :class="activeFilter === filter.value
          ? 'bg-inverse border-gray-900 text-white'
          : 'bg-surface border-line text-ink-secondary hover:border-line-strong'"
        :aria-pressed="activeFilter === filter.value"
        @click="activeFilter = filter.value"
      >
        {{ filter.label }}
      </button>
    </div>

    <!-- Add-ons Grid -->
    <div v-if="filteredAddons.length > 0" class="grid gap-6 md:grid-cols-2 lg:grid-cols-3">
      <div
        v-for="addon in filteredAddons"
        :key="addon.id"
        class="bg-surface rounded-xl shadow-sm border border-line p-5 hover:shadow-md transition-shadow flex flex-col"
      >
        <div class="flex items-center gap-2.5 flex-wrap mb-1">
          <span
            class="w-9 h-9 rounded-lg flex items-center justify-center shrink-0"
            :class="isUsageService(addon) ? 'bg-brand-subtle text-brand-ink' : 'bg-fill text-ink-muted'"
          >
            <component :is="isUsageService(addon) ? CupSoda : BadgeCheck" class="w-4.5 h-4.5" />
          </span>
          <h3 class="font-semibold text-lg text-ink">{{ addon.name }}</h3>
          <span
            :class="addon.is_active ? 'bg-success-soft text-success' : 'bg-fill text-ink-secondary'"
            class="px-2.5 py-0.5 rounded-full text-xs font-semibold"
          >
            {{ addon.is_active ? 'Aktiv' : 'Inaktiv' }}
          </span>
        </div>

        <div class="flex gap-1.5 flex-wrap my-1.5">
          <span
            class="text-xs font-semibold px-2.5 py-0.5 rounded-full"
            :class="isUsageService(addon) ? 'bg-brand-soft text-brand-ink-strong' : 'bg-fill text-ink-secondary'"
          >
            {{ isUsageService(addon) ? 'Nutzungsleistung' : 'Zusatzleistung' }}
          </span>
          <span
            class="text-xs font-semibold px-2.5 py-0.5 rounded-full"
            :class="isRecurring(addon) ? 'bg-success-soft text-success' : 'bg-warning-soft text-warning'"
          >
            {{ isRecurring(addon) ? 'Wiederkehrend' : 'Einmalig' }}
          </span>
        </div>

        <p class="text-ink-muted text-sm mb-3.5 min-h-5">{{ addon.description }}</p>

        <div class="flex flex-col gap-2.5 text-sm pt-3 border-t mb-6 border-line-subtle flex-grow">
          <div class="flex justify-between gap-2">
            <span class="text-ink-muted">Preis</span>
            <span class="font-semibold text-ink text-right">{{ formatAddonPrice(addon) }}</span>
          </div>
          <div class="flex justify-between gap-2">
            <span class="text-ink-muted">Abrechnung</span>
            <span class="text-ink-secondary text-right">
              {{ isRecurring(addon) ? 'Monatlich, synchron zum Beitrag' : 'Einmalig zum Vertragsstart' }}
            </span>
          </div>
          <template v-if="isUsageService(addon)">
            <div class="flex justify-between gap-2">
              <span class="text-ink-muted">Nutzung</span>
              <span class="text-ink-secondary text-right">{{ formatUsage(addon) }}</span>
            </div>
            <div v-if="addon.settled_via_device" class="flex justify-between items-center gap-2">
              <span class="text-ink-muted">Gerät</span>
              <span class="inline-flex items-center gap-1.5 text-ink-secondary">
                <CupSoda class="w-3.5 h-3.5 text-brand-ink" />
                Ausgabeautomat
              </span>
            </div>
          </template>
          <div class="flex justify-between gap-2">
            <span class="text-ink-muted">Zahlweise</span>
            <span class="text-ink-secondary text-right">
              {{ addon.payment_method ? formatPaymentMethod(addon.payment_method) : 'Standard-Zahlungsart' }}
            </span>
          </div>
          <div class="flex justify-between gap-2">
            <span class="text-ink-muted">Zugeordnete Verträge</span>
            <span class="font-semibold text-brand-ink">{{ addon.membership_plans_count || 0 }}</span>
          </div>
        </div>

        <div class="flex space-x-2 mt-auto">
          <Link
            v-if="isOwnerOrAdmin"
            :href="route('contracts.addons.edit', addon.id)"
            class="flex-1 bg-brand-soft hover:bg-brand-line text-brand-ink-strong px-3 py-2 rounded-md text-sm font-medium text-center transition-colors"
          >
            Bearbeiten
          </Link>
          <button
            v-if="isOwnerOrAdmin"
            @click="confirmDelete(addon)"
            class="flex-1 bg-danger-soft hover:bg-danger-soft text-danger px-3 py-2 rounded-md text-sm font-medium transition-colors"
          >
            Löschen
          </button>
        </div>
      </div>
    </div>

    <!-- No match for the active filter -->
    <div v-else-if="addons.length > 0" class="text-center py-12">
      <PackagePlus class="w-12 h-12 text-ink-disabled mx-auto mb-3" />
      <p class="text-ink-secondary">In dieser Kategorie sind keine Add-ons vorhanden.</p>
    </div>

    <!-- Empty State -->
    <div v-else class="text-center py-12">
      <PackagePlus class="w-16 h-16 text-ink-muted mx-auto mb-4" />
      <h3 class="text-lg font-semibold text-ink mb-2">Keine Add-ons vorhanden</h3>
      <p class="text-ink-secondary mb-6">
        {{ isOwnerOrAdmin ? 'Erstellen Sie Ihr erstes Add-on und ordnen Sie es einem Vertrag zu.' : 'Es wurden noch keine Add-ons erstellt.' }}
      </p>
      <Link
        v-if="isOwnerOrAdmin"
        :href="route('contracts.addons.create')"
        class="bg-brand hover:bg-brand-strong text-white px-6 py-3 rounded-lg inline-flex items-center space-x-2 transition-colors"
      >
        <Plus class="w-5 h-5" />
        <span>Erstes Add-on erstellen</span>
      </Link>
    </div>

    <!-- Delete Confirmation Modal -->
    <div v-if="showDeleteModal" class="fixed inset-0 bg-gray-500/75 overflow-y-auto h-full w-full z-50">
      <div class="relative top-20 mx-auto p-5 border border-line-subtle w-96 shadow-lg rounded-md bg-surface">
        <div class="flex items-center space-x-3 mb-4">
          <div class="bg-danger-soft p-2 rounded-full">
            <AlertTriangle class="w-6 h-6 text-danger" />
          </div>
          <h3 class="text-lg font-semibold text-ink">Add-on löschen</h3>
        </div>

        <div class="mb-6">
          <p class="text-ink-secondary">
            Sind Sie sicher, dass Sie das Add-on "<strong>{{ addonToDelete?.name }}</strong>" löschen möchten?
            Bestehende Buchungen bleiben unberührt, das Add-on wird aber bei neuen Verträgen nicht mehr angeboten.
          </p>
        </div>

        <div class="flex space-x-3">
          <button
            @click="closeDeleteModal"
            class="flex-1 bg-fill hover:bg-fill-strong text-ink-secondary px-4 py-2 rounded-lg font-medium transition-colors"
          >
            Abbrechen
          </button>
          <button
            @click="deleteAddon"
            class="flex-1 bg-danger-solid hover:bg-danger-solid-strong text-white px-4 py-2 rounded-lg font-medium transition-colors"
          >
            Löschen
          </button>
        </div>
      </div>
    </div>
  </AppLayout>
</template>

<script setup>
import { ref, computed } from 'vue'
import { Link, router, usePage } from '@inertiajs/vue3'
import AppLayout from '@/Layouts/AppLayout.vue'
import AppShell from '@/Layouts/AppShell.vue'
import { Plus, PackagePlus, AlertTriangle, BadgeCheck, CupSoda } from '@lucide/vue'
import { formatPrice } from '@/utils/formatters'

defineOptions({ layout: AppShell })

const page = usePage()

const props = defineProps({
  addons: Array
})

// Owner or admin of the active gym, as the server checks it (User::canManageGym)
const isOwnerOrAdmin = computed(() => {
  return page.props.auth.user?.current_gym?.can_manage === true
})

const showDeleteModal = ref(false)
const addonToDelete = ref(null)

const paymentMethodLabels = {
  sepa_direct_debit: 'SEPA-Lastschrift',
  cash: 'Barzahlung',
  banktransfer: 'Überweisung',
  invoice: 'Rechnung',
  standingorder: 'Dauerauftrag'
}

const formatPaymentMethod = (key) => paymentMethodLabels[key] || key

const serviceTypeFilters = [
  { value: 'all', label: 'Alle' },
  { value: 'additional', label: 'Zusatzleistungen' },
  { value: 'usage', label: 'Nutzungsleistungen' }
]

const activeFilter = ref('all')

const isUsageService = (addon) => addon.service_type === 'usage'
const isRecurring = (addon) => addon.billing_type === 'recurring'

const filteredAddons = computed(() => {
  if (activeFilter.value === 'all') {
    return props.addons
  }

  return props.addons.filter((addon) => (addon.service_type ?? 'additional') === activeFilter.value)
})

const formatAddonPrice = (addon) =>
  isRecurring(addon) ? `${formatPrice(addon.price)} / Monat` : formatPrice(addon.price)

const usagePeriodLabels = {
  single: 'Einmalige Nutzung',
  fixed_period: 'Fester Zeitraum',
  full_day: 'Ganzer Tag'
}

const quotaIntervalLabels = {
  day: 'Tag',
  week: 'Woche',
  month: 'Monat'
}

/**
 * Describes the quota and usage period of a usage service, e.g.
 * "Flatrate · ganzer Tag" or "8 Einheiten / Monat".
 */
const formatUsage = (addon) => {
  const quota = addon.quota_amount
    ? `${addon.quota_amount} Einheiten / ${quotaIntervalLabels[addon.quota_interval] ?? addon.quota_interval}`
    : 'Flatrate'

  const period = usagePeriodLabels[addon.usage_period]

  return period ? `${quota} · ${period.toLowerCase()}` : quota
}

const confirmDelete = (addon) => {
  addonToDelete.value = addon
  showDeleteModal.value = true
}

const deleteAddon = () => {
  if (addonToDelete.value) {
    router.delete(route('contracts.addons.destroy', addonToDelete.value.id))
    closeDeleteModal()
  }
}

const closeDeleteModal = () => {
  showDeleteModal.value = false
  addonToDelete.value = null
}
</script>
