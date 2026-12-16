<template>
  <AppLayout title="Benachrichtigungen">
    <template #header>
      Benachrichtigungen
    </template>

    <div class="max-w-4xl mx-auto">
      <!-- Header Actions -->
      <div class="flex justify-between items-center mb-6">
        <div class="flex items-center space-x-4">
          <h2 class="text-2xl font-bold text-ink tabular-nums">Alle Benachrichtigungen</h2>
          <span class="bg-brand-soft text-brand-ink-strong px-3 py-1 rounded-full text-sm font-medium">
            {{ unreadCount }} ungelesen
          </span>
        </div>

        <button
          v-if="unreadCount > 0"
          @click="markAllAsRead"
          class="bg-brand text-white px-4 py-2 rounded-lg hover:bg-brand-strong transition-colors"
        >
          Alle als gelesen markieren
        </button>
      </div>

      <!-- Notifications List -->
      <div class="bg-surface rounded-lg shadow-sm border border-line">
        <div v-if="notifications.data.length === 0" class="p-8 text-center">
          <Bell class="w-16 h-16 text-ink-muted mx-auto mb-4" />
          <h3 class="text-lg font-semibold text-ink mb-2">Keine Benachrichtigungen</h3>
          <p class="text-ink-muted">Sie haben noch keine Benachrichtigungen erhalten.</p>
        </div>

        <div v-else>
          <div
            v-for="(notification, index) in notifications.data"
            :key="notification.id"
            class="relative p-6 border-l-4 hover:bg-surface-muted cursor-pointer transition-colors"
            :class="[
              !notification.read_at ? 'bg-brand-subtle border-l-brand' : 'border-l-transparent',
              index !== notifications.data.length - 1 ? 'border-b border-line' : ''
            ]"
            @click="handleNotificationClick(notification)"
          >
            <!-- Unread Indicator -->
            <span v-if="!notification.read_at" class="absolute top-3 right-3 w-2.5 h-2.5 bg-brand rounded-full">
              <span class="sr-only">Ungelesen</span>
            </span>

            <div class="flex items-start space-x-4">
              <!-- Organization Symbol -->
              <span
                v-if="notificationOrganization(notification)"
                class="w-8 h-8 flex-shrink-0 self-center rounded-lg flex items-center justify-center text-sm font-semibold leading-none"
                :style="symbolTileStyle(notificationOrganization(notification))"
                :title="notificationOrganization(notification).name"
                aria-hidden="true"
              >
                {{ resolveSymbol(notificationOrganization(notification)).content }}
              </span>
              <span
                v-else
                class="w-8 h-8 flex-shrink-0 self-center rounded-lg flex items-center justify-center bg-fill text-ink-muted"
                aria-hidden="true"
              >
                <Bell class="w-4 h-4" />
              </span>

              <!-- Notification Content -->
              <div class="flex-1 min-w-0">
                <p v-if="notificationOrganization(notification)" class="sr-only">
                  {{ notificationOrganization(notification).name }}:
                </p>
                <div class="flex items-center justify-between">
                  <h4 class="text-lg font-semibold text-ink">
                    {{ notification.data.title || 'Benachrichtigung' }}
                  </h4>
                  <span class="text-sm text-ink-muted">
                    {{ formatDate(notification.created_at) }}
                  </span>
                </div>

                <p class="text-ink-secondary mt-1">
                  {{ notification.data.message || '' }}
                </p>

                <!-- Type Badge & Actions -->
                <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2">
                  <span
                    class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium"
                    :class="getTypeBadgeClass(notification.data.type)"
                  >
                    {{ getTypeText(notification.data.type) }}
                  </span>
                  <button
                    v-if="!notification.read_at"
                    @click.stop="markAsRead(notification)"
                    class="text-brand-ink hover:text-brand-ink-strong text-sm font-medium"
                  >
                    Als gelesen markieren
                  </button>
                </div>
              </div>

            </div>
          </div>
        </div>
      </div>

      <!-- Pagination -->
      <div v-if="notifications.links && notifications.links.length > 3" class="mt-6">
        <Pagination
          :links="notifications.links"
          :from="notifications.from"
          :to="notifications.to"
          :total="notifications.total"
          :prev-page-url="notifications.prev_page_url"
          :next-page-url="notifications.next_page_url"
        />
      </div>
    </div>
  </AppLayout>
</template>

<script setup>
import { computed } from 'vue'
import { Bell } from '@lucide/vue'
import { router, usePage } from '@inertiajs/vue3'
import AppLayout from '@/Layouts/AppLayout.vue'
import AppShell from '@/Layouts/AppShell.vue'
import Pagination from '@/Components/Pagination.vue'
import axios from 'axios'
import { formatDateRelative as formatDate } from '@/utils/formatters'
import { findOrganization, resolveSymbol, symbolTileStyle } from '@/utils/organizationSymbol'

