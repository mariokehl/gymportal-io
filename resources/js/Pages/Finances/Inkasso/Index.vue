<template>
  <AppLayout title="Mahn- & Inkassoläufe">
    <div class="space-y-6">
      <!-- Partner header -->
      <div class="bg-surface rounded-lg shadow-sm border border-line p-6 flex flex-wrap items-center justify-between gap-5">
        <div class="flex items-center gap-4">
          <div class="w-11 h-11 rounded-lg bg-inverse text-white flex items-center justify-center font-bold tracking-tight">
            DG
          </div>
          <div>
            <div class="flex items-center gap-2">
              <span class="text-lg font-semibold text-ink">DIAGONAL Inkasso</span>
              <span
                :class="settings.active
                  ? 'bg-success-soft text-success'
                  : 'bg-fill text-ink-secondary'"
                class="inline-flex items-center px-2 py-1 rounded-full text-xs font-semibold"
              >
                {{ settings.active ? 'Aktiv' : 'Inaktiv' }}
              </span>
            </div>
            <div class="text-sm text-ink-muted">
              <template v-if="settings.tenant_id">Mandanten-ID {{ settings.tenant_id }} · </template>
              <template v-if="settings.active">Schnittstelle verbunden</template>
              <template v-else>Kein Inkassopartner aktiv</template>
            </div>
          </div>
        </div>
        <Link :href="route('settings.index', { tab: 'inkasso' })" class="text-sm text-brand-ink font-semibold hover:text-brand-ink-strong">
          Einstellungen öffnen →
        </Link>
      </div>

      <!-- Statistics -->
      <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-6">
        <div class="bg-surface rounded-lg shadow-sm border border-line p-6">
          <p class="text-sm font-medium text-ink-secondary">Bereit für Inkasso</p>
          <p class="text-2xl font-bold text-ink tabular-nums mt-1.5">{{ eligibleMembers.length }} Mitglieder</p>
          <p class="text-sm text-ink-muted tabular-nums">{{ formatCurrency(eligibleSum) }} offen</p>
        </div>
        <div class="bg-surface rounded-lg shadow-sm border border-line p-6">
          <p class="text-sm font-medium text-ink-secondary">Im Inkasso</p>
          <p class="text-2xl font-bold text-ink tabular-nums mt-1.5">{{ statistics.in_collection_count }} Mitglieder</p>
          <p class="text-sm text-ink-muted tabular-nums">{{ formatCurrency(statistics.in_collection_amount) }} übergeben</p>
        </div>
        <div class="bg-surface rounded-lg shadow-sm border border-line p-6">
          <p class="text-sm font-medium text-ink-secondary">Rückläufe &amp; Ablehnungen</p>
          <p class="text-2xl font-bold text-danger tabular-nums mt-1.5">{{ statistics.rejected_count }} Akten</p>
        </div>
        <div class="bg-surface rounded-lg shadow-sm border border-line p-6">
          <p class="text-sm font-medium text-ink-secondary">Realisiert {{ currentYear }}</p>
          <p class="text-2xl font-bold text-success tabular-nums mt-1.5">{{ formatCurrency(statistics.recovered_amount) }}</p>
        </div>
      </div>

      <!-- Tabs + primary action -->
      <div class="flex flex-wrap items-center justify-between gap-4">
        <TabRail v-model="activeTab" :tabs="tabs" />
        <button
          type="button"
          :disabled="!settings.active || eligibleMembers.length === 0"
          class="inline-flex items-center gap-2 px-4 py-2.5 bg-brand text-white rounded-lg text-sm font-medium hover:bg-brand-strong transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
          @click="showWizard = true"
        >
          <Plus class="w-4 h-4" />
          Inkassolauf erstellen
        </button>
      </div>

      <!-- Hint when the partner is not configured yet -->
      <div v-if="!settings.active" class="flex gap-3 p-4 rounded-lg bg-info-subtle border border-info-line text-info-strong">
        <Info class="w-5 h-5 flex-none text-info" />
        <div class="text-sm">
          <div class="font-semibold">Kein Inkassopartner aktiv</div>
          <div>
            Solange kein Partner aktiv ist, können keine Inkassofälle übertragen werden.
            <Link :href="route('settings.index', { tab: 'inkasso' })" class="font-semibold underline">Jetzt in den Einstellungen aktivieren</Link>.
          </div>
        </div>
      </div>

      <!-- Members whose next dunning level is due but who cannot be mailed -->
      <div v-if="undeliverableMembers.length" class="flex gap-3 p-4 rounded-lg bg-warning-subtle border border-warning-line text-warning-strong">
        <AlertTriangle class="w-5 h-5 flex-none text-warning" />
        <div class="text-sm min-w-0">
          <div class="font-semibold">
            {{ undeliverableMembers.length === 1 ? '1 Mahnung' : `${undeliverableMembers.length} Mahnungen` }} nicht zustellbar
          </div>
          <div>
            Für diese Mitglieder ist keine gültige E-Mail-Adresse hinterlegt. Die fällige Mahnstufe wird deshalb nicht erreicht
            und es wird keine Mahngebühr gebucht. Mahnen Sie postalisch oder tragen Sie eine E-Mail-Adresse nach.
          </div>
          <ul class="mt-2 space-y-1">
            <li v-for="member in undeliverableMembers" :key="member.id" class="flex flex-wrap items-center gap-x-2">
              <Link
                :href="route('members.show', { member: member.id, tab: 'inkasso' })"
                class="font-semibold underline underline-offset-2"
              >{{ member.first_name }} {{ member.last_name }}</Link>
              <span v-if="member.member_number" class="tabular-nums">· {{ member.member_number }}</span>
              <span>· Stufe {{ member.level }} fällig</span>
              <span class="tabular-nums">· {{ formatCurrency(member.open_amount) }} offen</span>
            </li>
          </ul>
        </div>
      </div>

      <!-- Runs table -->
      <div v-if="activeTab === 'runs'" class="bg-surface rounded-lg shadow-sm border border-line overflow-clip">
        <div v-if="runs.length === 0" class="p-12 text-center text-ink-muted text-sm">
          Es wurden noch keine Inkassoläufe erstellt.
        </div>
        <HorizontalScroller v-else>
          <table class="w-full">
            <thead class="bg-surface-muted">
              <tr>
                <th class="text-left px-6 py-3 text-xs font-medium uppercase tracking-wider text-ink-muted">Lauf</th>
                <th class="text-left px-3 py-3 text-xs font-medium uppercase tracking-wider text-ink-muted">Übergabedatum</th>
                <th class="text-left px-3 py-3 text-xs font-medium uppercase tracking-wider text-ink-muted">Partner</th>
                <th class="text-right px-3 py-3 text-xs font-medium uppercase tracking-wider text-ink-muted">Mitglieder</th>
                <th class="text-right px-3 py-3 text-xs font-medium uppercase tracking-wider text-ink-muted">Betrag</th>
                <th class="text-left px-6 py-3 text-xs font-medium uppercase tracking-wider text-ink-muted">Status</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="run in runs"
                :key="run.id"
                class="border-t border-line-subtle hover:bg-surface-muted cursor-pointer"
                @click="openRun(run)"
              >
                <td class="px-6 py-4 text-sm font-semibold text-brand-ink">{{ run.run_number }}</td>
                <td class="px-3 py-4 text-sm text-ink-secondary">{{ formatDate(run.handed_over_at) }}</td>
                <td class="px-3 py-4 text-sm text-ink-secondary">DIAGONAL Inkasso</td>
                <td class="px-3 py-4 text-sm text-ink-secondary text-right">{{ run.member_count }}</td>
                <td class="px-3 py-4 text-sm font-semibold text-ink text-right">{{ formatCurrency(run.total_amount) }}</td>
                <td class="px-6 py-4">
                  <StatusPill :label="run.status_text" :color="run.status_color" />
                </td>
              </tr>
            </tbody>
          </table>
        </HorizontalScroller>
      </div>

      <!-- Ready for collection -->
      <div v-else class="bg-surface rounded-lg shadow-sm border border-line overflow-clip">
        <div class="px-6 py-4 border-b border-line-subtle text-sm text-ink-muted">
          Mitglieder mit abgeschlossenem Mahnprozess. Ausgeschlossene Mitglieder werden im Inkassolauf nicht übergeben.
        </div>
        <div v-if="readyMembers.length === 0" class="p-12 text-center text-ink-muted text-sm">
          Aktuell ist kein Mitglied bereit für die Inkassoübergabe.
        </div>
        <HorizontalScroller v-else>
          <table class="w-full">
            <thead class="bg-surface-muted">
              <tr>
                <th class="text-left px-6 py-3 text-xs font-medium uppercase tracking-wider text-ink-muted">Mitglied</th>
                <th class="text-left px-3 py-3 text-xs font-medium uppercase tracking-wider text-ink-muted">Mahnstufe</th>
                <th class="text-right px-3 py-3 text-xs font-medium uppercase tracking-wider text-ink-muted">Forderungen</th>
                <th class="text-right px-3 py-3 text-xs font-medium uppercase tracking-wider text-ink-muted">Offen</th>
                <th class="text-left px-6 py-3 text-xs font-medium uppercase tracking-wider text-ink-muted">Hinweis</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="member in readyMembers" :key="member.id" class="border-t border-line-subtle">
                <td class="px-6 py-4">
                  <div class="flex items-center gap-3">
                    <div class="w-8 h-8 rounded-full bg-brand-soft text-brand-ink flex items-center justify-center text-xs font-semibold">
                      {{ initials(member) }}
                    </div>
                    <div>
                      <Link
                        :href="route('members.show', member.id)"
                        class="text-sm font-medium text-ink hover:text-brand-ink"
                      >
                        {{ member.first_name }} {{ member.last_name }}
                      </Link>
                      <div class="text-xs text-ink-muted">{{ member.member_number }}</div>
                    </div>
                  </div>
                </td>
                <td class="px-3 py-4">
                  <StatusPill :label="`Stufe ${member.level}`" color="orange" />
                </td>
                <td class="px-3 py-4 text-sm text-ink-muted text-right">{{ member.claims }} Positionen</td>
                <td class="px-3 py-4 text-sm font-semibold text-ink text-right">{{ formatCurrency(member.open_amount) }}</td>
                <td class="px-6 py-4">
                  <StatusPill v-if="member.block" :label="member.block" color="red" />
                  <span v-else class="text-sm text-ink-muted">übergabefähig</span>
                </td>
              </tr>
            </tbody>
          </table>
        </HorizontalScroller>
      </div>
    </div>

    <CollectionRunWizard
      v-if="showWizard"
      :members="eligibleMembers"
      :blocked-members="blockedMembers"
      :settings="settings"
      @close="showWizard = false"
    />
  </AppLayout>
