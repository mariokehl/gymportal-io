<template>
  <!-- In the detail view on mobile the card dissolves into the parent's flex
       column, so its action bar can be moved to the bottom of the panel. -->
  <div :class="['flex flex-col h-full', detail ? 'max-sm:contents' : '']">
    <!-- Body -->
    <div :class="detail ? '' : 'p-4 flex-1'">
      <div :class="detail
        ? 'px-4 sm:px-6 py-5 flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4 border-b border-line-subtle'
        : 'flex items-start justify-between gap-3'"
      >
        <div class="min-w-0">
          <div class="flex items-center gap-2 flex-wrap">
            <span v-if="membership.is_free_trial" :class="['flex', isSecondary ? 'text-ink-muted' : 'text-success']">
              <Gift class="w-[18px] h-[18px]" />
            </span>
            <h4 :class="['text-lg font-bold leading-tight', isSecondary ? 'text-ink-secondary' : 'text-ink']">
              <span v-if="membership.is_free_trial">{{ membership.membership_plan?.name }}</span>
              <template v-else>
                <span v-if="membership.membership_plan?.deleted_at" class="text-danger">Gelöschter Vertrag: </span>
                {{ membership.membership_plan?.name || 'Unbekannter Vertrag' }}
              </template>
            </h4>
            <!-- A free period is only ever active or expired, so its status is shown, not edited -->
            <span
              v-if="membership.is_free_trial"
              :class="['px-3 py-1 rounded-full text-sm font-semibold', membershipStatusOption(membership.status).badgeClass]"
            >
              {{ membershipStatusOption(membership.status).label }}
            </span>
            <MembershipStatusEditor
              v-else
              :membership="membership"
              :forcing-membership-status="forcingMembershipStatus"
              @force-status="(m, s) => $emit('force-status', m, s)"
            />
          </div>
          <p :class="['text-sm', detail ? 'mt-1.5' : 'mt-2.5', isSecondary ? 'text-ink-muted' : 'text-ink-secondary']">
            {{ membership.is_free_trial ? 'Kostenloser Testzeitraum' : (membership.membership_plan?.description || 'Keine Beschreibung verfügbar') }}
          </p>
        </div>

        <!-- Actions (detail view) -->
        <div
          v-if="detail && (hasActions || $slots.actions)"
          :class="['flex-wrap gap-2 sm:flex-none sm:justify-end', $slots.actions ? 'flex' : 'hidden sm:flex']"
        >
          <template v-if="hasActions">
            <button
              v-for="action in actions"
              :key="action.key"
              @click="action.handler"
              type="button"
              :disabled="action.loading"
              :title="action.title"
              :class="[
                'hidden sm:inline-flex items-center gap-1.5 px-3 py-1.5 rounded-md text-sm font-medium transition-colors disabled:opacity-50 disabled:cursor-not-allowed',
                action.filled
                  ? 'bg-success-solid-strong text-white hover:bg-success-solid-strong'
                  : ['border border-line-strong bg-surface hover:bg-surface-muted', action.colorClass],
              ]"
            >
              <component :is="action.icon" class="w-4 h-4" />
              <span>{{ action.loading ? action.loadingLabel : action.label }}</span>
            </button>
          </template>
          <slot name="actions" />
        </div>

        <!-- Price -->
        <div v-if="showPrice && !detail" class="text-right flex-none">
          <p :class="['text-xl font-bold leading-tight', priceColorClass]">
            {{ membership.is_free_trial ? 'Gratis' : formatCurrency(membership.membership_plan?.price || 0) }}
          </p>
          <p v-if="!membership.is_free_trial" class="text-xs text-ink-muted">
            pro {{ getBillingCycleText(membership.membership_plan?.billing_cycle || 'monthly') }}
          </p>
        </div>
      </div>

      <!-- Detail facts: grid (detail view) -->
      <div v-if="detail" class="grid sm:grid-flow-col sm:auto-cols-fr py-2 sm:py-0 border-b border-line-subtle">
        <div class="flex gap-3 px-4 py-0.5 sm:block sm:px-6 sm:py-3.5 sm:border-r last:border-0 border-line-subtle">
          <div class="w-32 flex-none text-compact sm:w-auto sm:text-xs text-ink-muted">Laufzeit</div>
          <div :class="['text-compact sm:text-sm font-medium sm:mt-0.5', isSecondary ? 'text-ink-secondary' : 'text-ink']">{{ termText }}</div>
        </div>
        <div v-if="!membership.is_free_trial && membership.membership_plan?.commitment_months" class="flex gap-3 px-4 py-0.5 sm:block sm:px-6 sm:py-3.5 sm:border-r last:border-0 border-line-subtle">
          <div class="w-32 flex-none text-compact sm:w-auto sm:text-xs text-ink-muted">Mindestlaufzeit</div>
          <div :class="['text-compact sm:text-sm font-medium sm:mt-0.5', isSecondary ? 'text-ink-secondary' : 'text-ink']">{{ membership.membership_plan.commitment_months }} Monate</div>
        </div>
        <div v-if="!membership.is_free_trial && membership.membership_plan?.cancellation_period" class="flex gap-3 px-4 py-0.5 sm:block sm:px-6 sm:py-3.5 sm:border-r last:border-0 border-line-subtle">
          <div class="w-32 flex-none text-compact sm:w-auto sm:text-xs text-ink-muted">Kündigungsfrist</div>
          <div :class="['text-compact sm:text-sm font-medium sm:mt-0.5', isSecondary ? 'text-ink-secondary' : 'text-ink']">{{ membership.membership_plan.formatted_cancellation_period }}</div>
        </div>
      </div>

      <!-- Detail rows (card view) -->
      <div v-else class="flex flex-col gap-[5px] mt-3.5">
        <div class="flex gap-1.5 text-sm">
          <span class="text-ink-muted">Laufzeit:</span>
          <span :class="['font-medium', isSecondary ? 'text-ink-secondary' : 'text-ink']">
            {{ termText }}
          </span>
        </div>
        <div v-if="!membership.is_free_trial && membership.membership_plan?.commitment_months" class="flex gap-1.5 text-sm">
          <span class="text-ink-muted">Mindestlaufzeit:</span>
          <span :class="['font-medium', isSecondary ? 'text-ink-secondary' : 'text-ink']">{{ membership.membership_plan.commitment_months }} Monate</span>
        </div>
        <div v-if="!membership.is_free_trial && membership.membership_plan?.cancellation_period" class="flex gap-1.5 text-sm">
          <span class="text-ink-muted">Kündigungsfrist:</span>
          <span :class="['font-medium', isSecondary ? 'text-ink-secondary' : 'text-ink']">{{ membership.membership_plan.formatted_cancellation_period }}</span>
        </div>
      </div>

      <!-- Notice banners -->
      <div :class="detail ? 'px-4 sm:px-6' : ''">
        <div v-if="membership.membership_plan?.deleted_at" class="mt-3.5 flex items-center gap-2 px-3 py-2.5 rounded-md bg-danger-subtle">
          <AlertCircle class="w-[17px] h-[17px] text-danger flex-none" />
          <span class="text-compact font-medium text-danger">Der Vertragsplan wurde gelöscht. Die Mitgliedschaft bleibt jedoch bestehen.</span>
        </div>

        <div v-if="membership.status === 'pending'" class="mt-3.5 flex items-center gap-2 px-3 py-2.5 rounded-md bg-orange-100">
          <AlertCircle class="w-[17px] h-[17px] text-orange-500 flex-none" />
          <span class="text-compact font-medium text-orange-700">Diese Mitgliedschaft wartet auf Aktivierung</span>
        </div>

        <div v-if="membership.pause_start_date" class="mt-3.5 flex items-center gap-2 px-3 py-2.5 rounded-md bg-warning-soft">
          <Clock class="w-[17px] h-[17px] text-warning flex-none" />
          <span class="text-compact font-medium text-warning-strong">
            Pausiert vom {{ formatDate(membership.pause_start_date) }} bis {{ formatDate(membership.pause_end_date) }}
          </span>
        </div>

        <div v-if="membership.cancellation_date" class="mt-3.5 flex items-start gap-2 px-3 py-2.5 rounded-md bg-danger-subtle">
          <AlertCircle class="w-[17px] h-[17px] text-danger flex-none mt-px" />
          <span class="text-compact font-medium text-danger">
            Kündigung wirksam zum {{ formatDate(membership.cancellation_date) }}
            <span v-if="membership.cancellation_reason" class="block mt-1 font-normal">
              Grund: {{ membership.cancellation_reason }}
            </span>
          </span>
        </div>
      </div>
    </div>

    <!-- Action footer bar (card view; detail view on mobile) -->
    <div
      v-if="hasActions"
      :class="['flex border-t border-line-subtle', detail ? 'sm:hidden order-last' : '']"
    >
      <template v-for="(action, index) in actions" :key="action.key">
        <div v-if="index > 0" class="w-px bg-fill flex-none"></div>
        <button
          @click="action.handler"
          type="button"
          :disabled="action.loading"
          :title="action.title"
          :class="[
            'flex-1 inline-flex items-center justify-center gap-1.5 p-3 text-sm font-semibold transition-colors active:bg-surface-muted disabled:opacity-50 disabled:cursor-not-allowed',
            action.colorClass,
          ]"
        >
          <component :is="action.icon" class="w-4 h-4" />
          <span>{{ action.loading ? action.loadingLabel : action.label }}</span>
        </button>
      </template>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue'
