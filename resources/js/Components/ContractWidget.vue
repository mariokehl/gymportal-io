<!-- ContractWidget.vue -->
<template>
    <div class="contract-widget space-y-8">
        <!-- Header with gym info -->
        <div class="bg-surface shadow-sm rounded-lg p-6">
            <div class="flex items-center justify-between">
                <div>
                    <h2 class="text-2xl font-bold text-ink tabular-nums">{{ currentGym.name }}</h2>
                    <p class="text-ink-secondary">Konfiguriere das Registrierungs-Widget für dein Fitnessstudio</p>
                </div>
                <div class="flex items-center space-x-2">
                    <div class="flex items-center">
                        <div :class="[
                            'w-3 h-3 rounded-full mr-2',
                            settings.widget_enabled ? 'bg-success-solid' : 'bg-gray-400'
                        ]"></div>
                        <span class="text-sm text-ink-secondary">
                            {{ settings.widget_enabled ? 'Aktiviert' : 'Deaktiviert' }}
                        </span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Widget Configuration -->
        <div class="bg-surface rounded-lg shadow p-6 mb-6">
            <div class="flex items-center justify-between mb-4">
                <div class="flex items-center">
                    <component :is="Settings" class="w-6 h-6 text-brand-ink mr-3" />
                    <h3 class="text-xl font-semibold text-ink">Widget-Einstellungen</h3>
                </div>
            </div>

            <form @submit.prevent="saveWidgetConfig" class="space-y-6">
                <!-- Enable/disable widget -->
                <div class="flex items-center justify-between p-4 bg-surface-muted rounded-lg">
                    <div>
                        <h4 class="text-sm font-medium text-ink">Widget aktivieren</h4>
                        <p class="text-sm text-ink-muted">Macht das Widget auf deiner Website verfügbar</p>
                    </div>
                    <div class="relative inline-block w-11 h-5">
                        <input v-model="settings.widget_enabled" id="switch-component-blue" type="checkbox" role="switch" aria-label="Online-Widget aktivieren" class="peer appearance-none w-11 h-5 bg-slate-100 rounded-full checked:bg-brand cursor-pointer transition-colors duration-300" />
                        <label for="switch-component-blue" class="absolute top-0 left-0 w-5 h-5 bg-surface rounded-full border border-slate-300 shadow-sm transition-transform duration-300 peer-checked:translate-x-6 peer-checked:border-brand cursor-pointer"></label>
                    </div>
                </div>

                <!-- Colors -->
                <div>
                    <h4 class="text-lg font-semibold text-ink mb-4 flex items-center">
                        <component :is="Palette" class="w-5 h-5 mr-2" />
                        Farben
                    </h4>
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label for="contract-widget-settings-colors-primary" class="block text-sm font-medium text-ink-secondary mb-2">Primärfarbe</label>
                            <div class="flex items-center space-x-3">
                                <input id="contract-widget-settings-colors-primary"
                                    type="color"
                                    v-model="settings.colors.primary"
                                    class="w-12 h-10 rounded border border-line-strong cursor-pointer"
                                >
                                <input
                                    type="text"
                                    v-model="settings.colors.primary"
                                    class="field flex-1 px-3 py-2"
                                    aria-label="Primärfarbe als Hex-Wert"
                                >
                            </div>
                        </div>
                        <div>
                            <label for="contract-widget-settings-colors-secondary" class="block text-sm font-medium text-ink-secondary mb-2">Sekundärfarbe</label>
                            <div class="flex items-center space-x-3">
                                <input id="contract-widget-settings-colors-secondary"
                                    type="color"
                                    v-model="settings.colors.secondary"
                                    class="w-12 h-10 rounded border border-line-strong cursor-pointer"
                                >
                                <input
                                    type="text"
                                    v-model="settings.colors.secondary"
                                    class="field flex-1 px-3 py-2"
                                    aria-label="Sekundärfarbe als Hex-Wert"
                                >
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Texts -->
                <div>
                    <h4 class="text-lg font-semibold text-ink mb-4 flex items-center">
                        <component :is="Type" class="w-5 h-5 mr-2" />
                        Texte
                    </h4>
                    <div class="space-y-4">
                        <div>
                            <label for="contract-widget-settings-texts-title" class="block text-sm font-medium text-ink-secondary mb-2">Widget-Titel</label>
                            <input id="contract-widget-settings-texts-title"
                                type="text"
                                v-model="settings.texts.title"
                                class="field w-full px-3 py-2"
                                placeholder="z.B. Wähle deinen Tarif"
                            >
                        </div>
                        <div>
                            <label for="contract-widget-settings-texts-welcome-message" class="block text-sm font-medium text-ink-secondary mb-2">Willkommensnachricht</label>
                            <textarea id="contract-widget-settings-texts-welcome-message"
                                v-model="settings.texts.welcome_message"
                                rows="3"
                                class="field w-full px-3 py-2"
                                placeholder="z.B. Willkommen bei unserem Fitnessstudio..."
                            ></textarea>
                        </div>
                    </div>
                </div>

                <!-- Plan selection -->
                <div>
                    <h4 class="text-lg font-semibold text-ink mb-4 flex items-center">
                        <component :is="ListOrdered" class="w-5 h-5 mr-2" />
                        Vertragsauswahl
                    </h4>
                    <p class="text-sm text-ink-muted mb-4">
                        Wähle bis zu 3 Verträge aus und bestimme ihre Anzeigereihenfolge im Widget
                    </p>

                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                        <!-- Available plans -->
                        <div>
                            <h5 class="text-sm font-medium text-ink-secondary mb-3">Verfügbare Verträge</h5>
                            <div class="bg-surface-muted rounded-lg p-4 min-h-[200px]">
                                <!-- Loading State -->
                                <div v-if="contractsLoading" class="text-center py-8">
                                    <div class="inline-block animate-spin rounded-full h-6 w-6 border-b-2 border-brand"></div>
                                    <p class="mt-2 text-sm text-ink-secondary">Verträge werden geladen...</p>
                                </div>

                                <!-- Empty State -->
                                <div v-else-if="availableContracts.length === 0" class="text-center text-ink-muted py-8">
                                    <component :is="Package" class="w-8 h-8 mx-auto mb-2" />
                                    <p class="text-sm">Keine Verträge verfügbar</p>
                                    <button @click="loadAvailableContracts"
                                            class="mt-2 text-xs text-brand-ink hover:text-brand-ink-strong">
                                        Erneut versuchen
                                    </button>
                                </div>

                                <!-- Contracts List -->
                                <div v-else class="space-y-2">
                                    <div v-for="contract in availableContracts"
                                        :key="contract.id"
                                        @click="selectContract(contract)"
                                        :class="[
                                            'p-3 bg-surface rounded-md border cursor-pointer transition-all',
                                            isContractSelected(contract.id)
                                                ? 'border-line-strong bg-surface-muted cursor-not-allowed'
                                                : 'border-line hover:border-brand-line hover:shadow-sm'
                                        ]"
                                        :disabled="isContractSelected(contract.id) || selectedContracts.length >= 3">
                                        <div class="flex items-center justify-between">
                                            <div class="flex items-center">
                                                <input type="checkbox"
                                                    :aria-label="`${contract.name} im Widget anbieten`"
                                                    :checked="isContractSelected(contract.id)"
                                                    :disabled="!isContractSelected(contract.id) && selectedContracts.length >= 3"
                                                    class="mr-3 rounded border-line-strong text-brand-ink"
                                                    @click.stop="toggleContract(contract)">
                                                <div>
                                                    <p class="font-medium text-sm text-ink">{{ contract.name }}</p>
                                                    <p class="text-xs text-ink-muted">
                                                        {{ contract.formatted_price }} / {{ contract.billing_cycle_text || contract.billing_cycle }}
                                                    </p>
                                                </div>
                                            </div>
                                            <span v-if="contract.is_active" class="text-xs bg-success-soft text-success-strong px-2 py-1 rounded">
                                                Aktiv
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Selected plans -->
                        <div>
                            <div class="flex items-center justify-between mb-3">
                                <h5 class="text-sm font-medium text-ink-secondary">
                                    Ausgewählte Verträge ({{ selectedContracts.length }}/3)
                                </h5>
                                <button v-if="selectedContracts.length > 0"
                                        @click="clearSelection"
                                        class="text-xs text-ink-muted hover:text-ink">
                                    Alle entfernen
                                </button>
                            </div>
                            <div class="bg-brand-subtle rounded-lg p-4 min-h-[200px]">
                                <div v-if="selectedContracts.length === 0"
                                    class="text-center text-brand-ink py-8">
                                    <component :is="MousePointerClick" class="w-8 h-8 mx-auto mb-2" />
                                    <p class="text-sm">Wähle Verträge aus der linken Liste</p>
                                </div>

                                <draggable v-else
                                        v-model="selectedContracts"
                                        item-key="id"
                                        handle=".drag-handle"
                                        :animation="200"
                                        class="space-y-2">
                                    <template #item="{element, index}">
                                        <div class="p-3 bg-surface rounded-md border border-brand-line shadow-sm">
                                            <div class="flex items-center">
                                                <div class="drag-handle cursor-move mr-3 text-ink-muted hover:text-ink">
                                                    <component :is="GripVertical" class="w-5 h-5" />
                                                </div>
                                                <div class="flex items-center justify-between flex-1">
                                                    <div class="flex items-center">
                                                        <span class="inline-flex items-center justify-center w-6 h-6 bg-brand text-white text-xs font-bold rounded-full mr-3">
                                                            {{ index + 1 }}
                                                        </span>
                                                        <div>
                                                            <p class="font-medium text-sm text-ink">{{ element.name }}</p>
                                                            <p class="text-xs text-ink-muted">
                                                                {{ element.formatted_price }} / {{ element.billing_cycle_text || element.billing_cycle }}
                                                            </p>
                                                        </div>
                                                    </div>
                                                    <button @click="removeContract(element.id)"
                                                            type="button"
                                                            :aria-label="`${element.name} aus dem Widget entfernen`"
                                                            class="touch-target relative ml-3 text-ink-muted hover:text-danger-strong transition-colors">
                                                        <component :is="X" class="w-4 h-4" />
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    </template>
                                </draggable>

                                <!-- Hint -->
                                <div v-if="selectedContracts.length === 3"
                                    class="mt-3 p-2 bg-brand-soft rounded text-xs text-brand-ink-strong">
                                    <component :is="Info" class="w-3 h-3 inline mr-1" />
                                    Maximale Anzahl erreicht
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Additional options -->
                    <div class="mt-4 p-3 bg-surface-muted rounded-lg">
                        <label class="flex items-center justify-between cursor-pointer">
                            <div>
                                <span class="text-sm font-medium text-ink">Automatische Sortierung</span>
                                <p class="text-xs text-ink-muted">Verträge nach Preis aufsteigend sortieren</p>
                            </div>
                            <input type="checkbox"
                                v-model="settings.contracts.auto_sort"
                                class="rounded border-line-strong text-brand-ink">
                        </label>
                    </div>
                </div>

                <!-- Features -->
                <div>
                    <h4 class="text-lg font-semibold text-ink mb-4 flex items-center">
                        <component :is="ToggleLeft" class="w-5 h-5 mr-2" />
                        Funktionen
                    </h4>
                    <div class="space-y-3">
                        <label class="flex items-center justify-between p-3 bg-surface-muted rounded-lg cursor-pointer">
                            <div>
                                <span class="text-sm font-medium text-ink">Laufzeit-Auswahl</span>
                                <p class="text-xs text-ink-muted">12 Monate/Monatlich Auswahl anzeigen</p>
                            </div>
                            <input
                                type="checkbox"
                                v-model="settings.features.show_duration_selector"
                                class="rounded border-line-strong text-brand-ink"
                            >
                        </label>
                        <label class="flex items-center justify-between p-3 bg-surface-muted rounded-lg cursor-pointer">
                            <div>
                                <span class="text-sm font-medium text-ink">Fitness-Ziele</span>
                                <p class="text-xs text-ink-muted">Ziele-Auswahl im Formular</p>
                            </div>
                            <input
                                type="checkbox"
                                v-model="settings.features.show_goals_selection"
                                class="rounded border-line-strong text-brand-ink"
                            >
                        </label>
                        <label class="flex items-center justify-between p-3 bg-surface-muted rounded-lg cursor-pointer">
                            <div>
                                <span class="text-sm font-medium text-ink">Geburtsdatum erforderlich</span>
                                <p class="text-xs text-ink-muted">Pflichtfeld im Formular</p>
                            </div>
                            <input
                                type="checkbox"
                                v-model="settings.features.require_birth_date"
                                class="rounded border-line-strong text-brand-ink"
                            >
                        </label>
                        <label class="flex items-center justify-between p-3 bg-surface-muted rounded-lg">
                            <div>
                                <span class="text-sm font-medium text-ink">Mindestalter</span>
                                <p class="text-xs text-ink-muted">Erforderliches Mindestalter für den Online-Abschluss</p>
                            </div>
                            <input
                                type="number"
                                min="0"
                                max="120"
                                v-model.number="minAge"
                                class="field w-20"
                            >
                        </label>
                    </div>
                </div>

                <!-- Allowed domains -->
                <div>
                    <h4 class="text-lg font-semibold text-ink mb-4 flex items-center">
                        <component :is="ShieldCheck" class="w-5 h-5 mr-2" />
                        Erlaubte Domains
                    </h4>
                    <div class="space-y-3">
                        <label class="flex items-center justify-between p-3 bg-surface-muted rounded-lg cursor-pointer">
                            <div>
                                <span class="text-sm font-medium text-ink">Alle Domains zulassen (*)</span>
                                <p class="text-xs text-ink-muted">Das Widget kann auf jeder Website eingebunden werden</p>
                            </div>
                            <input
                                type="checkbox"
                                v-model="allowAllOrigins"
                                class="rounded border-line-strong text-brand-ink"
                            >
                        </label>
                        <div v-if="!allowAllOrigins" class="p-3 bg-surface-muted rounded-lg">
                            <label for="widget-allowed-origins" class="block text-sm font-medium text-ink">
                                Domains Ihrer Website
                            </label>
                            <p class="text-xs text-ink-muted mb-2">
                                Eine Domain pro Zeile, z. B. https://www.ihr-studio.de. Ohne Protokoll wird https:// verwendet.
                                Tragen Sie Varianten mit und ohne „www“ jeweils separat ein.
                            </p>
                            <textarea
                                id="widget-allowed-origins"
                                v-model="allowedOriginsText"
                                rows="4"
                                placeholder="https://www.ihr-studio.de"
                                class="field w-full font-mono"
                            ></textarea>
                        </div>
                        <div v-else class="p-2 bg-warning-subtle rounded text-xs text-warning-strong">
                            <component :is="Info" class="w-3 h-3 inline mr-1" />
                            Wir empfehlen, das Widget auf die Domains Ihrer Website zu beschränken.
                        </div>
                    </div>
                </div>

                <div class="pt-4 border-t border-line space-y-3">
                    <button
                        type="button"
                        @click="openWidgetPreview"
                        class="w-full flex items-center justify-center px-4 py-2 bg-gray-600 text-white rounded-md hover:bg-gray-700 transition-colors"
                    >
                        <component :is="ExternalLink" class="w-4 h-4 mr-2" />
                        Vorschau anzeigen
                    </button>
                    <button
                        type="submit"
                        :disabled="isSaving"
                        class="w-full flex items-center justify-center px-4 py-2 bg-brand text-white rounded-md hover:bg-brand-strong disabled:opacity-50 disabled:cursor-not-allowed transition-colors"
                    >
                        <component :is="Save" class="w-4 h-4 mr-2" />
                        {{ isSaving ? 'Speichern...' : 'Einstellungen speichern' }}
                    </button>
                </div>
            </form>
        </div>

        <!-- Integration Methods -->
        <div class="bg-surface rounded-lg shadow p-6 mb-6">
            <div class="flex items-center mb-4">
                <component :is="ToyBrick" class="w-6 h-6 text-brand-ink mr-3" />
                <h3 class="text-xl font-semibold text-ink">Integration-Methoden</h3>
            </div>

            <!-- Tab Navigation -->
            <div class="border-b border-line mb-6">
                <nav class="-mb-px flex space-x-8">
                    <button v-for="method in integrationMethods" :key="method.key"
                            @click="activeMethod = method.key"
                            :class="[
                                'py-2 px-1 border-b-2 font-medium text-sm',
                                activeMethod === method.key
                                    ? 'border-brand text-brand-ink'
                                    : 'border-transparent text-ink-muted hover:text-ink hover:border-line-strong'
                            ]">
                        <component :is="method.icon" class="w-4 h-4 mr-2 inline" />
                        {{ method.label }}
                    </button>
                </nav>
            </div>

            <!-- Script Integration -->
            <div v-if="activeMethod === 'script'" class="space-y-4">
                <div class="bg-brand-subtle border border-brand-line rounded-lg p-4">
                    <h4 class="font-medium text-brand-ink-strong mb-2">Script Integration (Empfohlen)</h4>
                    <p class="text-brand-ink-strong text-sm">Einfachste Integration - fügen Sie nur den Code in Ihre Website ein.</p>
                </div>

                <div>
                    <label class="block text-sm font-medium text-ink-secondary mb-2">
                        HTML-Code für Ihre Website:
                    </label>
                    <div class="relative">
                        <pre class="bg-inverse text-gray-100 p-4 rounded-lg overflow-x-auto text-sm">{{ scriptCode }}</pre>
                        <button @click="copyToClipboard(scriptCode)"
                                aria-label="Code kopieren"
                                class="absolute top-2 right-2 bg-gray-700 hover:bg-gray-600 text-white p-2 rounded text-xs">
                            <component :is="Copy" class="w-4 h-4" />
                        </button>
                    </div>
                </div>
            </div>

            <!-- iFrame Integration -->
            <div v-if="activeMethod === 'iframe'" class="space-y-4">
                <div class="bg-surface-muted border border-line rounded-md p-3 shadow-sm">
                    <div class="flex items-center">
                        <svg class="h-4 w-4 text-ink-muted mr-2" fill="currentColor" viewBox="0 0 20 20">
                            <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.28 7.22a.75.75 0 00-1.06 1.06L8.94 10l-1.72 1.72a.75.75 0 101.06 1.06L10 11.06l1.72 1.72a.75.75 0 101.06-1.06L11.06 10l1.72-1.72a.75.75 0 00-1.06-1.06L10 8.94 8.28 7.22z" clip-rule="evenodd"></path>
                        </svg>
                        <span class="text-sm text-ink-secondary">
                            Feature noch nicht implementiert - wird in Kürze verfügbar sein
                        </span>
                    </div>
                </div>

                <div class="bg-success-subtle border border-success-line rounded-lg p-4">
                    <h4 class="font-medium text-success-strong mb-2">iFrame Integration</h4>
                    <p class="text-success-strong text-sm">Vollständige Isolation - Widget läuft in eigenem Kontext.</p>
                </div>

                <div>
                    <label class="block text-sm font-medium text-ink-secondary mb-2">
                        iFrame-Code:
                    </label>
                    <div class="relative">
                        <pre class="bg-inverse text-gray-100 p-4 rounded-lg overflow-x-auto text-sm">{{ iframeCode }}</pre>
                        <button @click="copyToClipboard(iframeCode)"
                                aria-label="Code kopieren"
                                class="absolute top-2 right-2 bg-gray-700 hover:bg-gray-600 text-white p-2 rounded text-xs">
                            <component :is="Copy" class="w-4 h-4" />
                        </button>
                    </div>
                </div>
            </div>

            <!-- Web Component -->
            <div v-if="activeMethod === 'webcomponent'" class="space-y-4">
                <div class="bg-surface-muted border border-line rounded-md p-3 shadow-sm">
                    <div class="flex items-center">
                        <svg class="h-4 w-4 text-ink-muted mr-2" fill="currentColor" viewBox="0 0 20 20">
                            <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.28 7.22a.75.75 0 00-1.06 1.06L8.94 10l-1.72 1.72a.75.75 0 101.06 1.06L10 11.06l1.72 1.72a.75.75 0 101.06-1.06L11.06 10l1.72-1.72a.75.75 0 00-1.06-1.06L10 8.94 8.28 7.22z" clip-rule="evenodd"></path>
                        </svg>
                        <span class="text-sm text-ink-secondary">
                            Feature noch nicht implementiert - wird in Kürze verfügbar sein
                        </span>
                    </div>
                </div>

                <div class="bg-purple-50 border border-purple-200 rounded-lg p-4">
                    <h4 class="font-medium text-purple-900 mb-2">Web Component</h4>
                    <p class="text-purple-800 text-sm">Moderne, standardkonforme Integration für entwickleraffine Nutzer.</p>
                </div>

                <div>
                    <label class="block text-sm font-medium text-ink-secondary mb-2">
                        Web Component Code:
                    </label>
                    <div class="relative">
                        <pre class="bg-inverse text-gray-100 p-4 rounded-lg overflow-x-auto text-sm">{{ webComponentCode }}</pre>
                        <button @click="copyToClipboard(webComponentCode)"
                                aria-label="Code kopieren"
                                class="absolute top-2 right-2 bg-gray-700 hover:bg-gray-600 text-white p-2 rounded text-xs">
                            <component :is="Copy" class="w-4 h-4" />
                        </button>
                    </div>
                </div>
            </div>

            <!-- API Integration -->
            <div v-if="activeMethod === 'api'" class="space-y-4">
                <div class="bg-orange-50 border border-orange-200 rounded-lg p-4">
                    <h4 class="font-medium text-orange-900 mb-2">REST API</h4>
                    <p class="text-orange-800 text-sm">
                        Headless-Ansatz für maximale Flexibilität: Sie bauen Ihre eigene Oberfläche und rufen die API von Ihrem Server aus auf.
                        Lesende Endpunkte funktionieren mit dem Public oder dem Private Key, Vertragsabschlüsse nur mit dem Private Key.
                    </p>
                </div>

                <div v-if="missingLegalDocuments.length" class="bg-warning-subtle border border-warning-line rounded-lg p-4 text-sm text-warning-strong">
                    Hinterlegen Sie AGB, Widerrufsbelehrung und Datenschutzerklärung unter Einstellungen → Rechtliche Dokumente.
                    Es fehlen: {{ missingLegalDocuments.join(', ') }}. Ohne diese Texte kann der Vertragsabschluss nicht vollständig protokolliert werden.
                </div>

                <div class="space-y-4">
                    <div>
                        <label class="block text-sm font-medium text-ink-secondary mb-2">
                            Endpunkte:
                        </label>
                        <div class="relative">
                            <pre class="bg-inverse text-gray-100 p-4 rounded-lg overflow-x-auto text-sm">{{ apiEndpoints }}</pre>
                            <button @click="copyToClipboard(apiEndpoints)"
                                    aria-label="Code kopieren"
                                    class="absolute top-2 right-2 bg-gray-700 hover:bg-gray-600 text-white p-2 rounded text-xs">
                                <component :is="Copy" class="w-4 h-4" />
                            </button>
                        </div>
                    </div>

                    <div>
                        <label class="block text-sm font-medium text-ink-secondary mb-2">
                            Beispiel: Vertrag abschließen
                        </label>
                        <div class="relative">
                            <pre class="bg-inverse text-gray-100 p-4 rounded-lg overflow-x-auto text-sm">{{ contractExample }}</pre>
                            <button @click="copyToClipboard(contractExample)"
                                    aria-label="Code kopieren"
                                    class="absolute top-2 right-2 bg-gray-700 hover:bg-gray-600 text-white p-2 rounded text-xs">
                                <component :is="Copy" class="w-4 h-4" />
                            </button>
                        </div>
                        <ul class="mt-2 text-xs text-ink-muted list-disc pl-5 space-y-1">
                            <li>Zeigen Sie Ihren Kunden AGB, Widerrufsbelehrung und Datenschutzerklärung an und senden Sie die Version aus <code>/legal-documents</code> mit. Bei einer veralteten Version wird der Abschluss abgelehnt.</li>
                            <li>Jeder Abschluss wird mit Zeitpunkt, Version der Rechtstexte und Ihrer Bestätigung protokolliert.</li>
                            <li>Der <code>Idempotency-Key</code> verhindert doppelte Verträge, wenn eine Anfrage wiederholt wird.</li>
                            <li>Verwenden Sie den Private Key nie im Browser. Anfragen mit dem Private Key und einem Origin-Header werden abgelehnt.</li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>

        <!-- API Keys -->
        <div class="bg-surface rounded-lg shadow p-6">
            <div class="flex items-center mb-4">
                <component :is="Key" class="w-6 h-6 text-brand-ink mr-3" />
                <h3 class="text-xl font-semibold text-ink">API-Schlüssel</h3>
            </div>

            <!-- Loading State -->
            <div v-if="apiKeys.loading" class="text-center py-4">
                <div class="inline-block animate-spin rounded-full h-6 w-6 border-b-2 border-brand"></div>
                <p class="mt-2 text-sm text-ink-secondary">API-Schlüssel werden geladen...</p>
            </div>

            <!-- Error State -->
            <div v-else-if="apiKeys.error" class="bg-danger-subtle border border-danger-line rounded-lg p-4">
                <p class="text-danger-strong text-sm">{{ apiKeys.error }}</p>
                <button @click="loadApiKeys" class="mt-2 text-danger hover:text-danger-strong text-sm">
                    Erneut versuchen
                </button>
            </div>

            <!-- API Keys Content -->
            <div v-else class="space-y-4">
                <div>
                    <label for="contract-widget-public-key-f-r-frontend-integration" class="block text-sm font-medium text-ink-secondary mb-2">
                        Public Key (für Frontend-Integration):
                    </label>
                    <div class="flex items-center space-x-2">
                        <input id="contract-widget-public-key-f-r-frontend-integration" :value="apiKeys.public" type="text" readonly
                            class="field flex-1 p-2 bg-surface-muted font-mono">
                        <button @click="copyToClipboard(apiKeys.public)" aria-label="Öffentlichen Schlüssel kopieren"
                                :disabled="!apiKeys.public"
                                class="bg-gray-600 hover:bg-gray-700 disabled:opacity-50 text-white p-2 rounded">
                            <component :is="Copy" class="w-4 h-4" />
                        </button>
                    </div>
                </div>

                <div>
                    <label for="contract-widget-private-key-f-r-server-integration" class="block text-sm font-medium text-ink-secondary mb-2">
                        Private Key (für Server-Integration):
                    </label>
                    <div class="flex items-center space-x-2">
                        <input id="contract-widget-private-key-f-r-server-integration"
                            :value="apiKeys.hasSecretKey ? 'sk_live_••••••••••••••••' + apiKeys.secretKeyLast4 : 'Noch kein Private Key erzeugt'"
                            type="text" readonly
                            class="field flex-1 p-2 bg-surface-muted font-mono">
                        <button @click="regenerateSecretKey"
                                :disabled="apiKeys.secretLoading"
                                class="flex items-center text-sm bg-gray-600 hover:bg-gray-700 disabled:opacity-50 text-white py-2 px-3 rounded whitespace-nowrap">
                            <component :is="RefreshCw" class="w-4 h-4 mr-1" />
                            {{ apiKeys.hasSecretKey ? 'Erneuern' : 'Erzeugen' }}
                        </button>
                    </div>
                    <p class="mt-1 text-xs text-ink-muted">
                        <template v-if="apiKeys.secretKeyGeneratedAt">Erzeugt am {{ formatDateTime(apiKeys.secretKeyGeneratedAt) }}. </template>
                        Aus Sicherheitsgründen wird der Private Key nur einmal direkt nach dem Erzeugen angezeigt.
                    </p>

                    <div v-if="newSecretKey" class="mt-3 bg-warning-subtle border border-warning-line rounded-lg p-4">
                        <p class="text-sm font-medium text-warning-strong mb-2">
                            Kopieren Sie Ihren neuen Private Key jetzt. Er wird nicht erneut angezeigt.
                        </p>
                        <div class="flex items-center space-x-2">
                            <input :value="newSecretKey" type="text" readonly aria-label="Neuer Private Key"
                                class="field flex-1 p-2 bg-surface font-mono">
                            <button @click="copyToClipboard(newSecretKey)" aria-label="Privaten Schlüssel kopieren"
                                    class="bg-gray-600 hover:bg-gray-700 text-white p-2 rounded">
                                <component :is="Copy" class="w-4 h-4" />
                            </button>
                        </div>
                        <button @click="newSecretKey = ''" class="mt-2 text-sm text-warning-strong underline">
                            Ich habe den Schlüssel gespeichert
                        </button>
                    </div>
                </div>

                <div class="flex justify-end">
                    <button @click="regenerateApiKeys"
                            :disabled="apiKeys.loading"
                            class="flex items-center text-sm bg-danger-solid hover:bg-danger-solid-strong text-white disabled:opacity-50 transition-colors py-2 px-4 rounded-md">
                        <component :is="RefreshCw" class="w-4 h-4 mr-1" />
                        Public Key regenerieren
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import {
    Code, Globe, Layers, Settings, Copy,
    Palette, ToggleLeft, Save, Key,
    ToyBrick, RefreshCw, Type, ExternalLink,
    ListOrdered, Package, MousePointerClick,
    GripVertical, X, Info, ShieldCheck
} from '@lucide/vue'
import draggable from 'vuedraggable'
import { useToast } from '@/composables/useToast'

