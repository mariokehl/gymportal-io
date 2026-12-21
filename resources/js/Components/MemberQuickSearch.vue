<template>
  <div ref="root" class="relative">
    <div class="relative flex items-center">
      <Search class="absolute left-2.5 h-4 w-4 text-ink-muted pointer-events-none" aria-hidden="true" />
      <input
        ref="input"
        v-model="query"
        type="search"
        role="combobox"
        autocomplete="off"
        enterkeyhint="search"
        placeholder="Mitglied suchen…"
        aria-label="Mitglied suchen"
        aria-autocomplete="list"
        :aria-expanded="open"
        :aria-controls="listId"
        :aria-activedescendant="open && rows[activeIndex] ? optionId(activeIndex) : undefined"
        class="field w-full h-10 lg:h-9 pl-8 pr-8 bg-surface-muted focus:bg-surface [&::-webkit-search-cancel-button]:hidden"
        @focus="openDropdown"
        @blur="onBlur"
        @input="onInput"
        @keydown="onKeydown"
      >
      <button
        v-if="query"
        type="button"
        class="touch-target absolute right-1.5 p-1 rounded text-ink-muted hover:text-ink-secondary"
        aria-label="Suche leeren"
        @mousedown.prevent
        @click="clear"
      >
        <X class="h-4 w-4" />
      </button>
      <kbd
        v-else
        class="hidden lg:inline absolute right-2 px-1.5 rounded border border-line font-sans text-2xs leading-4 text-ink-muted pointer-events-none"
      >/</kbd>
    </div>

    <div
      v-if="open"
      class="absolute left-0 right-0 lg:right-auto lg:w-[25rem] top-full mt-2 z-30 py-2 bg-surface border border-line rounded-lg shadow-lg"
    >
      <div class="px-4 py-1.5 flex items-center justify-between text-xs font-medium text-ink-muted">
        <span>{{ hasQuery ? 'Mitglieder' : 'Zuletzt angesehen' }}</span>
        <span v-if="hasQuery && !loading" class="normal-case tracking-normal text-ink-muted">
          {{ rows.length === 1 ? '1 Treffer' : `${rows.length} Treffer` }}
        </span>
        <Loader2 v-if="loading" class="h-3.5 w-3.5 animate-spin text-ink-muted" aria-hidden="true" />
      </div>

      <div :id="listId" ref="list" role="listbox" aria-label="Mitglieder" class="max-h-[60vh] overflow-y-auto" @mousedown.prevent>
        <div
          v-for="(group, groupIndex) in groups"
          :key="group.key"
          :role="group.title ? 'group' : 'presentation'"
          :aria-labelledby="group.title ? groupId(groupIndex) : undefined"
        >
          <div
            v-if="group.title"
            :id="groupId(groupIndex)"
            role="presentation"
            class="px-4 pt-3 pb-1 text-xs font-medium uppercase tracking-wide text-ink-muted truncate"
            :title="group.title"
          >{{ group.title }}</div>
          <div v-if="group.rows.length === 0" role="presentation" class="px-4 py-2 text-sm text-ink-muted">
            Keine Treffer an diesem Standort
          </div>
          <div
            v-for="{ member, index } in group.rows"
            :id="optionId(index)"
            :key="member.id"
            role="option"
            :aria-selected="index === activeIndex"
            class="flex items-center gap-3 px-4 py-2 cursor-pointer"
            :class="index === activeIndex ? 'bg-brand-subtle' : 'bg-surface'"
            @mousemove="activeIndex = index"
            @click="select(rows[index])"
          >
            <div class="w-8 h-8 flex-none rounded-full bg-brand text-white text-xs font-medium flex items-center justify-center">
              {{ initials(member.name) }}
            </div>
            <div class="flex-1 min-w-0">
              <div class="text-sm font-medium text-ink truncate">{{ member.name }}</div>
              <div class="text-xs text-ink-muted truncate">
                {{ [member.member_number, member.email].filter(Boolean).join(' · ') }}
              </div>
            </div>
            <span
              v-if="hasQuery"
              class="flex-none text-xs font-medium px-2 py-0.5 rounded-full"
              :class="getStatusBadgeClass(member.status)"
            >{{ getStatusText(member.status) }}</span>
            <span v-else-if="member.viewedAt" class="flex-none text-xs text-ink-muted whitespace-nowrap">
              {{ formatViewedAt(member.viewedAt) }}
            </span>
          </div>
        </div>
      </div>

      <div v-if="!loading && rows.length === 0" class="px-4 py-4 text-sm text-ink-muted">
        {{ hasQuery
          ? 'Keine Mitglieder gefunden. Prüfen Sie die Schreibweise oder suchen Sie nach der Mitgliedsnummer.'
          : 'Noch keine Mitglieder angesehen.' }}
      </div>

      <div class="hidden lg:flex mt-1 px-4 pt-2 pb-0.5 border-t border-line-subtle gap-3 text-xs text-ink-muted">
        <span>↑↓ auswählen</span>
        <span>{{ rows[activeIndex]?.switchToGymId ? '↵ wechseln und öffnen' : '↵ öffnen' }}</span>
        <span>Esc schließen</span>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, nextTick, onBeforeUnmount, useId } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import axios from 'axios'