import {
  Clock, CheckCircle, XCircle, PlayCircle, StopCircle,
  RotateCcw, AlertCircle, Gift, Undo2
} from '@lucide/vue'
import { formatCurrency, formatDate } from '@/utils/formatters'
import { membershipStatusOption } from '@/utils/membershipStatus'
import MembershipStatusEditor from '@/Components/Members/MembershipStatusEditor.vue'

const props = defineProps({
  membership: {
    type: Object,
    required: true
  },
  isSecondary: {
    type: Boolean,
    default: false
  },
  // Hidden where the fee is listed elsewhere, e.g. in the services breakdown.
  showPrice: {
    type: Boolean,
    default: true
  },
  // Detail view: actions as buttons in the header and the facts as a grid
  // instead of rows with an action bar at the bottom.
  detail: {
    type: Boolean,
    default: false
  },
  resumingMembership: {
    type: [Number, null],
    default: null
  },
  revokingCancellation: {
    type: [Number, null],
    default: null
  },
  activatingMembership: {
    type: [Number, null],
    default: null
  },
  abortingMembership: {
    type: [Number, null],
    default: null
  },
  forcingMembershipStatus: {
    type: [Number, null],
    default: null
  },
  withdrawingMembership: {
    type: [Number, null],
    default: null
  }
})

