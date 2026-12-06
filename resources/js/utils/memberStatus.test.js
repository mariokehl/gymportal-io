import { describe, expect, it } from 'vitest'
import memberStatuses from '@/generated/memberStatuses.json'
import {
  statusConfig,
  statusPresentation,
  getStatusText,
  getStatusColor,
  getStatusBadgeClass,
} from './memberStatus'

describe('memberStatus', () => {
  it('has presentation settings for every backend status', () => {
    for (const value of Object.keys(memberStatuses)) {
      expect(statusPresentation[value], `missing presentation for "${value}"`).toMatchObject({
        classes: expect.any(String),
        icon: expect.anything(),
        description: expect.any(String),
      })
    }
  })

  it('has no presentation settings for statuses the backend does not know', () => {
    expect(Object.keys(statusPresentation).sort()).toEqual(Object.keys(memberStatuses).sort())
  })

  it('takes labels and colors from the backend in backend order', () => {
    expect(Object.keys(statusConfig)).toEqual(Object.keys(memberStatuses))
    for (const [value, { label, color }] of Object.entries(memberStatuses)) {
      expect(getStatusText(value)).toBe(label)
      expect(getStatusColor(value)).toBe(color)
    }
  })

  it('falls back for unknown statuses', () => {
    expect(getStatusText('legacy')).toBe('legacy')
    expect(getStatusColor('legacy')).toBe('gray')
    expect(getStatusBadgeClass('legacy')).toBe('bg-fill text-ink-secondary')
  })
})
