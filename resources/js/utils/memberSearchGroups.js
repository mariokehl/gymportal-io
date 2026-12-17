// Turns the quick search response into the groups shown in the dropdown: the
// current gym first, then every other gym with at least one match.

/**
 * Every row carries a running index across all groups, so the keyboard can
 * move through them as one list. `switchToGymId` is set for members of another
 * gym, whose profile only opens after switching the organization.
 *
 * @param {{ members?: object[], gym?: { id: number, name: string } | null, other_gyms?: { gym: { id: number, name: string }, members: object[] }[] } | null} response
 * @param {{ showTitles?: boolean }} [options] Titles only help users with more than one gym.
 */
export function buildSearchGroups(response, { showTitles = false } = {}) {
  const members = response?.members ?? []
  const otherGyms = (response?.other_gyms ?? []).filter(({ members: matches }) => matches.length > 0)

  if (members.length === 0 && otherGyms.length === 0) return []

  let index = 0
  const toRows = (matches, switchToGymId) => matches.map(member => ({ member, switchToGymId, index: index++ }))

  // The current gym stays visible without a match, so it is obvious that all
  // following members belong to other gyms.
  return [
    {
      key: 'current',
      title: showTitles ? response.gym?.name ?? null : null,
      rows: toRows(members, null),
    },
    ...otherGyms.map(({ gym, members: matches }) => ({
      key: `gym-${gym.id}`,
      title: gym.name,
      rows: toRows(matches, gym.id),
    })),
  ]
}

export function flattenGroups(groups) {
  return groups.flatMap(group => group.rows)
}
