<template>
  <AppLayout :title="`Inkassolauf ${run.run_number}`">
    <div class="space-y-6">
      <Link
        :href="route('finances.inkasso.index')"
        class="inline-block text-sm text-brand-ink font-semibold hover:text-brand-ink-strong"
      >
        ← Zurück zu den Inkassoläufen
      </Link>

      <!-- Run header -->
      <div class="bg-surface rounded-lg shadow-sm border border-line p-6 space-y-5">
        <div class="flex flex-wrap items-start justify-between gap-5">
          <div>
            <div class="flex items-center gap-2.5">
              <span class="text-xl font-semibold text-ink">Inkassolauf {{ run.run_number }}</span>
              <StatusPill :label="run.status_text" :color="run.status_color" />
            </div>
            <div class="text-sm text-ink-muted mt-1">
              Übergeben am {{ formatDate(run.handed_over_at) }} an DIAGONAL Inkasso
            </div>
          </div>
          <div class="flex flex-wrap gap-2.5 justify-end">
            <a
              :href="route('finances.inkasso.export', { run: run.id, format: 'xlsx' })"
              class="px-4 py-2 bg-surface border border-line-strong text-ink-secondary rounded-lg text-sm font-medium hover:bg-surface-muted transition-colors"
            >
              Als Excel exportieren
            </a>
            <a
              :href="route('finances.inkasso.export', { run: run.id, format: 'csv' })"
              class="px-4 py-2 bg-surface border border-line-strong text-ink-secondary rounded-lg text-sm font-medium hover:bg-surface-muted transition-colors"
            >
              Als CSV exportieren
            </a>
            <span v-if="run.status === 'cancelled'" class="self-center text-sm text-ink-muted">
              Lauf wurde rückgängig gemacht
            </span>
            <button
              v-else
              type="button"
              class="px-4 py-2 bg-danger-subtle border border-danger-line text-danger rounded-lg text-sm font-medium hover:bg-danger-soft transition-colors"
              @click="showUndo = true"
            >
              Inkassolauf rückgängig machen
            </button>
          </div>
        </div>

        <!-- Totals -->
        <div class="grid grid-cols-2 lg:grid-cols-5 gap-px bg-line border border-line rounded-lg overflow-hidden">
          <div class="bg-surface-muted p-4">
            <p class="text-xs font-medium text-ink-muted">Mitglieder</p>
            <p class="text-xl font-bold text-ink tabular-nums mt-1">{{ run.member_count }}</p>
          </div>
          <div class="bg-surface-muted p-4">
            <p class="text-xs font-medium text-ink-muted">Hauptforderung</p>
            <p class="text-xl font-bold text-ink tabular-nums mt-1">{{ formatCurrency(run.principal_amount) }}</p>
          </div>
          <div class="bg-surface-muted p-4">
            <p class="text-xs font-medium text-ink-muted">Mahngebühren</p>
            <p class="text-xl font-bold text-ink tabular-nums mt-1">{{ formatCurrency(run.dunning_amount) }}</p>
          </div>
          <div class="bg-surface-muted p-4">
            <p class="text-xs font-medium text-ink-muted">Übergabepauschalen</p>
            <p class="text-xl font-bold text-ink tabular-nums mt-1">{{ formatCurrency(run.flat_amount) }}</p>
          </div>
          <div class="bg-surface p-4">
            <p class="text-xs font-medium text-ink-muted">Gesamt übergeben</p>
            <p class="text-xl font-bold text-ink tabular-nums mt-1">{{ formatCurrency(run.total_amount) }}</p>
          </div>
        </div>

        <div
          v-if="run.status === 'cancelled'"
          class="bg-danger-subtle border border-danger-line rounded-lg px-4 py-3.5 text-danger-strong"
        >
          <div class="font-semibold text-sm mb-1.5">Lauf abgebrochen</div>
          <div class="space-y-1 text-sm">
            <div>· Alle Mitglieder dieses Laufs haben den Inkassostatus verlassen. Die Mahnstufen bleiben erhalten.</div>
            <div>· DIAGONAL wurde über die Einstellung der Inkassotätigkeiten informiert.</div>
          </div>
        </div>
      </div>

      <!-- Transferred members -->
      <div class="bg-surface rounded-lg shadow-sm border border-line overflow-clip">
        <div class="px-6 pt-5 pb-3.5 text-lg font-semibold text-ink">Übergebene Mitglieder</div>
        <HorizontalScroller>
          <table class="w-full">
            <thead class="bg-surface-muted">
              <tr>
                <th class="text-left px-6 py-3 text-xs font-medium uppercase tracking-wider text-ink-muted">Mitglied</th>
                <th class="text-left px-3 py-3 text-xs font-medium uppercase tracking-wider text-ink-muted">Aktenzeichen</th>
                <th class="text-right px-3 py-3 text-xs font-medium uppercase tracking-wider text-ink-muted">Übergeben</th>
                <th class="text-right px-3 py-3 text-xs font-medium uppercase tracking-wider text-ink-muted">Gezahlt</th>
                <th class="text-right px-3 py-3 text-xs font-medium uppercase tracking-wider text-ink-muted">Offen</th>
                <th class="text-left px-6 py-3 text-xs font-medium uppercase tracking-wider text-ink-muted">Fall-Status</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="entry in cases"
                :key="entry.id"
                class="border-t border-line-subtle hover:bg-surface-muted cursor-pointer"
                @click="openMember(entry)"
              >
                <td class="px-6 py-4">
                  <div class="flex items-center gap-3">
                    <div class="w-8 h-8 rounded-full bg-brand-soft text-brand-ink flex items-center justify-center text-xs font-semibold">
                      {{ initials(entry.member) }}
                    </div>
                    <div>
                      <div class="text-sm font-medium text-ink">
                        {{ entry.member.first_name }} {{ entry.member.last_name }}
                      </div>
                      <div class="text-xs text-ink-muted">{{ entry.member.member_number }}</div>
                    </div>
                  </div>
                </td>
                <td class="px-3 py-4 font-mono text-xs text-ink-secondary">{{ entry.partner_reference || '—' }}</td>
                <td class="px-3 py-4 text-sm text-ink-secondary text-right">{{ formatCurrency(entry.total_amount) }}</td>
                <td class="px-3 py-4 text-sm text-success text-right">{{ formatCurrency(entry.paid_amount) }}</td>
                <td class="px-3 py-4 text-sm font-semibold text-ink text-right">{{ formatCurrency(entry.open_amount) }}</td>
                <td class="px-6 py-4">
                  <StatusPill :label="entry.status_text" :color="entry.status_color" />
                </td>
              </tr>
            </tbody>
          </table>
        </HorizontalScroller>
      </div>
    </div>

    <!-- Undo confirmation -->
    <teleport to="body">
      <div
        v-if="showUndo"
        class="fixed inset-0 bg-gray-500/75 flex items-center justify-center z-50 p-6 overflow-y-auto"
        @click.self="showUndo = false"
      >
        <div class="bg-surface rounded-lg shadow-lg w-full max-w-xl">
          <div class="px-6 pt-6 pb-4 border-b border-line">
            <h2 class="text-lg font-semibold text-ink">Inkassolauf rückgängig machen</h2>
            <p class="text-sm text-ink-muted mt-1">Lauf {{ run.run_number }} · DIAGONAL Inkasso</p>
          </div>
          <div class="p-6 space-y-4">
            <div class="bg-danger-subtle border border-danger-line rounded-lg px-4 py-3.5 text-danger-strong">
              <div class="font-semibold text-sm mb-1.5">Alle Mitglieder dieses Laufs verlassen den Inkassostatus</div>
              <div class="space-y-1 text-sm">
                <div>· Alle offenen Inkassofälle werden im aktuellen Status geschlossen.</div>
                <div>· Mitglieder werden wieder „Bereit für Inkasso“ – die Mahnstufe bleibt erhalten.</div>
                <div>· Bereits verbuchte Zahlungen inkl. Teilzahlungen bleiben erhalten.</div>
                <div>· Der Lauf-Status wechselt auf ABGEBROCHEN.</div>
              </div>
            </div>
            <p class="text-sm font-semibold text-ink">
              Wichtig: Es ist gesetzlich vorgeschrieben, DIAGONAL darüber zu informieren, die
              Inkassotätigkeiten für die betroffenen Mitglieder einzustellen.
            </p>
          </div>
          <div class="px-6 py-4 border-t border-line bg-surface-muted rounded-b-lg flex justify-end gap-2.5">
            <button
              type="button"
              class="px-4 py-2 bg-surface border border-line-strong text-ink-secondary rounded-lg text-sm font-medium hover:bg-surface-muted transition-colors"
              @click="showUndo = false"
            >
              Abbrechen
            </button>
            <button
              type="button"
              :disabled="undoForm.processing"
              class="px-4 py-2 bg-danger-solid text-white rounded-lg text-sm font-medium hover:bg-danger-solid-strong transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
              @click="undo"
            >
              Bestätigen
            </button>
          </div>
        </div>
      </div>
    </teleport>
  </AppLayout>
</template>

<script setup>
import { ref } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import AppLayout from '@/Layouts/AppLayout.vue'
import AppShell from '@/Layouts/AppShell.vue'
import HorizontalScroller from '@/Components/Common/HorizontalScroller.vue'
import StatusPill from '@/Components/Inkasso/StatusPill.vue'
import { formatCurrency, formatDate } from '@/utils/formatters'

defineOptions({ layout: AppShell })

const props = defineProps({
  run: { type: Object, required: true },
  cases: { type: Array, default: () => [] },
  settings: { type: Object, default: () => ({}) },
})

const showUndo = ref(false)
const undoForm = useForm({})

const initials = member =>
  `${member?.first_name?.[0] ?? ''}${member?.last_name?.[0] ?? ''}`.toUpperCase()

const openMember = entry => {
  if (entry.member?.id) {
    router.get(route('members.show', entry.member.id), { tab: 'inkasso' })
  }
}

const undo = () => {
  undoForm.delete(route('finances.inkasso.undo', props.run.id), {
    onSuccess: () => { showUndo.value = false },
  })
}
</script>