// Props
const props = defineProps({
    currentGym: Object
})

const { success, error: toastError } = useToast()

// Reactive data
const activeMethod = ref('script')
const newSecretKey = ref('')
const legalUrls = ref(null)
const isSaving = ref(false)
const availableContracts = ref([])
const selectedContracts = ref([])
const contractsLoading = ref(false)

const settings = ref({
    widget_enabled: props.currentGym.widget_enabled || false,
    colors: {
        primary: '#3b82f6',
        secondary: '#f8fafc',
        text: '#1f2937'
    },
    texts: {
        title: 'Wähle deinen Tarif',
        welcome_message: `Willkommen bei ${props.currentGym.name || 'unserem Studio'}`,
        success_message: 'Vielen Dank für deine Registrierung!'
    },
    features: {
        show_duration_selector: true,
        show_goals_selection: true,
        require_birth_date: true,
        require_phone: true,
        min_age: 18
    },
    contracts: {
        selected_ids: [],
        auto_sort: false
    },
    integrations: {
        google_recaptcha: false
    },
    // Gyms without a stored list keep accepting every origin (see WidgetOriginService).
    security: {
        allowed_origins: ['*']
    },
    ...(props.currentGym.widget_settings || {})
})

// Origins are edited as free text and only split into a list on save, so
// typing a new line is not swallowed by the normalization.
const allowAllOrigins = ref((settings.value.security?.allowed_origins ?? ['*']).includes('*'))
const allowedOriginsText = ref(
    (settings.value.security?.allowed_origins ?? []).filter(origin => origin !== '*').join('\n')
)

