import { describe, expect, it } from 'vitest'
import { budgetId, progress } from '../app/utils/planning'

describe('month planning', () => {
  it('builds the id the server expects (vector of sync.md §6)', async () => {
    const id = (n: string) => `019a1b00-0000-7000-8000-0000000000${n}`
    expect(await budgetId(id('01'), id('50'), '2026-11-01', 'BRL')).toBe('e1954d26-4fad-5712-85a0-fdafc872c955')
  })

  it('shows how much of the plan was used', () => {
    expect(progress({ planned_cents: 1000, actual_cents: 250 })).toEqual({ percent: 25, over: false })
    expect(progress({ planned_cents: 1000, actual_cents: 1500 })).toEqual({ percent: 100, over: true })
    expect(progress({ planned_cents: 0, actual_cents: 5 })).toEqual({ percent: 100, over: true })
  })
})