import { Search, X, Loader2 } from '@lucide/vue'
import { getStatusBadgeClass, getStatusText } from '@/utils/memberStatus'
import { formatViewedAt } from '@/utils/memberSearchHistory'
import { buildSearchGroups, flattenGroups } from '@/utils/memberSearchGroups'
import { useMemberSearchHistory } from '@/composables/useMemberSearchHistory'
import { useToast } from '@/composables/useToast'

const DEBOUNCE_MS = 200

const page = usePage()
const toast = useToast()
const history = useMemberSearchHistory()

const listId = `member-search-${useId()}`
const input = ref(null)
const list = ref(null)
const query = ref('')
const open = ref(false)
const loading = ref(false)
const switching = ref(false)
const results = ref(null)
const recent = ref([])
const activeIndex = ref(0)

let debounceTimer = null
let abortController = null

const hasQuery = computed(() => query.value.trim() !== '')
const hasMultipleGyms = computed(() => (page.props.auth?.user?.all_gyms?.length ?? 0) > 1)
const groups = computed(() => (hasQuery.value
  ? buildSearchGroups(results.value, { showTitles: hasMultipleGyms.value })
  : buildSearchGroups({ members: recent.value })))
// Keyboard navigation runs over all groups as one list.
const rows = computed(() => flattenGroups(groups.value))

const optionId = index => `${listId}-option-${index}`
const groupId = index => `${listId}-group-${index}`

function initials(name) {
  return (name || '')
    .split(/\s+/)
    .filter(Boolean)
    .map(part => part[0])
    .join('')
    .slice(0, 2)
    .toUpperCase()
}

function cancelRequest() {
  abortController?.abort()
  abortController = null
  loading.value = false
}

async function fetchMembers(params) {
  cancelRequest()
  const controller = new AbortController()
  abortController = controller
  loading.value = true

  try {
    const { data } = await axios.get(route('members.quick-search'), {
      params,
      signal: controller.signal,
    })
    return data
  } catch (error) {
    if (axios.isCancel(error)) throw error
    return {}
  } finally {
    // A superseded request must not end the loading state of its successor.
    if (abortController === controller) loading.value = false
  }
}

async function loadRecent() {
  const entries = history.read()
  if (entries.length === 0) {
    recent.value = []
    return
  }

  try {
    const { members = [] } = await fetchMembers({ ids: entries.map(entry => entry.id) })
    const viewedAt = new Map(entries.map(entry => [entry.id, entry.viewedAt]))
    recent.value = members.map(member => ({ ...member, viewedAt: viewedAt.get(member.id) }))
  } catch {
    // Superseded by a newer request.
  }
}

async function search() {
  try {
    results.value = await fetchMembers({ q: query.value.trim() })
  } catch {
    // Superseded by a newer request.
  }
}

function openDropdown() {
  open.value = true
  activeIndex.value = 0
  if (!hasQuery.value) loadRecent()
}

function close() {
  open.value = false
  clearTimeout(debounceTimer)
}

function onBlur() {
  close()
}

function onInput() {
  open.value = true
  activeIndex.value = 0
  clearTimeout(debounceTimer)
  // Drop the running request right away, so Enter never opens a stale match.
  cancelRequest()

  if (!hasQuery.value) {
    results.value = null
    loadRecent()
    return
  }

  loading.value = true
  debounceTimer = setTimeout(search, DEBOUNCE_MS)
}

function clear() {
  query.value = ''
  onInput()
  input.value?.focus()
}

function select({ member, switchToGymId }) {
  if (switching.value) return

  query.value = ''
  results.value = null
  close()
  input.value?.blur()

  if (switchToGymId) {
    openInOtherGym(member, switchToGymId)
    return
  }

  history.remember(member.id)
  router.visit(route('members.show', member.id))
}

// Profiles only open inside their own gym, so switch first. The history is per
// gym and gets its entry from AppShell once the profile has loaded.
function openInOtherGym(member, gymId) {
  switching.value = true

  router.post(route('user.switch-organization'), {
    gym_id: gymId,
    target: 'member',
    target_id: member.id,
  }, {
    preserveState: false,
    onError: () => {
      toast.error('Organisation konnte nicht gewechselt werden', 'Bitte versuchen Sie es erneut.')
    },
    onFinish: () => {
      switching.value = false
    },
  })
}

function setActive(index) {
  activeIndex.value = index
  nextTick(() => {
    list.value?.querySelector('[aria-selected="true"]')?.scrollIntoView({ block: 'nearest' })
  })
}

function onKeydown(event) {
  if (event.key === 'ArrowDown') {
    event.preventDefault()
    if (!open.value) openDropdown()
    setActive(Math.min(activeIndex.value + 1, Math.max(rows.value.length - 1, 0)))
  } else if (event.key === 'ArrowUp') {
    event.preventDefault()
    setActive(Math.max(activeIndex.value - 1, 0))
  } else if (event.key === 'Enter') {
    event.preventDefault()
    const row = rows.value[activeIndex.value]
    if (open.value && row && !loading.value) select(row)
  } else if (event.key === 'Escape') {
    query.value = ''
    close()
    input.value?.blur()
  }
}

function focus() {
  input.value?.focus({ preventScroll: true })
}

onBeforeUnmount(() => {
  clearTimeout(debounceTimer)
  abortController?.abort()
})

defineExpose({ focus })
</script>
