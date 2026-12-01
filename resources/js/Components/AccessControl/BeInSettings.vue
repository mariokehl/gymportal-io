<template>
    <div class="space-y-6">
        <div class="bg-surface shadow-sm rounded-lg">
            <div class="px-4 py-5 sm:p-6">
                <h3 class="text-lg leading-6 font-semibold text-ink mb-4">
                    be-in-Zugangssystem
                </h3>
                <p class="text-sm text-ink-secondary mb-6">
                    Nutzen Sie be-in-Pods für den Zutritt, zeigt die Mitglieder-App statt des QR-Codes von gymportal.io
                    einen kurzlebigen be-in-Code an. Scans an den Pods werden automatisch als Check-in erfasst.
                </p>

                <!-- Status -->
                <div
                    v-if="state.configured"
                    class="bg-success-subtle border border-success-line rounded-lg p-4 mb-6"
                >
                    <div class="flex items-start">
                        <CheckCircle2 class="w-5 h-5 text-success mt-0.5 mr-2 flex-shrink-0" />
                        <div class="text-sm text-success-strong">
                            <p class="font-medium">be-in ist aktiv</p>
                            <p class="text-success mt-1">
                                Ihre Mitglieder sehen in der App den be-in-Code.
                            </p>
                            <p v-if="state.last_entry_at" class="text-success mt-1">
                                Letzter Scan: {{ formatDateTime(state.last_entry_at) }}
                            </p>
                        </div>
                    </div>
                </div>

                <div
                    v-if="state.configured && !state.webhook_registered"
                    class="bg-warning-subtle border border-warning-line rounded-lg p-4 mb-6"
                >
                    <div class="flex items-start">
                        <AlertTriangle class="w-5 h-5 text-warning mt-0.5 mr-2 flex-shrink-0" />
                        <p class="text-sm text-warning">
                            Der Webhook für Check-ins ist noch nicht eingerichtet. Scans werden erst danach als Check-in erfasst.
                            Speichern Sie die Einstellungen erneut, um ihn einzurichten.
                        </p>
                    </div>
                </div>

                <!-- novalidate: the validity field steps in half minutes but accepts any two-decimal value;
                     UpdateBeInSettingsRequest validates the range and precision. -->
                <form class="space-y-6" novalidate @submit.prevent="saveSettings">
                    <div class="flex items-start">
                        <div class="flex items-center h-7">
                            <input
                                id="be_in_enabled"
                                v-model="form.enabled"
                                type="checkbox"
                                class="h-4 w-4 text-brand-ink border-line-strong rounded"
                            />
                        </div>
                        <div class="ml-3">
                            <label for="be_in_enabled" class="text-sm font-medium text-ink-secondary">
                                be-in-Code statt eigenem QR-Code ausgeben
                            </label>
                            <p class="text-xs text-ink-muted mt-1">
                                Ihre Scanner von gymportal.io erkennen den be-in-Code nicht. Aktivieren Sie die Option erst,
                                wenn Ihre be-in-Pods eingerichtet sind.
                            </p>
                        </div>
                    </div>

                    <div v-if="form.enabled" class="ml-7 space-y-4">
                        <div>
                            <label for="be-in-api-key" class="block text-sm font-medium text-ink-secondary mb-1">
                                API-Schlüssel
                            </label>
                            <div class="flex gap-2">
                                <input
                                    id="be-in-api-key"
                                    v-model="form.api_key"
                                    type="password"
                                    autocomplete="off"
                                    :placeholder="state.has_api_key ? 'Hinterlegt – nur bei Änderung eingeben' : 'Von be-in erhaltener Schlüssel'"
                                    class="field block w-full px-3 py-1.5"
                                />
                                <button
                                    type="button"
                                    :disabled="isBusy || (!form.api_key && !state.has_api_key)"
                                    class="bg-surface hover:bg-surface-muted text-ink-secondary font-medium py-1.5 px-3 rounded-md border border-line-strong disabled:opacity-50 whitespace-nowrap"
                                    @click="loadLocations"
                                >
                                    {{ isLoadingLocations ? 'Verbinde...' : 'Verbindung prüfen' }}
                                </button>
                            </div>
                            <p class="mt-1 text-xs text-ink-muted">
                                Den Schlüssel erhalten Sie vom be-in-Support. Er wird verschlüsselt gespeichert.
                            </p>
                        </div>

                        <div>
                            <label for="be-in-location" class="block text-sm font-medium text-ink-secondary mb-1">
                                Standort
                            </label>
                            <select
                                v-if="locations.length"
                                id="be-in-location"
                                v-model="form.location_id"
                                class="field block w-full px-3 py-1.5"
                            >
                                <option value="" disabled>Bitte wählen</option>
                                <option v-for="location in locations" :key="location.id" :value="location.id">
                                    {{ location.name || location.id }}
                                </option>
                            </select>
                            <input
                                v-else
                                id="be-in-location"
                                v-model.trim="form.location_id"
                                type="text"
                                autocomplete="off"
                                placeholder="z. B. 46910cc3-ab41-4b80-b4a7-94dab9f1b795"
                                class="field block w-full px-3 py-1.5 font-mono text-sm"
                            />
                            <p v-if="!locations.length" class="mt-1 text-xs text-ink-muted">
                                Liefert be-in keine Standortliste, tragen Sie die Standort-ID ein, die Sie von be-in erhalten haben.
                                Beim Speichern wird sie mit einem Test-Code geprüft.
                            </p>
                        </div>

                        <div v-if="podOptions.length">
                            <label for="be-in-pod" class="block text-sm font-medium text-ink-secondary mb-1">
                                Pod (optional)
                            </label>
                            <select id="be-in-pod" v-model="form.pod_id" class="field block w-full px-3 py-1.5">
                                <option value="">Alle Pods des Standorts</option>
                                <option v-for="pod in podOptions" :key="pod.id" :value="pod.id">
                                    {{ pod.name || pod.id }}
                                </option>
                            </select>
                        </div>

                        <div>
                            <label for="be-in-validity" class="block text-sm font-medium text-ink-secondary mb-1">
                                Gültigkeit eines Codes (Minuten)
                            </label>
                            <div class="flex items-center gap-3">
                                <input
                                    id="be-in-validity"
                                    v-model.number="form.validity_minutes"
                                    type="number"
                                    min="0.5"
                                    max="60"
                                    step="0.5"
                                    placeholder="5"
                                    class="field block w-32 px-3 py-1.5 tabular-nums"
                                />
                                <span v-if="validityLabel" class="text-sm text-ink-muted tabular-nums">= {{ validityLabel }}</span>
                            </div>
                            <p class="mt-1 text-xs text-ink-muted">
                                0,01 bis 60 Minuten, z. B. 0,5 für 30 Sekunden. Leer lassen für den Standard von be-in (5 Minuten).
                                Kurze Zeiten erschweren die Weitergabe. Gesperrte Mitglieder können einen bereits angezeigten Code
                                bis zu seinem Ablauf noch nutzen.
                            </p>
                        </div>
                    </div>

                    <div class="flex flex-wrap justify-between gap-3">
                        <div>
                            <button
                                v-if="state.has_api_key"
                                type="button"
                                :disabled="isBusy"
                                class="text-sm text-ink-secondary hover:text-danger-strong disabled:opacity-50"
                                @click="removeIntegration"
                            >
                                Anbindung entfernen
                            </button>
                        </div>
                        <button
                            type="submit"
                            :disabled="isBusy"
                            class="bg-brand hover:bg-brand-strong text-white font-medium py-2 px-4 rounded-md disabled:opacity-50"
                        >
                            {{ isSaving ? 'Speichern...' : 'Speichern' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed } from 'vue'
import { AlertTriangle, CheckCircle2 } from '@lucide/vue'

const props = defineProps({
    beIn: {
        type: Object,
        default: () => ({
            enabled: false,
            configured: false,
            has_api_key: false,
            location_id: null,
            pod_id: null,
            validity_minutes: null,
            webhook_registered: false,
            last_entry_at: null,
        }),
    },
})

const emit = defineEmits(['success', 'error', 'change'])

const state = ref({ ...props.beIn })

const form = ref({
    enabled: props.beIn.enabled,
    api_key: '',
    location_id: props.beIn.location_id ?? '',
    pod_id: props.beIn.pod_id ?? '',
    validity_minutes: props.beIn.validity_minutes ?? '',
})

const locations = ref([])
const pods = ref([])
const isSaving = ref(false)
const isBusy = ref(false)
const isLoadingLocations = ref(false)

const podOptions = computed(() =>
    pods.value.filter((pod) => !pod.location_id || pod.location_id === form.value.location_id),
)

// Spell out the lifetime, e.g. 0.5 -> "30 Sekunden", 2.5 -> "2 Min. 30 Sek.".
const validityLabel = computed(() => {
    const raw = form.value.validity_minutes
    if (raw === '' || raw === null) {
        return '5 Minuten (Standard)'
    }
    const minutes = Number(raw)
    if (!(minutes > 0)) {
        return ''
    }
    const total = Math.ceil(minutes * 60)
    const mins = Math.floor(total / 60)
    const secs = total % 60
    if (mins === 0) {
        return `${secs} Sekunden`
    }
    return secs ? `${mins} Min. ${secs} Sek.` : `${mins} Minuten`
})

const formatDateTime = (value) => (value ? new Date(value).toLocaleString('de-DE') : '')

const applyState = (beIn) => {
    state.value = beIn
    form.value.enabled = beIn.enabled
    form.value.location_id = beIn.location_id ?? ''
    form.value.pod_id = beIn.pod_id ?? ''
    form.value.validity_minutes = beIn.validity_minutes ?? ''
    form.value.api_key = ''
    emit('change', beIn)
}

const loadLocations = async () => {
    isBusy.value = true
    isLoadingLocations.value = true
    try {
        const response = await axios.post(route('access-control.be-in-settings.locations'), {
            api_key: form.value.api_key || null,
        })
        locations.value = response.data.locations ?? []
        pods.value = response.data.pods ?? []

        // A stored id missing from the list stays selectable.
        if (form.value.location_id && locations.value.length
            && !locations.value.some((location) => location.id === form.value.location_id)) {
            locations.value.unshift({ id: form.value.location_id, name: form.value.location_id })
        }

        if (locations.value.length === 1 && !form.value.location_id) {
            form.value.location_id = locations.value[0].id
        }

        emit('success', locations.value.length
            ? 'Verbindung zu be-in erfolgreich.'
            : 'Verbindung erfolgreich. be-in liefert keine Standortliste – bitte tragen Sie die Standort-ID ein.')
    } catch (error) {
        emit('error', error.response?.data?.message || 'Die Verbindung zu be-in ist fehlgeschlagen.')
    } finally {
        isBusy.value = false
        isLoadingLocations.value = false
    }
}

const saveSettings = async () => {
    isBusy.value = true
    isSaving.value = true
    try {
        const response = await axios.put(route('access-control.be-in-settings.update'), {
            enabled: form.value.enabled,
            api_key: form.value.api_key || null,
            location_id: form.value.location_id || null,
            pod_id: form.value.pod_id || null,
            // Empty leaves the lifetime to be-in (5 minutes).
            validity_minutes: form.value.validity_minutes === '' || form.value.validity_minutes === null
                ? null
                : form.value.validity_minutes,
        })
        applyState(response.data.beIn)
        emit('success', response.data.message || 'Die Einstellungen wurden gespeichert.')
    } catch (error) {
        emit('error', error.response?.data?.message || 'Fehler beim Speichern der Einstellungen.')
    } finally {
        isBusy.value = false
        isSaving.value = false
    }
}

const removeIntegration = async () => {
    if (!window.confirm('be-in-Anbindung wirklich entfernen? Ihre Mitglieder erhalten dann wieder den QR-Code von gymportal.io.')) {
        return
    }
    isBusy.value = true
    try {
        const response = await axios.delete(route('access-control.be-in-settings.destroy'))
        locations.value = []
        pods.value = []
        applyState(response.data.beIn)
        emit('success', response.data.message || 'Die Anbindung wurde entfernt.')
    } catch (error) {
        emit('error', error.response?.data?.message || 'Fehler beim Entfernen der Anbindung.')
    } finally {
        isBusy.value = false
    }
}
</script>