const buildAllowedOrigins = () => {
    if (allowAllOrigins.value) {
        return ['*']
    }

    return allowedOriginsText.value
        .split('\n')
        .map(origin => origin.trim())
        .filter(origin => origin !== '')
}

// Minimum age with a default of 18 when not explicitly set by the gym.
const minAge = computed({
    get() {
        const value = settings.value.features?.min_age
        return value === undefined || value === null ? 18 : value
    },
    set(value) {
        if (!settings.value.features) {
            settings.value.features = {}
        }
        const parsed = Number(value)
        settings.value.features.min_age = Number.isNaN(parsed) ? 18 : parsed
    }
})

const apiKeys = ref({
    public: '',
    hasSecretKey: false,
    secretKeyLast4: '',
    secretKeyGeneratedAt: null,
    loading: false,
    secretLoading: false,
    error: null
})

// Legal texts that are logged with every online contract
const CONSENT_DOCUMENT_LABELS = {
    terms_and_conditions: 'AGB',
    cancellation_policy: 'Widerrufsbelehrung',
    privacy_policy: 'Datenschutzerklärung'
}

const missingLegalDocuments = computed(() => {
    if (legalUrls.value === null) {
        return []
    }
    const stored = legalUrls.value.map(url => url.type)
    return Object.entries(CONSENT_DOCUMENT_LABELS)
        .filter(([type]) => !stored.includes(type))
        .map(([, label]) => label)
})

