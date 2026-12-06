// utils/paymentStatus.js
// Gemeinsame Utilities für Payment-Status, analog zu memberStatus.js

// Labels and colors come from the backend (App\Enums\PaymentStatus,
// ChargebackStatus, RefundStatus) via generated files; regenerate them with
// `ddev artisan gpio:export-enums`.
import paymentStatuses from '@/generated/paymentStatuses.json'
import chargebackStatuses from '@/generated/chargebackStatuses.json'
import refundStatuses from '@/generated/refundStatuses.json'

/**
 * Presentation-only settings per status (badge classes, filled circle icon).
 * Every backend status needs an entry; a Vitest test enforces that.
 */
export const paymentStatusPresentation = {
  pending: { classes: 'bg-warning-soft text-warning-strong', filled: false },
  paid: { classes: 'bg-success-soft text-success-strong', filled: true },
  completed: { classes: 'bg-success-soft text-success-strong', filled: true },
  failed: { classes: 'bg-danger-soft text-danger-strong', filled: true },
  refunded: { classes: 'bg-brand-soft text-brand-ink-strong', filled: true },
  partially_refunded: { classes: 'bg-brand-soft text-brand-ink-strong', filled: true },
  chargeback: { classes: 'bg-danger-soft text-danger-strong', filled: true },
  expired: { classes: 'bg-fill text-ink', filled: false },
  canceled: { classes: 'bg-danger-soft text-danger-strong', filled: true },
  unknown: { classes: 'bg-fill text-ink', filled: false }
}

export const chargebackStatusPresentation = {
  received: { classes: 'bg-danger-soft text-danger-strong', filled: true },
  accepted: { classes: 'bg-fill text-ink', filled: true },
  disputed: { classes: 'bg-warning-soft text-warning-strong', filled: false },
  reversed: { classes: 'bg-success-soft text-success-strong', filled: true }
}

export const refundStatusPresentation = {
  pending: { classes: 'bg-warning-soft text-warning-strong', filled: false },
  processing: { classes: 'bg-brand-soft text-brand-ink-strong', filled: false },
  refunded: { classes: 'bg-success-soft text-success-strong', filled: true },
  failed: { classes: 'bg-danger-soft text-danger-strong', filled: true }
}

/**
 * Merges the backend labels/colors with the local presentation settings.
 */
function buildConfig(statuses, presentation) {
  return Object.fromEntries(
    Object.entries(statuses).map(([value, { label, color }]) => [
      value,
      { label, color, ...presentation[value] }
    ])
  )
}

/**
 * Status-Konfiguration für Zahlungen (App\Models\Payment)
 */
export const statusConfig = buildConfig(paymentStatuses, paymentStatusPresentation)

/**
 * Status-Konfiguration für Rückbuchungen (App\Models\Chargeback)
 */
export const chargebackStatusConfig = buildConfig(chargebackStatuses, chargebackStatusPresentation)

/**
 * Status-Konfiguration für Erstattungen (App\Models\Refund)
 */
export const refundStatusConfig = buildConfig(refundStatuses, refundStatusPresentation)

/**
 * Wählt die passende Konfiguration anhand des Typs (payment | chargeback | refund)
 */
function configFor(type) {
  if (type === 'chargeback') return chargebackStatusConfig
  if (type === 'refund') return refundStatusConfig
  return statusConfig
}

/**
 * Gibt den lokalisierten Text für einen Status zurück
 */
export function getStatusText(status, type = 'payment') {
  return configFor(type)[status]?.label || status
}

/**
 * Gibt die CSS-Klassen für einen Status-Badge zurück
 */
export function getStatusBadgeClass(status, type = 'payment') {
  return configFor(type)[status]?.classes || 'bg-fill text-ink'
}

/**
 * Gibt die Farbe für einen Status zurück (für dynamische Styles)
 */
export function getStatusColor(status, type = 'payment') {
  return configFor(type)[status]?.color || 'gray'
}

/**
 * Gibt zurück, ob das Kreis-Icon ausgefüllt dargestellt werden soll
 */
export function isStatusFilled(status, type = 'payment') {
  return configFor(type)[status]?.filled ?? false
}

export default {
  statusConfig,
  chargebackStatusConfig,
  refundStatusConfig,
  getStatusText,
  getStatusBadgeClass,
  getStatusColor,
  isStatusFilled
}