const emit = defineEmits(['activate', 'pause', 'resume', 'cancel', 'revoke-cancellation', 'abort', 'withdraw', 'force-status'])

// Helper functions
const getBillingCycleText = (cycle) => {
  const cycles = {
    'monthly': 'Monat',
    'quarterly': 'Quartal',
    'biannual': 'Halbjahr',
    'yearly': 'Jahr'
  }
  return cycles[cycle] || cycle
}

const termText = computed(() => {
  const m = props.membership
  return `${formatDate(m.start_date)} - ${m.end_date ? formatDate(m.end_date) : (m.cancellation_date ? formatDate(m.cancellation_date) : 'unbefristet')}`
})

const priceColorClass = computed(() => {
  if (props.membership.is_free_trial) {
    return props.isSecondary ? 'text-ink-muted' : 'text-brand-ink'
  }
  return props.isSecondary ? 'text-ink-muted' : 'text-ink'
})

// Action bar: build the list of available actions for this membership.
const actions = computed(() => {
  const m = props.membership
  const list = []

  // Activate pending membership
  if (m.status === 'pending') {
    list.push({
      key: 'activate',
      label: 'Aktivieren',
      loadingLabel: 'Wird aktiviert...',
      loading: props.activatingMembership === m.id,
      icon: CheckCircle,
      colorClass: 'text-success',
      filled: true,
      handler: () => emit('activate', m),
    })
  }

  // Pause (not for free trials, not once cancelled, not while a pause is scheduled)
  if (m.status === 'active' && !m.cancellation_date && !m.is_free_trial && !m.pause_start_date) {
    list.push({
      key: 'pause',
      label: 'Stilllegen',
      icon: Clock,
      colorClass: 'text-warning',
      handler: () => emit('pause', m),
    })
  }

  // Resume
  if (m.status === 'paused') {
    list.push({
      key: 'resume',
      label: 'Fortsetzen',
      loadingLabel: 'Wird aktiviert...',
      loading: props.resumingMembership === m.id,
      icon: PlayCircle,
      colorClass: 'text-success',
      handler: () => emit('resume', m),
    })
  }

  // Cancel (not for free trials, not pending, not once cancelled)
  if (!m.cancellation_date && m.status !== 'pending' && !m.is_free_trial) {
    list.push({
      key: 'cancel',
      label: 'Kündigen',
      icon: XCircle,
      colorClass: 'text-danger',
      handler: () => emit('cancel', m),
    })
  }

  // Withdraw (only within the 14-day window)
  if (!m.cancellation_date && m.withdrawal_eligible && !m.is_free_trial) {
    list.push({
      key: 'withdraw',
      label: 'Widerrufen',
      loadingLabel: 'Wird widerrufen...',
      loading: props.withdrawingMembership === m.id,
      icon: Undo2,
      colorClass: 'text-purple-600',
      title: 'Widerruf möglich bis ' + formatDate(m.withdrawal_deadline),
      handler: () => emit('withdraw', m),
    })
  }

  // Stop (only for active free trials)
  if (m.is_free_trial && m.status === 'active') {
    list.push({
      key: 'abort',
      label: 'Stoppen',
      loadingLabel: 'Wird gestoppt...',
      loading: props.abortingMembership === m.id,
      icon: StopCircle,
      colorClass: 'text-danger',
      handler: () => emit('abort', m),
    })
  }

  // Revoke cancellation
  if (m.cancellation_date) {
    list.push({
      key: 'revoke-cancellation',
      label: 'Kündigung zurücknehmen',
      loadingLabel: 'Wird zurückgenommen...',
      loading: props.revokingCancellation === m.id,
      icon: RotateCcw,
      colorClass: 'text-info',
      handler: () => emit('revoke-cancellation', m),
    })
  }

  return list
})

const hasActions = computed(() =>
  ['active', 'paused', 'pending'].includes(props.membership.status) && actions.value.length > 0
)
</script>