const formatDateTime = (value) => new Date(value).toLocaleString('de-DE', { dateStyle: 'medium', timeStyle: 'short' })

const integrationMethods = [
    { key: 'script', label: 'Script', icon: Code },
    { key: 'iframe', label: 'iFrame', icon: Globe },
    { key: 'webcomponent', label: 'Web Component', icon: Layers },
    { key: 'api', label: 'REST API', icon: Settings }
]

// Computed properties for code snippets
const scriptCode = computed(() => `<!-- gymportal.io Widget Integration -->
<div id="gymportal-widget"></div>
<script>
(function() {
    const script = document.createElement("script");
    script.src = "${window.location.origin}/embed/widget.js";
    script.onload = function() {
        GymportalWidget.init({
            containerId: "gymportal-widget",
            apiEndpoint: "${window.location.origin}",
            apiKey: "${apiKeys.value.public}",
            studioId: "${props.currentGym.id}"
        });
    };
    document.head.appendChild(script);
})();
<` + `/script>`)

const iframeCode = computed(() => `<!-- Fitness Widget iFrame -->
<iframe
  src="https://widgets.fitnessstudio.com/fitness?studio=${props.currentGym?.id || 'studio-123'}"
  width="100%"
  height="800"
  frameborder="0"
  style="border-radius: 8px;">
</iframe>`)

