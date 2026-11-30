<template>
  <teleport to="body">
    <div
      class="fixed inset-0 bg-gray-500/75 flex items-center justify-center z-50 p-6 overflow-y-auto"
      @click.self="$emit('close')"
    >
      <div class="bg-surface rounded-lg shadow-lg w-full max-w-2xl max-h-[90vh] flex flex-col">
        <div class="px-6 pt-6 pb-4 border-b border-line">
          <h2 class="text-lg font-semibold text-ink">DIAGONAL Inkasso aktivieren</h2>
          <p class="text-sm text-ink-muted mt-1">Einrichtung der Schnittstelle für diese Organisation</p>
        </div>

        <div class="p-6 overflow-y-auto space-y-5">
          <!-- Step indicator -->
          <div class="flex gap-2">
            <div v-for="(label, index) in STEPS" :key="label" class="flex-1 flex flex-col gap-1.5">
              <div :class="index < step ? 'bg-brand' : 'bg-line-strong'" class="h-1 rounded-full" />
              <div
                :class="[
                  index < step ? 'text-brand-ink' : 'text-ink-muted',
                  index === step - 1 ? 'font-semibold' : 'font-normal',
                ]"
                class="text-xs"
              >
                {{ index + 1 }}. {{ label }}
              </div>
            </div>
          </div>

          <!-- Step 1: credentials -->
          <template v-if="step === 1">
            <div class="flex gap-3 bg-info-subtle border border-info-line rounded-lg px-4 py-3.5 text-info-strong text-sm">
              Die Zugangsdaten erhalten Sie von DIAGONAL nach Vertragsabschluss.
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
              <div>
                <label class="block text-sm font-medium text-ink-secondary mb-1.5">Mandanten-ID *</label>
                <input v-model="form.tenant_id" type="text" class="field w-full px-3 py-2.5" >
                <p class="text-xs text-ink-muted mt-1.5">z. B. mandnr:10000</p>
                <p v-if="errors.tenant_id" class="mt-1 text-sm text-danger">{{ errors.tenant_id }}</p>
              </div>
              <div>
                <label class="block text-sm font-medium text-ink-secondary mb-1.5">Gläubigernummer *</label>
                <input v-model="form.client_number" type="text" maxlength="5" class="field w-full px-3 py-2.5" >
                <p class="text-xs text-ink-muted mt-1.5">Genau 5 Zeichen</p>
                <p v-if="errors.client_number" class="mt-1 text-sm text-danger">{{ errors.client_number }}</p>
              </div>
              <div>
                <label class="block text-sm font-medium text-ink-secondary mb-1.5">Benutzername *</label>
                <input v-model="form.username" type="text" autocomplete="off" class="field w-full px-3 py-2.5" >
                <p class="text-xs text-ink-muted mt-1.5">API-Benutzer bei DIAGONAL</p>
                <p v-if="errors.username" class="mt-1 text-sm text-danger">{{ errors.username }}</p>
              </div>
              <div>
                <label class="block text-sm font-medium text-ink-secondary mb-1.5">Passwort *</label>
                <input v-model="form.password" type="password" autocomplete="new-password" class="field w-full px-3 py-2.5" >
                <p class="text-xs text-ink-muted mt-1.5">wird verschlüsselt gespeichert</p>
                <p v-if="errors.password" class="mt-1 text-sm text-danger">{{ errors.password }}</p>
              </div>
            </div>

            <div>
              <div class="flex gap-2.5 items-center cursor-pointer" @click="form.sandbox = !form.sandbox">
                <span
                  :class="form.sandbox ? 'bg-brand border-brand text-white' : 'bg-surface border-line-strong'"
                  class="w-[18px] h-[18px] rounded border flex items-center justify-center flex-none"
                >
                  <Check v-if="form.sandbox" class="w-3 h-3" />
                </span>
                <span class="text-sm text-ink-secondary">Testumgebung nutzen</span>
              </div>
              <p class="text-xs text-ink-muted mt-1.5">
                Alle Anfragen gehen an das DIAGONAL-Testsystem, es werden keine echten Akten angelegt.
                Später jederzeit in den Einstellungen umschaltbar.
              </p>
            </div>
          </template>

          <!-- Step 2: review -->
          <template v-else-if="step === 2">
            <div class="border border-line rounded-lg overflow-hidden">
              <div
                v-for="(row, index) in summaryRows"
                :key="row[0]"
                :class="[index % 2 ? 'bg-surface-muted' : 'bg-surface', index ? 'border-t border-line-subtle' : '']"
                class="flex justify-between px-4 py-3 text-sm"
              >
                <span class="text-ink-muted">{{ row[0] }}</span>
                <span class="font-medium text-ink">{{ row[1] }}</span>
              </div>
            </div>

            <div class="flex items-center gap-3">
              <button
                type="button"
                :disabled="testing"
                class="px-4 py-2.5 bg-surface border border-line-strong text-ink-secondary rounded-lg text-sm font-medium hover:bg-surface-muted transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
                @click="testConnection"
              >
                {{ testing ? 'Verbindung wird geprüft …' : 'Verbindung testen' }}
              </button>
              <span v-if="testResult" :class="testResult.success ? 'text-success' : 'text-danger'" class="text-sm">
                {{ testResult.message }}
              </span>
            </div>

            <div class="bg-warning-subtle border border-warning-line rounded-lg px-4 py-3.5 text-warning-strong">
              <div class="font-semibold text-sm mb-1.5">Vor der Aktivierung bestätigen</div>
              <div class="space-y-1 text-sm">
                <div>· DIAGONAL wird über die Aktivierung benachrichtigt und bestätigt die Freigabe.</div>
                <div>· Informieren Sie DIAGONAL zusätzlich selbst über die geplante Zusammenarbeit.</div>
                <div>· Ab Aktivierung werden neue Inkassoläufe an DIAGONAL übertragen.</div>
              </div>
            </div>

            <div class="flex gap-2.5 items-center cursor-pointer" @click="confirmed = !confirmed">
              <span
                :class="confirmed ? 'bg-brand border-brand text-white' : 'bg-surface border-line-strong'"
                class="w-[18px] h-[18px] rounded border flex items-center justify-center flex-none"
              >
                <Check v-if="confirmed" class="w-3 h-3" />
              </span>
              <span class="text-sm text-ink-secondary">Ich habe die Hinweise gelesen und bestätige die Aktivierung.</span>
            </div>
          </template>

          <!-- Step 3: done -->
          <template v-else>
            <div class="flex gap-3 bg-success-subtle border border-success-line rounded-lg p-4 text-success-strong">
              <CheckCircle2 class="w-5 h-5 flex-none text-success" />
              <div class="text-sm">
                <div class="font-semibold">Schnittstelle verbunden</div>
                <div>
                  DIAGONAL Inkasso ist aktiv. Prüfen Sie jetzt Mindestbetrag, Gebühren und den Umgang
                  mit Restforderungen.
                </div>
              </div>
            </div>
          </template>
        </div>

        <div class="px-6 py-4 border-t border-line bg-surface-muted flex justify-end gap-2.5">
          <template v-if="step === 1">
            <button type="button" class="px-4 py-2.5 bg-surface border border-line-strong text-ink-secondary rounded-lg text-sm font-medium hover:bg-surface-muted transition-colors disabled:opacity-50 disabled:cursor-not-allowed" @click="$emit('close')">Abbrechen</button>
            <button type="button" class="px-4 py-2.5 bg-brand text-white rounded-lg text-sm font-medium hover:bg-brand-strong transition-colors disabled:opacity-50 disabled:cursor-not-allowed" :disabled="!step1Valid" @click="step = 2">Weiter</button>
          </template>
          <template v-else-if="step === 2">
            <button type="button" class="px-4 py-2.5 bg-surface border border-line-strong text-ink-secondary rounded-lg text-sm font-medium hover:bg-surface-muted transition-colors disabled:opacity-50 disabled:cursor-not-allowed" @click="step = 1">Zurück</button>
            <button
              type="button"
              :disabled="!confirmed || activating"
              class="px-4 py-2.5 bg-brand text-white rounded-lg text-sm font-medium hover:bg-brand-strong transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
              @click="activate"
            >
              {{ activating ? 'Aktiviert …' : 'Jetzt aktivieren' }}
            </button>
          </template>
          <template v-else>
            <button type="button" class="px-4 py-2.5 bg-brand text-white rounded-lg text-sm font-medium hover:bg-brand-strong transition-colors disabled:opacity-50 disabled:cursor-not-allowed" @click="$emit('activated', activatedSettings)">
              Konfiguration öffnen
            </button>
          </template>
        </div>
      </div>
    </div>
  </teleport>
