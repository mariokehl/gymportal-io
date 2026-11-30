<!-- InkassoSettingsWidget.vue -->
<template>
    <div class="space-y-6">
        <!-- Header -->
        <div class="bg-surface rounded-lg shadow-sm p-6 flex flex-wrap items-end gap-6">
            <div class="flex-1 min-w-[280px]">
                <div class="text-lg font-semibold text-ink">Inkasso</div>
                <div class="text-sm text-ink-muted mt-0.5">
                    Inkassopartner, Übergaberegeln, Mahnstufen und Gebühren
                </div>
            </div>
        </div>

        <!-- Partner not active: selection cards -->
        <div v-if="!settings.active" class="space-y-5">
            <div class="flex gap-3 p-4 rounded-lg bg-info-subtle border border-info-line text-info-strong">
                <div class="text-sm">
                    <div class="font-semibold">Kein Inkassopartner aktiv</div>
                    <div>
                        Solange kein Partner aktiv ist, können keine Inkassofälle übertragen werden.
                        Aktivieren Sie einen Partner, um Inkassoläufe zu starten.
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
                <div class="bg-surface rounded-lg shadow-sm p-6 flex flex-col gap-3.5 border border-brand-line">
                    <div class="flex items-center gap-3.5">
                        <div class="w-11 h-11 rounded-lg bg-inverse text-white flex items-center justify-center font-bold">
                            DG
                        </div>
                        <div>
                            <div class="text-lg font-semibold text-ink">DIAGONAL Inkasso</div>
                            <div class="text-sm text-ink-muted">Forderungsmanagement · DIAGONAL Gruppe</div>
                        </div>
                    </div>
                    <p class="text-sm text-ink-secondary">
                        Modernes Forderungsmanagement mit empathischer Schuldneransprache. Automatisierte
                        Übergabe offener Forderungen, laufende Statusrückmeldungen im Mitgliederkonto.
                    </p>
                    <div class="flex flex-col gap-1.5 text-xs text-ink-muted">
                        <div>· Automatisierte Übergabe aus dem Inkassolauf</div>
                        <div>· Statusrückmeldungen und Zahlungseingänge je Akte</div>
                        <div>· Einrichtung mit Mandanten-ID, Benutzername und Passwort</div>
                    </div>
                    <button
                        type="button"
                        class="mt-auto px-4 py-2.5 bg-brand text-white rounded-lg text-sm font-medium hover:bg-brand-strong transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
                        @click="showSetup = true"
                    >
                        Jetzt aktivieren
                    </button>
                </div>

                <div class="bg-surface rounded-lg shadow-sm p-6 flex flex-col gap-3.5">
                    <div class="flex items-center gap-3.5">
                        <div class="w-11 h-11 rounded-lg bg-fill-strong text-ink-muted flex items-center justify-center font-bold">
                            –
                        </div>
                        <div>
                            <div class="text-lg font-semibold text-ink-secondary">Weitere Inkassopartner</div>
                            <div class="text-sm text-ink-muted">Bald verfügbar</div>
                        </div>
                    </div>
                    <p class="text-sm text-ink-muted">
                        Zusätzliche Partnerintegrationen folgen. Für Partner ohne Integration steht das
                        manuelle Verfahren über den Detailexport eines Inkassolaufs zur Verfügung.
                    </p>
                    <div class="mt-auto px-4 py-2.5 bg-fill text-ink-muted rounded-lg text-sm font-medium text-center cursor-not-allowed">
                        Nicht verfügbar
                    </div>
                </div>
            </div>
        </div>

        <!-- Partner active: full configuration -->
        <div v-else class="space-y-5">
            <div class="flex flex-wrap gap-3 p-4 rounded-lg bg-success-subtle border border-success-line items-center justify-between">
                <div class="flex gap-3 items-center">
                    <CheckCircle2 class="w-5 h-5 text-success flex-none" />
                    <div class="text-success-strong text-sm">
                        <div class="font-semibold flex items-center gap-2">
                            DIAGONAL Inkasso aktiv
                            <span v-if="settings.sandbox" class="px-2 py-0.5 rounded-full bg-warning-soft text-warning-strong text-xs font-semibold">
                                Testumgebung
                            </span>
                        </div>
                        <div>
                            <template v-if="settings.activated_at">Aktiviert am {{ formatDate(settings.activated_at) }} · </template>
                            Mandanten-ID {{ settings.tenant_id }}
                        </div>
                    </div>
                </div>
                <Link :href="route('finances.inkasso.index')" class="text-sm text-success-strong font-semibold hover:underline whitespace-nowrap">
                    Zu den Inkassoläufen →
                </Link>
            </div>

            <!-- Interface credentials -->
            <div class="bg-surface rounded-lg shadow-sm p-6">
                <div class="text-lg font-semibold text-ink mb-1">Stammdaten der Schnittstelle</div>
                <div class="text-sm text-ink-muted mb-5">
                    Diese Daten erhalten Sie von DIAGONAL. Sie gelten für diese Organisation.
                </div>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                    <div>
                        <label class="block text-sm font-medium text-ink-secondary mb-1.5">Mandanten-ID</label>
                        <input v-model="form.tenant_id" type="text" class="field w-full px-3 py-2.5" >
                        <p v-if="errors.tenant_id" class="mt-1 text-sm text-danger">{{ errors.tenant_id }}</p>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-ink-secondary mb-1.5">Gläubigernummer</label>
                        <input v-model="form.client_number" type="text" maxlength="5" class="field w-full px-3 py-2.5" >
                        <p class="text-xs text-ink-muted mt-1.5">Genau 5 Zeichen, von DIAGONAL vergeben.</p>
                        <p v-if="errors.client_number" class="mt-1 text-sm text-danger">{{ errors.client_number }}</p>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-ink-secondary mb-1.5">Benutzername</label>
                        <input v-model="form.username" type="text" class="field w-full px-3 py-2.5" >
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-ink-secondary mb-1.5">Passwort</label>
                        <input
                            v-model="form.password"
                            type="password"
                            :placeholder="settings.has_password ? '•••••••••• (gespeichert)' : ''"
                            autocomplete="new-password"
                            class="field w-full px-3 py-2.5"
                        >
                        <p class="text-xs text-ink-muted mt-1.5">Verschlüsselt gespeichert. Zum Ändern neu eingeben.</p>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-ink-secondary mb-1.5">Gläubigername auf der Akte</label>
                        <input v-model="form.creditor_name" type="text" class="field w-full px-3 py-2.5" >
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-ink-secondary mb-1.5">Ansprechpartner beim Studio</label>
                        <input v-model="form.contact" type="text" class="field w-full px-3 py-2.5" >
                    </div>
                </div>
                <div class="mt-5 flex flex-wrap items-center gap-x-4 gap-y-3">
                    <button
                        type="button"
                        :disabled="testing"
                        class="px-4 py-2.5 bg-surface border border-line-strong text-ink-secondary rounded-lg text-sm font-medium hover:bg-surface-muted transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
                        @click="testConnection"
                    >
                        {{ testing ? 'Verbindung wird geprüft …' : 'Verbindung testen' }}
                    </button>
                    <label class="flex items-center gap-2 text-sm text-ink-secondary cursor-pointer">
                        <input
                            v-model="form.sandbox"
                            type="checkbox"
                            class="w-4 h-4 rounded border-line-strong text-brand-ink"
                        >
                        Testumgebung verwenden
                    </label>
                    <span v-if="testResult" :class="testResult.success ? 'text-success' : 'text-danger'" class="text-sm">
                        {{ testResult.message }}
                    </span>
                </div>
                <p class="text-xs text-ink-muted mt-2">
                    Ist die Option aktiv, gehen alle Anfragen an das DIAGONAL-Testsystem. Es werden keine
                    echten Akten angelegt. Zum Übernehmen die Einstellungen speichern.
                </p>
            </div>

            <!-- Handover rules -->
            <div class="bg-surface rounded-lg shadow-sm p-6 space-y-5">
                <div>
                    <div class="text-lg font-semibold text-ink">Übergabe &amp; Rückläufe</div>
                    <div class="text-sm text-ink-muted">
                        Regelt, welche Forderungen übergeben werden und was bei Rückmeldungen des Partners passiert.
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                    <div>
                        <label class="block text-sm font-medium text-ink-secondary mb-1.5">Mindestbetrag für Übergabe</label>
                        <input v-model="form.min_amount" type="number" step="0.01" min="0" class="field w-full px-3 py-2.5" >
                        <p class="text-xs text-ink-muted mt-1.5">Akten unter diesem Betrag werden vom Partner abgelehnt.</p>
                        <p v-if="errors.min_amount" class="mt-1 text-sm text-danger">{{ errors.min_amount }}</p>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-ink-secondary mb-1.5">Minderjährige Mitglieder</label>
                        <ToggleRow v-model="form.include_minors" label="In Inkassoläufe einbeziehen" />
                    </div>
                </div>

                <div>
                    <div class="text-sm font-medium text-ink-secondary mb-2.5">Umgang mit Restforderungen bei Ablehnung</div>
                    <div class="flex flex-col gap-2.5">
                        <RadioCard
                            :selected="form.residual_handling === 'always_write_off'"
                            title="Immer ausbuchen"
                            description="Alle verbleibenden unbezahlten Forderungen werden automatisch ausgebucht, sobald der Partner einen Fall als abgelehnt oder zurückgebucht markiert. Empfohlen."
                            @select="form.residual_handling = 'always_write_off'"
                        />
                        <RadioCard
                            :selected="form.residual_handling === 'partner_decision'"
                            title="Nach Entscheidung des Inkassopartners"
                            description="Verbleibende Forderungen werden nur ausgebucht, wenn DIAGONAL dies in der Rückmeldung angibt."
                            @select="form.residual_handling = 'partner_decision'"
                        />
                    </div>
                </div>

                <div>
                    <div class="text-sm font-medium text-ink-secondary mb-2.5">Automatische Übermittlung bei Forderungsrückgaben</div>
                    <ToggleRow
                        v-model="form.auto_resubmit"
                        label="Zurückgegebene Forderungen automatisch erneut an DIAGONAL übermitteln"
                    />
                </div>
            </div>

            <!-- Dunning levels -->
            <div class="bg-surface rounded-lg shadow-sm p-6">
                <div class="text-lg font-semibold text-ink mb-1">Mahnstufen &amp; Gebühren</div>
                <div class="text-sm text-ink-muted mb-4">
                    Stufe 4 ist die Inkassoübergabe. Solange ein Mitglied im Inkasso ist, bleibt die Mahnstufe unverändert.
                    Die Zahlungsfrist erscheint als Datum in der E-Mail der jeweiligen Stufe.
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full border border-line rounded-lg overflow-hidden">
                        <thead class="bg-surface-muted">
                            <tr>
                                <th class="text-left px-4 py-2.5 text-xs font-medium uppercase tracking-wider text-ink-muted">Stufe</th>
                                <th class="text-left px-3 py-2.5 text-xs font-medium uppercase tracking-wider text-ink-muted">Auslöser</th>
                                <th class="text-left px-3 py-2.5 text-xs font-medium uppercase tracking-wider text-ink-muted">Gebühr</th>
                                <th class="text-left px-3 py-2.5 text-xs font-medium uppercase tracking-wider text-ink-muted">Zahlungsfrist</th>
                                <th class="text-left px-4 py-2.5 text-xs font-medium uppercase tracking-wider text-ink-muted">Wirkung</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(level, index) in form.levels" :key="level.level" class="border-t border-line-subtle">
                                <td class="px-4 py-3 text-sm font-semibold text-ink">
                                    {{ level.level === 4 ? 'Stufe 4 · Inkasso' : `Stufe ${level.level}` }}
                                </td>
                                <td class="px-3 py-3">
                                    <div class="flex items-center gap-2">
                                        <input
                                            v-if="level.level === 4"
                                            value="manuell über Inkassolauf"
                                            type="text"
                                            readonly
                                            class="field w-48 px-2.5 py-1.5"
                                        >
                                        <template v-else>
                                            <input
                                                v-model.number="form.levels[index].trigger_days"
                                                type="number"
                                                min="0"
                                                class="field w-20 px-2.5 py-1.5"
                                            >
                                            <span class="text-sm text-ink-muted">
                                                {{ level.level === 1 ? 'Tage nach Fälligkeit' : `Tage nach Stufe ${level.level - 1}` }}
                                            </span>
                                        </template>
                                    </div>
                                </td>
                                <td class="px-3 py-3">
                                    <input
                                        v-if="level.level === 4 || level.level === 1"
                                        :value="level.level === 4 ? '–' : 'keine'"
                                        type="text"
                                        readonly
                                        class="field w-28 px-2.5 py-1.5"
                                    >
                                    <input
                                        v-else
                                        v-model.number="form.levels[index].fee"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        class="field w-28 px-2.5 py-1.5"
                                    >
                                </td>
                                <td class="px-3 py-3">
                                    <div class="flex items-center gap-2">
                                        <input
                                            v-if="level.level === 4"
                                            value="–"
                                            type="text"
                                            readonly
                                            class="field w-20 px-2.5 py-1.5"
                                        >
                                        <template v-else>
                                            <input
                                                v-model.number="form.levels[index].payment_period_days"
                                                type="number"
                                                min="1"
                                                max="365"
                                                class="field w-20 px-2.5 py-1.5"
                                            >
                                            <span class="text-sm text-ink-muted">Tage</span>
                                        </template>
                                    </div>
                                </td>
                                <td class="px-4 py-3 text-sm text-ink-muted">{{ level.effect }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-5 mt-5">
                    <div>
                        <label class="block text-sm font-medium text-ink-muted mb-1.5">Übergabepauschale Inkasso</label>
                        <input
                            value="Wird automatisch von DIAGONAL erhoben"
                            type="text"
                            disabled
                            class="field w-full px-3 py-2.5"
                        >
                        <p class="text-xs text-ink-muted mt-1.5">Abrechnung direkt mit dem Mitglied und nicht als eigene Forderung.</p>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-ink-secondary mb-1.5">Verzugszinsen p. a. (%)</label>
                        <input v-model="form.default_interest_rate" type="number" step="0.01" min="0" max="100" class="field w-full px-3 py-2.5" >
                        <p class="text-xs text-ink-muted mt-1.5">Berechnung durch den Partner ab Übergabedatum.</p>
                    </div>
                </div>
            </div>

            <div class="flex justify-end gap-2.5">
                <button
                    type="button"
                    class="px-4 py-2.5 bg-surface border border-line-strong text-ink-secondary rounded-lg text-sm font-medium hover:bg-surface-muted transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
                    @click="deactivate"
                >
                    Inkassopartner deaktivieren
                </button>
                <button
                    type="button"
                    :disabled="saving"
                    class="px-5 py-2.5 bg-brand text-white rounded-lg text-sm font-medium hover:bg-brand-strong transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
                    @click="save"
                >
                    {{ saving ? 'Speichert …' : 'Speichern' }}
                </button>
            </div>
        </div>

        <InkassoSetupWizard
            v-if="showSetup"
            @close="showSetup = false"
            @activated="onActivated"
        />
    </div>
</template>

<script setup>
import { reactive, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { CheckCircle2 } from '@lucide/vue'
import InkassoSetupWizard from '@/Components/Inkasso/InkassoSetupWizard.vue'
import ToggleRow from '@/Components/Inkasso/ToggleRow.vue'
import RadioCard from '@/Components/Inkasso/RadioCard.vue'
import { formatDate } from '@/utils/formatters'

const DEFAULT_PAYMENT_PERIOD_DAYS = 14

const props = defineProps({
    currentGym: { type: Object, required: true },
})

const emit = defineEmits(['success', 'error'])

// `inkasso` is the sanitised accessor; the raw column is hidden server-side.
const settings = ref(props.currentGym.inkasso ?? { active: false })
const showSetup = ref(false)
const saving = ref(false)
const testing = ref(false)
const testResult = ref(null)
const errors = reactive({})

const form = reactive(buildForm(settings.value))

function buildForm(source) {
    return {
        tenant_id: source.tenant_id ?? '',
        client_number: source.client_number ?? '',
        username: source.username ?? '',
        // Empty means "keep the stored password".
        password: '',
        sandbox: Boolean(source.sandbox),
        creditor_name: source.creditor_name ?? '',
        contact: source.contact ?? '',
        min_amount: Number(source.min_amount ?? 10),
        include_minors: Boolean(source.include_minors),
        residual_handling: source.residual_handling ?? 'always_write_off',
        auto_resubmit: Boolean(source.auto_resubmit ?? true),
        // DIAGONAL charges the handover flat fee itself, so the studio never
        // books one. Kept in the payload because the API still expects it.
        handover_flat_fee: 0,
        default_interest_rate: Number(source.default_interest_rate ?? 5),
        // Settings saved before the payment period existed carry no value;
        // show the default so the field is never blank.
        levels: (source.levels ?? []).map(level => ({
            ...level,
            // The reminder is a courtesy notice and never carries a fee.
            fee: level.level === 1 ? 0 : level.fee,
            payment_period_days: level.level === 4
                ? null
                : (level.payment_period_days ?? DEFAULT_PAYMENT_PERIOD_DAYS),
        })),
    }
}

const applySettings = next => {
    settings.value = next
    Object.assign(form, buildForm(next))
}

const load = async () => {
    try {
        const { data } = await axios.get(route('settings.inkasso.index'))
        applySettings(data.settings)
    } catch {
        emit('error', 'Inkasso-Einstellungen konnten nicht geladen werden.')
    }
}

const save = async () => {
    saving.value = true
    Object.keys(errors).forEach(key => delete errors[key])

    try {
        const { data } = await axios.put(route('settings.inkasso.update'), form)
        applySettings(data.settings)
        emit('success', data.message)
    } catch (error) {
        if (error.response?.status === 422) {
            Object.assign(errors, flattenErrors(error.response.data.errors))
            emit('error', 'Bitte prüfen Sie die markierten Felder.')
        } else {
            emit('error', 'Die Inkasso-Einstellungen konnten nicht gespeichert werden.')
        }
    } finally {
        saving.value = false
    }
}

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

const deactivate = async () => {
    if (!confirm('Inkassopartner wirklich deaktivieren? Es können dann keine neuen Fälle übertragen werden.')) {
        return
    }

    try {
        const { data } = await axios.post(route('settings.inkasso.deactivate'))
        applySettings(data.settings)
        emit('success', data.message)
    } catch {
        emit('error', 'Der Inkassopartner konnte nicht deaktiviert werden.')
    }
}

const onActivated = next => {
    showSetup.value = false
    applySettings(next)
    emit('success', 'DIAGONAL Inkasso aktiviert.')
}

// Laravel returns nested keys such as "levels.0.fee"; keep the first message per field.
function flattenErrors(source) {
    return Object.fromEntries(
        Object.entries(source ?? {}).map(([key, messages]) => [key, Array.isArray(messages) ? messages[0] : messages])
    )
}

load()
</script>