const webComponentCode = computed(() => `<!-- Fitness Widget Web Component -->
<script src="https://widgets.fitnessstudio.com/fitness-component.js"><` + `/script>

<gymportal-widget
  studio-id="${props.currentGym?.id || 'studio-123'}"
  api-key="${apiKeys.value.public}"
  height="800">
</gymportal-widget>`)

const apiBase = `${window.location.origin}/api/v1/signup`

const apiEndpoints = computed(() => `# Lesen (Public oder Private Key)
curl ${apiBase}/plans \\
  -H "Authorization: Bearer <PRIVATE_KEY>"

curl ${apiBase}/payment-methods \\
  -H "Authorization: Bearer <PRIVATE_KEY>"

curl ${apiBase}/legal-documents \\
  -H "Authorization: Bearer <PRIVATE_KEY>"

# Alternativ mit dem Public Key:
#   -H "X-API-Key: ${apiKeys.value.public}" -H "X-Studio-ID: ${props.currentGym?.id}"

# Schreiben (nur Private Key)
POST ${apiBase}/contracts`)

const contractExample = computed(() => `curl -X POST ${apiBase}/contracts \\
  -H "Authorization: Bearer <PRIVATE_KEY>" \\
  -H "Idempotency-Key: 6f1c2a7e-order-4711" \\
  -H "Content-Type: application/json" \\
  -d '{
    "plan_id": 12,
    "selected_addons": [3],
    "first_name": "Max",
    "last_name": "Mustermann",
    "email": "max@example.com",
    "phone": "+49 151 1234567",
    "birth_date": "1990-05-17",
    "address": "Musterstraße 1",
    "postal_code": "12345",
    "city": "Musterstadt",
    "payment_method": "sepa_direct_debit",
    "iban": "DE89370400440532013000",
    "account_holder": "Max Mustermann",
    "sepa_mandate_acknowledged": true,
    "legal_consents": {
      "terms_and_conditions": { "accepted": true, "version": "2026-01" },
      "cancellation_policy": { "acknowledged": true, "version": "2026-01" },
      "privacy_policy": { "acknowledged": true, "version": "2026-01" }
    },
    "customer_ip": "203.0.113.7",
    "customer_user_agent": "Mozilla/5.0 …"
  }'`)

