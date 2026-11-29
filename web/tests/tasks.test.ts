import { describe, expect, it } from 'vitest'
import { addDays, dayProgress, maskDays, weekdayMask, type OnceTask, type RoutineTask } from '../app/utils/tasks'

describe('tasks', () => {
  it('keeps the weekdays as the API does, Monday first', () => {
    expect(weekdayMask([0, 2, 6])).toBe(1 + 4 + 64)
    expect(maskDays(69)).toEqual([0, 2, 6])
    expect(addDays('2026-12-31', 1)).toBe('2027-01-01')
  })

  it('counts a weekly target already reached as done', () => {
    const routine = { done: false, frequency: 'weekly_count', week_done: 3, times_per_week: 3 } as RoutineTask
    expect(dayProgress({ routines: [routine], tasks: [{ done: false } as OnceTask] })).toEqual({ done: 1, total: 2, percent: 50 })
  })
})
