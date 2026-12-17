import { describe, it, expect } from 'vitest'
import { buildSearchGroups, flattenGroups } from './memberSearchGroups'

const gym = { id: 1, name: 'Studio A' }
const other = (id, name, members) => ({ gym: { id, name }, members })

describe('buildSearchGroups', () => {
  it('lists the current gym first and keeps the order of the others', () => {
    const groups = buildSearchGroups({
      gym,
      members: [{ id: 10 }],
      other_gyms: [other(3, 'Studio B', [{ id: 30 }, { id: 31 }]), other(2, 'Studio C', [{ id: 20 }])],
    }, { showTitles: true })

    expect(groups.map(group => group.title)).toEqual(['Studio A', 'Studio B', 'Studio C'])
    expect(flattenGroups(groups)).toEqual([
      { member: { id: 10 }, switchToGymId: null, index: 0 },
      { member: { id: 30 }, switchToGymId: 3, index: 1 },
      { member: { id: 31 }, switchToGymId: 3, index: 2 },
      { member: { id: 20 }, switchToGymId: 2, index: 3 },
    ])
  })

  it('keeps the current gym without matches when others have some', () => {
    const groups = buildSearchGroups(
      { gym, members: [], other_gyms: [other(2, 'Studio B', [{ id: 20 }])] },
      { showTitles: true },
    )

    expect(groups[0]).toEqual({ key: 'current', title: 'Studio A', rows: [] })
    expect(flattenGroups(groups)[0].index).toBe(0)
  })

  it('leaves out other gyms without matches', () => {
    const groups = buildSearchGroups(
      { gym, members: [{ id: 10 }], other_gyms: [other(2, 'Studio B', [])] },
      { showTitles: true },
    )

    expect(groups.map(group => group.key)).toEqual(['current'])
  })

  it('returns no groups without any match or response', () => {
    expect(buildSearchGroups({ gym, members: [], other_gyms: [] }, { showTitles: true })).toEqual([])
    expect(buildSearchGroups(null)).toEqual([])
    expect(buildSearchGroups({})).toEqual([])
  })

  it('shows no title for a single gym', () => {
    expect(buildSearchGroups({ gym, members: [{ id: 10 }], other_gyms: [] })[0].title).toBeNull()
  })
})