// Methods
const isContractSelected = (contractId) => {
    return selectedContracts.value.some(c => c.id === contractId)
}

const selectContract = (contract) => {
    if (isContractSelected(contract.id) || selectedContracts.value.length >= 3) {
        return
    }
    selectedContracts.value.push({...contract})
    updateSelectedIds()
}

const toggleContract = (contract) => {
    if (isContractSelected(contract.id)) {
        removeContract(contract.id)
    } else {
        selectContract(contract)
    }
}

const removeContract = (contractId) => {
    selectedContracts.value = selectedContracts.value.filter(c => c.id !== contractId)
    updateSelectedIds()
}

const clearSelection = () => {
    selectedContracts.value = []
    updateSelectedIds()
}

const updateSelectedIds = () => {
    settings.value.contracts.selected_ids = selectedContracts.value.map(c => c.id)
}

const loadAvailableContracts = async () => {
    contractsLoading.value = true
    try {
        const response = await axios.get(route('admin.widget.contracts'))
        availableContracts.value = response.data.contracts

        // After loading the available plans, load the already selected ones
        loadSelectedContracts()
    } catch (error) {
        console.error('Fehler beim Laden der Verträge:', error)
        toastError('Verträge konnten nicht geladen werden')
    } finally {
        contractsLoading.value = false
    }
}

