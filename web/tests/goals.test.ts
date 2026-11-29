import { describe, expect, it } from 'vitest'
import { monthlyNeeded } from '../app/utils/goals'

describe('goals', () => {
  it('splits what is missing over the months left', () => {
    expect(monthlyNeeded(1000, '2026-11-29', '2027-02-01')).toBe(250)
    expect(monthlyNeeded(1000, '2026-11-29', '2026-01-01')).toBe(1000)
    expect(monthlyNeeded(0, '2026-11-29', '2027-02-01')).toBeNull()
    expect(monthlyNeeded(1000, '2026-11-29', null)).toBeNull()
  })
})
