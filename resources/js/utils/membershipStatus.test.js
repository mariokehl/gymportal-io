import { describe, it, expect } from 'vitest'
import membershipStatuses from '@/generated/membershipStatuses.json'
import {
  MEMBERSHIP_STATUSES,
  membershipStatusPresentation,
  membershipStatusOption,
} from '@/utils/membershipStatus'

describe('membershipStatusOption', () => {
  it('returns the label and badge of a known status', () => {
    expect(membershipStatusOption('pending')).toMatchObject({
      label: 'Ausstehend',
      badgeClass: 'bg-orange-100 text-orange-800'
    })
  })

  it('falls back to the raw value on a neutral badge', () => {
    expect(membershipStatusOption('unknown')).toMatchObject({
      label: 'unknown',
      badgeClass: 'bg-fill text-ink'
    })
  })
})

describe('MEMBERSHIP_STATUSES', () => {
  it('has badge styling for exactly the backend statuses', () => {
    expect(Object.keys(membershipStatusPresentation).sort()).toEqual(Object.keys(membershipStatuses).sort())
    for (const value of Object.keys(membershipStatuses)) {
      expect(membershipStatusPresentation[value], `missing presentation for "${value}"`).toMatchObject({
        dotClass: expect.any(String),
        badgeClass: expect.any(String),
      })
    }
  })

  it('takes labels from the backend in backend order', () => {
    expect(MEMBERSHIP_STATUSES.map((option) => option.value)).toEqual(Object.keys(membershipStatuses))
    for (const option of MEMBERSHIP_STATUSES) {
      expect(option.label).toBe(membershipStatuses[option.value].label)
    }
  })
})