</template>

<script setup>
import { computed, reactive, ref } from 'vue'
import { Check, CheckCircle2 } from '@lucide/vue'

const emit = defineEmits(['close', 'activated'])

const STEPS = ['Zugangsdaten', 'Prüfen', 'Fertig']

const step = ref(1)
const confirmed = ref(false)
const testing = ref(false)
const activating = ref(false)
const testResult = ref(null)
const activatedSettings = ref(null)
const errors = reactive({})

const form = reactive({
  tenant_id: '',
  client_number: '',
  username: '',
  password: '',
  sandbox: false,
})

const step1Valid = computed(() =>
  form.tenant_id.trim() !== '' &&
  form.client_number.trim().length === 5 &&
  form.username.trim() !== '' &&
  form.password !== ''
)

const summaryRows = computed(() => [
  ['Partner', 'DIAGONAL Inkasso'],
  ['Mandanten-ID', form.tenant_id],
  ['Gläubigernummer', form.client_number],
  ['Benutzername', form.username],
  ['Passwort', '••••••••••'],
  ['Umgebung', form.sandbox ? 'Testumgebung' : 'Produktion'],
])

const testConnection = async () => {
  testing.value = true
  testResult.value = null

  try {
    const { data } = await axios.post(route('settings.inkasso.test-connection'), {
      tenant_id: form.tenant_id,
      username: form.username,
      password: form.password,
      sandbox: form.sandbox,
    })
    testResult.value = data
  } catch (error) {
    testResult.value = error.response?.data ?? {
      success: false,
      message: 'Die Verbindung konnte nicht geprüft werden.',
    }
  } finally {
    testing.value = false
  }
}

const activate = async () => {
  activating.value = true
  Object.keys(errors).forEach(key => delete errors[key])

  try {
    const { data } = await axios.post(route('settings.inkasso.activate'), form)
    activatedSettings.value = data.settings
    step.value = 3
  } catch (error) {
    if (error.response?.status === 422) {
      Object.assign(
        errors,
        Object.fromEntries(
          Object.entries(error.response.data.errors ?? {}).map(([key, messages]) => [
            key,
            Array.isArray(messages) ? messages[0] : messages,
          ])
        )
      )
      step.value = 1
    }
  } finally {
    activating.value = false
  }
}
</script>