defineOptions({ layout: AppShell })

const props = defineProps({
  notifications: {
    type: Object,
    required: true
  }
})

const page = usePage()

// Resolve the symbol from the organizations the user can access, so foreign
// gyms never show up here.
const organizations = computed(() => page.props.auth?.user?.all_gyms ?? [])

const notificationOrganization = (notification) => findOrganization(organizations.value, notification.data?.gym_id)

const unreadCount = computed(() => {
  return props.notifications.data.filter(notification => !notification.read_at).length
})

const markAsRead = async (notification) => {
  try {
    await axios.post(route('v1.notifications.mark-read', { notification: notification.id }))
    notification.read_at = new Date().toISOString()
  } catch (error) {
    console.error('Fehler beim Markieren als gelesen:', error)
  }
}

const markAllAsRead = async () => {
  try {
    await axios.post(route('v1.notifications.mark-all-read'))
    props.notifications.data.forEach(notification => {
      notification.read_at = new Date().toISOString()
    })
  } catch (error) {
    console.error('Fehler beim Markieren als gelesen:', error)
  }
}

const handleNotificationClick = async (notification) => {
  try {
    // Markiere als gelesen
    if (!notification.read_at) {
      await markAsRead(notification)
    }

    // Navigiere zum entsprechenden Link
    const link = getNotificationLink(notification)

    if (link) {
      router.visit(link)
    } else {
      console.warn('No link generated, staying on current page')
    }
  } catch (error) {
    console.error('Navigation failed:', error)
    console.error('Error stack:', error.stack)

    // Fallback zur Notifications-Übersicht
    try {
      router.visit(route('notifications.index'))
    } catch (fallbackError) {
      console.error('Even fallback failed:', fallbackError)
    }
  }
}

const getNotificationLink = (notification) => {
  try {
    const data = notification.data
    const type = data.type

    switch (type) {
      case 'member_registered':
        const memberId = data.member?.id

        if (memberId && route().has('members.show')) {
          return route('members.show', memberId)
        }
        if (route().has('members.index')) {
          return route('members.index')
        }
        break

      case 'contract_expiring':
        if (route().has('contracts.index')) {
          return route('contracts.index')
        }
        break

      case 'contract_withdrawn':
        const withdrawnMemberId = data.member?.id
        if (withdrawnMemberId && route().has('members.show')) {
          return route('members.show', withdrawnMemberId)
        }
        if (route().has('members.index')) {
          return route('members.index')
        }
        break

      case 'payment_failed':
        if (route().has('finances.index')) {
          return route('finances.index')
        }
        break

      case 'chargeback_received':
        const chargebackMemberId = data.member?.id
        if (chargebackMemberId && route().has('members.show')) {
          return route('members.show', chargebackMemberId)
        }
        if (route().has('finances.index')) {
          return route('finances.index')
        }
        break

      default:
        console.log('Using default notifications route for type:', type)
    }

    // Fallback zur Notifications-Seite
    return route('notifications.index')

  } catch (error) {
    console.error('Route generation failed:', error)
    console.error('Error details:', error.message, error.stack)
    return null
  }
}

const getTypeText = (type) => {
  const types = {
    'member_registered': 'Neues Mitglied',
    'contract_expiring': 'Vertragsablauf',
    'contract_withdrawn': 'Widerrufsrecht',
    'contract_cancelled': 'Vertragskündigung',
    'suspicious_registration': 'Fraud-Check',
    'payment_failed': 'Mahnung',
    'chargeback_received': 'Rücklastschrift',
    'agent_write_limit_reached': 'Agent-API',
    'announcement': 'Ankündigung',
    'promotion': 'Aktion',
    'system': 'System',
    'reminder': 'Erinnerung'
  }
  return types[type] || type
}

const getTypeBadgeClass = (type) => {
  const classes = {
    'member_registered': 'bg-success-soft text-success-strong',
    'contract_expiring': 'bg-warning-soft text-warning-strong',
    'contract_withdrawn': 'bg-purple-100 text-purple-800',
    'contract_cancelled': 'bg-info-soft text-info-strong',
    'suspicious_registration': 'bg-orange-100 text-orange-800',
    'payment_failed': 'bg-danger-soft text-danger-strong',
    'chargeback_received': 'bg-danger-soft text-danger-strong',
    'agent_write_limit_reached': 'bg-warning-soft text-warning-strong',
    'announcement': 'bg-brand-soft text-brand-ink-strong',
    'promotion': 'bg-purple-100 text-purple-800',
    'system': 'bg-fill text-ink',
    'reminder': 'bg-orange-100 text-orange-800'
  }
  return classes[type] || 'bg-fill text-ink'
}
</script>
