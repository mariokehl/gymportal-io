// Labels come from the backend (App\Enums\MembershipStatus) via a generated
// file; regenerate it with `ddev artisan gpio:export-enums`.
import membershipStatuses from '@/generated/membershipStatuses.json'

/**
 * Badge styling per membership status. Every backend status needs an entry
 * here; a Vitest test enforces that.
 */
export const membershipStatusPresentation = {
  active: { dotClass: 'bg-success-solid', badgeClass: 'bg-success-soft text-success-strong' },
  paused: { dotClass: 'bg-warning-solid', badgeClass: 'bg-warning-soft text-warning-strong' },
  cancelled: { dotClass: 'bg-danger-solid', badgeClass: 'bg-danger-soft text-danger-strong' },
  expired: { dotClass: 'bg-gray-500', badgeClass: 'bg-fill text-ink' },
  pending: { dotClass: 'bg-orange-500', badgeClass: 'bg-orange-100 text-orange-800' },
  withdrawn: { dotClass: 'bg-purple-500', badgeClass: 'bg-purple-100 text-purple-800' },
}

/**
 * Statuses a membership can have, with their label and badge styling, in
 * backend order.
 */
export const MEMBERSHIP_STATUSES = Object.entries(membershipStatuses).map(([value, { label }]) => ({
  value,
  label,
  ...membershipStatusPresentation[value],
}))

/**
 * Label and badge styling of a membership status. Unknown statuses fall back
 * to the raw value on a neutral badge.
 *
 * @param {string} status
 * @returns {{value: string, label: string, dotClass: string, badgeClass: string}}
 */
export function membershipStatusOption(status) {
  return MEMBERSHIP_STATUSES.find((option) => option.value === status)
    || { value: status, label: status, dotClass: 'bg-gray-500', badgeClass: 'bg-fill text-ink' }
}
