import { describe, expect, it } from 'vitest'
import paymentStatuses from '@/generated/paymentStatuses.json'
import chargebackStatuses from '@/generated/chargebackStatuses.json'
import refundStatuses from '@/generated/refundStatuses.json'
import {
  paymentStatusPresentation,
  chargebackStatusPresentation,
  refundStatusPresentation,
  getStatusText,
  getStatusColor,
  getStatusBadgeClass,
  isStatusFilled,
} from './paymentStatus'

const types = [
  ['payment', paymentStatuses, paymentStatusPresentation],
  ['chargeback', chargebackStatuses, chargebackStatusPresentation],
  ['refund', refundStatuses, refundStatusPresentation],
]

describe.each(types)('%s statuses', (type, statuses, presentation) => {
  it('have presentation settings for exactly the backend statuses', () => {
    expect(Object.keys(presentation).sort()).toEqual(Object.keys(statuses).sort())
    for (const value of Object.keys(statuses)) {
      expect(presentation[value], `missing presentation for "${value}"`).toMatchObject({
        classes: expect.any(String),
        filled: expect.any(Boolean),
      })
    }
  })

  it('take labels and colors from the backend', () => {
    for (const [value, { label, color }] of Object.entries(statuses)) {
      expect(getStatusText(value, type)).toBe(label)
      expect(getStatusColor(value, type)).toBe(color)
      expect(getStatusBadgeClass(value, type)).toBe(presentation[value].classes)
      expect(isStatusFilled(value, type)).toBe(presentation[value].filled)
    }
  })

  it('fall back for unknown statuses', () => {
    expect(getStatusText('legacy', type)).toBe('legacy')
    expect(getStatusColor('legacy', type)).toBe('gray')
    expect(getStatusBadgeClass('legacy', type)).toBe('bg-fill text-ink')
    expect(isStatusFilled('legacy', type)).toBe(false)
  })
})
