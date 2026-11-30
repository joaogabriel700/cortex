import { describe, expect, it } from 'vitest'
import { boardColumns, moveChanges } from '../app/utils/board'
import { movedTime, nextFree, placeEvents, shift, snap, toTime, viewDays } from '../app/utils/calendar'
import { emptyTask, type Task } from '../app/utils/tasks'

const task = (id: string, extra: Partial<Task>) => ({ ...emptyTask, id, ...extra }) as Task

describe('board', () => {
  it('puts each task in its column and moves it', () => {
    const columns = boardColumns([
      task('a', {}), task('b', { due_on: '2026-03-18' }), task('c', { due_on: '2026-03-18', board_stage: 'doing' }),
      task('d', { completed_on: '2026-03-17' }), task('e', { completed_on: '2026-01-01' }), task('f', { discarded_at: 'x' }),
    ], '2026-03-18')
    expect(columns.map((column) => column.items.map((item) => item.id))).toEqual([['a'], ['b'], ['c'], ['d']])
    expect(moveChanges(task('a', {}), 'doing', '2026-03-18')).toEqual({ due_on: '2026-03-18', board_stage: 'doing' })
    expect(moveChanges(task('b', { due_on: '2026-03-20' }), 'inbox', '2026-03-18')).toMatchObject({ due_on: null, start_time: null })
  })
})

describe('calendar', () => {
  it('shows the days of each view and moves between periods', () => {
    expect(viewDays('week', '2026-03-18')).toHaveLength(7)
    expect([viewDays('week', '2026-03-18')[0], viewDays('week', '2026-03-18', true)]).toEqual(['2026-03-16', ['2026-03-18', '2026-03-19', '2026-03-20']])
    expect(viewDays('month', '2026-03-18')).toHaveLength(42)
    expect(viewDays('month', '2026-03-18')[0]).toBe('2026-02-23')
    expect(shift('month', '2026-12-31', 1)).toBe('2027-01-01')
  })

  it('keeps the exact time and duration when only the day changes', () => {
    const stored = { due_on: '2026-03-18', start_time: '09:10', duration_minutes: 5 }
    expect(movedTime(stored, '2026-03-19', 550, 5)).toEqual({ due_on: '2026-03-19', start_time: '09:10', duration_minutes: 5 })
    expect(movedTime(stored, '2026-03-18', 550, 5)).toBeNull()
    expect(movedTime(stored, '2026-03-18', 565, 5)).toMatchObject({ start_time: '09:30', duration_minutes: 5 })
    expect(movedTime({ ...stored, duration_minutes: null }, '2026-03-19', 550, 30)!.duration_minutes).toBeNull()
  })

  it('snaps to quarters, puts overlaps side by side and finds a free time', () => {
    expect([toTime(snap(547)), toTime(snap(9999))]).toEqual(['09:00', '23:45'])
    const placed = placeEvents([{ item: 'a', start: 540, minutes: 60 }, { item: 'b', start: 570, minutes: 60 }, { item: 'c', start: 700, minutes: 30 }])
    expect(placed.map((event) => [event.item, event.lane, event.lanes])).toEqual([['a', 0, 2], ['b', 1, 2], ['c', 0, 1]])
    expect(nextFree([{ start: 540, end: 600 }], 541)).toBe(600)
  })
})
