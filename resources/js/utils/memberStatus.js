// utils/memberStatus.js
// Gemeinsame Utilities für Member-Status, die in mehreren Komponenten verwendet werden

import {
  UserCheck, UserX, Pause, Clock, AlertTriangle, ShieldX, UserRound
} from '@lucide/vue'
import { formatDate, formatDateTime, formatTime, formatRelativeTime } from './formatters'

// Labels and colors come from the backend (App\Enums\MemberStatus) via a
// generated file; regenerate it with `ddev artisan gpio:export-enums`.
import memberStatuses from '@/generated/memberStatuses.json'

/**
 * Presentation-only settings per status (badge classes, icon, short hint for
 * the status menu). Every backend status needs an entry here; a Vitest test
 * enforces that.
 */
export const statusPresentation = {
  active: {
    classes: 'bg-success-soft text-success',
    icon: UserCheck,
    description: 'Vollzugriff auf alle Dienste'
  },
  inactive: {
    classes: 'bg-fill text-ink-secondary',
    icon: UserX,
    description: 'Kein Zugriff, keine laufenden Kosten'
  },
  paused: {
    classes: 'bg-warning-soft text-warning',
    icon: Pause,
    description: 'Temporär ausgesetzt'
  },
  pending: {
    classes: 'bg-orange-100 text-orange-700',
    icon: Clock,
    description: 'Wartet auf Aktivierung'
  },
  overdue: {
    classes: 'bg-danger-soft text-danger',
    icon: AlertTriangle,
    description: 'Zahlungen ausstehend'
  },
  blocked: {
    classes: 'bg-inverse text-white',
    icon: ShieldX,
    description: 'Mitglied ist gesperrt'
  },
  extern: {
    classes: 'bg-info-soft text-info',
    icon: UserRound,
    description: 'Laufkunde, kein reguläres Mitglied'
  }
}

/**
 * Status-Konfiguration mit allen relevanten Daten, in Backend-Reihenfolge
 */
export const statusConfig = Object.fromEntries(
  Object.entries(memberStatuses).map(([value, { label, color }]) => [
    value,
    { label, color, ...statusPresentation[value] }
  ])
)

/**
 * Gibt den lokalisierten Text für einen Status zurück
 */
export function getStatusText(status) {
  return statusConfig[status]?.label || status
}

/**
 * Gibt die CSS-Klassen für einen Status-Badge zurück
 */
export function getStatusBadgeClass(status) {
  return statusConfig[status]?.classes || 'bg-fill text-ink-secondary'
}

/**
 * Gibt das Icon für einen Status zurück
 */
export function getStatusIcon(status) {
  return statusConfig[status]?.icon || null
}

/**
 * Gibt die Farbe für einen Status zurück (für dynamische Styles)
 */
export function getStatusColor(status) {
  return statusConfig[status]?.color || 'gray'
}

/**
 * Gibt die Beschreibung für einen Status zurück
 */
export function getStatusDescription(status) {
  return statusConfig[status]?.description || ''
}

/**
 * Validiert ob ein Status-Übergang erlaubt ist
 */
export function canTransitionStatus(fromStatus, toStatus, memberData = {}) {
  // Gleicher Status ist nicht erlaubt
  if (fromStatus === toStatus) return false

  // Spezifische Validierungen
  if (toStatus === 'inactive') {
    // Prüfe auf aktive Mitgliedschaften
    if (memberData.hasActiveMembership) return false
    // Prüfe auf ausstehende Zahlungen
    if (memberData.hasPendingPayments) return false
  }

  if (toStatus === 'active' && fromStatus === 'pending') {
    // Prüfe SEPA-Mandat und Zahlungsmethode
    if (memberData.needsSepaMandate) return false
    if (!memberData.hasActivePaymentMethod) return false
  }

  // Weitere Validierungen...

  return true
}

/**
 * Gibt alle möglichen Status-Optionen zurück
 */
export function getAllStatusOptions() {
  return Object.entries(statusConfig).map(([value, config]) => ({
    value,
    ...config
  }))
}

/**
 * Export als Default-Objekt für einfachen Import
 */
export default {
  statusConfig,
  getStatusText,
  getStatusBadgeClass,
  getStatusIcon,
  getStatusColor,
  getStatusDescription,
  canTransitionStatus,
  getAllStatusOptions
}

// Re-export formatter functions for backward compatibility
export { formatDate, formatDateTime, formatTime, formatRelativeTime }