const loadSelectedContracts = () => {
    // Check whether a plan selection has already been saved
    if (props.currentGym?.widget_settings?.contracts?.selected_ids &&
        Array.isArray(props.currentGym.widget_settings.contracts.selected_ids) &&
        props.currentGym.widget_settings.contracts.selected_ids.length > 0) {

        const savedIds = props.currentGym.widget_settings.contracts.selected_ids

        // Filter the available plans by the saved IDs
        const contractsToSelect = availableContracts.value
            .filter(contract => savedIds.includes(contract.id))

        // Sort them in the saved order
        selectedContracts.value = contractsToSelect.sort((a, b) => {
            return savedIds.indexOf(a.id) - savedIds.indexOf(b.id)
        })

        // Also apply the auto_sort option
        if (props.currentGym.widget_settings.contracts.auto_sort !== undefined) {
            settings.value.contracts.auto_sort = props.currentGym.widget_settings.contracts.auto_sort
        }
    }
}

const openWidgetPreview = () => {
    const previewUrl = `${window.location.origin}/widget-test`
    window.open(previewUrl, '_blank', 'width=1200,height=800,scrollbars=yes,resizable=yes')
}

const saveWidgetConfig = async () => {
    const allowedOrigins = buildAllowedOrigins()

    if (allowedOrigins.length === 0) {
        toastError('Bitte hinterlegen Sie mindestens eine Domain oder lassen Sie alle Domains zu.')
        return
    }

    isSaving.value = true
    try {
        const response = await axios.put(route('admin.widget.update'), {
            widget_enabled: settings.value.widget_enabled,
            widget_settings: {
                ...settings.value,
                contracts: {
                    selected_ids: selectedContracts.value.map(c => c.id),
                    auto_sort: settings.value.contracts.auto_sort
                },
                security: {
                    ...settings.value.security,
                    allowed_origins: allowedOrigins
                }
            }
        })

        // Show the origins as the server normalized them (scheme added, paths stripped).
        const savedOrigins = response.data?.gym?.widget_settings?.security?.allowed_origins ?? allowedOrigins
        settings.value.security = { ...settings.value.security, allowed_origins: savedOrigins }
        allowAllOrigins.value = savedOrigins.includes('*')
        allowedOriginsText.value = savedOrigins.filter(origin => origin !== '*').join('\n')

        success('Einstellungen erfolgreich gespeichert!')
    } catch (error) {
        console.error('Fehler beim Speichern:', error)
        toastError(error.response?.status === 422 && error.response.data?.message
            ? error.response.data.message
            : 'Fehler beim Speichern der Einstellungen')
    } finally {
        isSaving.value = false
    }
}