</template>

<script setup>
import { computed, ref } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { Plus, Info, ListChecks, UserCheck, AlertTriangle } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import AppShell from '@/Layouts/AppShell.vue'
import HorizontalScroller from '@/Components/Common/HorizontalScroller.vue'
import TabRail from '@/Components/TabRail.vue'
import StatusPill from '@/Components/Inkasso/StatusPill.vue'
import CollectionRunWizard from '@/Components/Inkasso/CollectionRunWizard.vue'
import { formatCurrency, formatDate } from '@/utils/formatters'

defineOptions({ layout: AppShell })

const props = defineProps({
  runs: { type: Array, default: () => [] },
  readyMembers: { type: Array, default: () => [] },
  undeliverableMembers: { type: Array, default: () => [] },
  statistics: { type: Object, default: () => ({}) },
  settings: { type: Object, default: () => ({}) },
})

const activeTab = ref('runs')
const showWizard = ref(false)

const tabs = [
  { id: 'runs', name: 'Inkassoläufe', icon: ListChecks },
  { id: 'ready', name: 'Bereit für Inkasso', icon: UserCheck },
]

// Members that may actually be handed over.
const eligibleMembers = computed(() => props.readyMembers.filter(member => !member.block))
const blockedMembers = computed(() => props.readyMembers.filter(member => member.block))

const eligibleSum = computed(() =>
  eligibleMembers.value.reduce((total, member) => total + Number(member.open_amount || 0), 0)
)

const currentYear = new Date().getFullYear()

const initials = member =>
  `${member.first_name?.[0] ?? ''}${member.last_name?.[0] ?? ''}`.toUpperCase()

const openRun = run => router.get(route('finances.inkasso.show', run.id))
</script>