const copyToClipboard = async (text) => {
    try {
        await navigator.clipboard.writeText(text)
        // You could show a toast notification here
        console.log('Copied to clipboard')
    } catch (error) {
        console.error('Failed to copy:', error)
    }
}

const regenerateSecretKey = async () => {
    const question = apiKeys.value.hasSecretKey
        ? 'Möchten Sie wirklich einen neuen Private Key erzeugen? Der bisherige Schlüssel wird sofort ungültig, bestehende Server-Integrationen funktionieren dann nicht mehr.'
        : 'Möchten Sie einen Private Key für die Server-Integration erzeugen?'

    if (!confirm(question)) {
        return
    }

    apiKeys.value.secretLoading = true
    try {
        const response = await axios.post(route('admin.widget.regenerate-secret-key'))
        newSecretKey.value = response.data.secret_key
        applySecretKeyInfo(response.data)
        success('Private Key wurde erzeugt.')
    } catch (error) {
        console.error('Fehler beim Erzeugen des Private Keys:', error)
        toastError('Der Private Key konnte nicht erzeugt werden.')
    } finally {
        apiKeys.value.secretLoading = false
    }
}

const applySecretKeyInfo = (data) => {
    apiKeys.value.hasSecretKey = !!data.has_secret_key
    apiKeys.value.secretKeyLast4 = data.secret_key_last4 || ''
    apiKeys.value.secretKeyGeneratedAt = data.secret_key_generated_at || null
}

const loadLegalUrls = async () => {
    try {
        const response = await axios.get(route('settings.legal-urls.index'))
        legalUrls.value = response.data.legal_urls || []
    } catch (error) {
        // Only used for a hint; the REST API works without it.
        console.error('Fehler beim Laden der rechtlichen Dokumente:', error)
    }
}

const regenerateApiKeys = async () => {
    if (confirm('Möchten Sie wirklich einen neuen Public Key generieren? Der bisherige Schlüssel wird ungültig, das Einbettungs-Snippet auf Ihrer Website muss danach aktualisiert werden.')) {
        try {
            const response = await axios.post(route('admin.widget.regenerate-api-key'))
            apiKeys.value.public = response.data.api_key
            success('Public Key wurde neu generiert.')
        } catch (error) {
            console.error('Fehler beim Generieren:', error)
            toastError('Fehler beim Generieren des API-Keys')
        }
    }
}

const loadApiKeys = async () => {
    if (apiKeys.value.loading) return

    apiKeys.value.loading = true
    apiKeys.value.error = null

    try {
        const response = await axios.get(route('admin.widget.api-keys'))
        apiKeys.value.public = response.data.public_key
        applySecretKeyInfo(response.data)
    } catch (error) {
        console.error('Fehler beim Laden der API Keys:', error)
        apiKeys.value.error = 'API-Schlüssel konnten nicht geladen werden'
    } finally {
        apiKeys.value.loading = false
    }
}

// Load the API keys only while the widget is enabled
watch(() => settings.value.widget_enabled, (newValue) => {
    if (newValue && !apiKeys.value.public && !apiKeys.value.loading) {
        loadApiKeys()
    }
})

// Initial load if the widget is already enabled
onMounted(() => {
    if (settings.value.widget_enabled) {
        loadApiKeys()
    }

    // Load the available plans
    loadAvailableContracts()
    loadLegalUrls()
})
</script>

<style scoped>
/* Toggle Switch Styles */
.peer:checked + div {
    background-color: var(--brand);
}

.peer:checked + div:after {
    transform: translateX(100%);
    border-color: white;
}

/* Code block styling */
pre {
    font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    font-size: 0.875rem;
    line-height: 1.5;
}

/* Responsive adjustments */
@media (max-width: 768px) {
    .grid-cols-1.md\\:grid-cols-2 {
        grid-template-columns: 1fr;
    }
}

/* Styles for Drag & Drop */
.sortable-ghost {
    opacity: 0.5;
}

.sortable-drag {
    background: white;
    box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
}
</style>
