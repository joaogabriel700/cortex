import { addDays, maskDays, type Task } from './tasks'

export const CALENDAR_VIEWS = ['day', 'week', 'month'] as const
export type CalendarView = (typeof CALENDAR_VIEWS)[number]

export const SNAP = 15
export const DEFAULT_MINUTES = 30

export const toMinutes = (time: string) => Number(time.slice(0, 2)) * 60 + Number(time.slice(3, 5))
export const toTime = (minutes: number) =>
  `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`

/** To the quarter hour, inside the day. */
export const snap = (minutes: number, max = 24 * 60 - SNAP) => Math.min(max, Math.max(0, Math.round(minutes / SNAP) * SNAP))

const weekday = (date: string) => (new Date(`${date}T12:00:00Z`).getUTCDay() + 6) % 7 // 0 = Monday
export const monday = (date: string) => addDays(date, -weekday(date))

/** The days on screen. On a phone the week shows three days. */
export function viewDays(view: CalendarView, date: string, narrow = false): string[] {
  const range = (from: string, count: number) => Array.from({ length: count }, (_, i) => addDays(from, i))
  if (view === 'day') return [date]
  if (view === 'week') return narrow ? range(date, 3) : range(monday(date), 7)

  return range(monday(`${date.slice(0, 7)}-01`), 42)
}

/** The previous or next period. */
export function shift(view: CalendarView, date: string, by: 1 | -1, narrow = false): string {
  if (view !== 'month') return addDays(date, by * (view === 'day' ? 1 : narrow ? 3 : 7))
  const [year = 0, month = 1] = date.split('-').map(Number)

  return new Date(Date.UTC(year, month - 1 + by, 1)).toISOString().slice(0, 10)
}

/** Same rule as the API: whether a routine shows on a day. */
export function routineOn(task: Task, date: string): boolean {
  if (!task.start_on || date < task.start_on || (task.ended_on && date > task.ended_on)) return false
  if (task.frequency === 'weekdays') return weekday(date) <= 4
  if (task.frequency === 'days') return maskDays(task.weekdays).includes(weekday(date))

  // "X times a week" has no day it must happen.
  return task.frequency === 'daily'
}

export interface Placed<T> {
  item: T
  start: number
  end: number
  /** Column among the events that overlap, and how many there are. */
  lane: number
  lanes: number
}

/** Events that overlap stand side by side, group by group. */
export function placeEvents<T>(events: readonly { item: T; start: number; minutes: number }[]): Placed<T>[] {
  const sorted = [...events].sort((a, b) => a.start - b.start || b.minutes - a.minutes)
  const placed: Placed<T>[] = []
  let group: Placed<T>[] = []
  let groupEnd = -1
  const close = () => {
    const lanes = Math.max(0, ...group.map((event) => event.lane + 1))
    group.forEach((event) => (event.lanes = lanes))
    group = []
  }
  for (const { item, start, minutes } of sorted) {
    if (start >= groupEnd) close()
    const end = Math.min(24 * 60, start + minutes)
    let lane = 0
    while (group.some((event) => event.lane === lane && event.end > start)) lane++
    const event = { item, start, end, lane, lanes: 1 }
    group.push(event)
    placed.push(event)
    groupEnd = Math.max(groupEnd, end)
  }
  close()

  return placed
}

/** The first free quarter hour from `from` on, for "schedule". */
export function nextFree(busy: readonly { start: number; end: number }[], from: number, minutes = DEFAULT_MINUTES): number {
  for (let start = Math.ceil(from / SNAP) * SNAP; start + minutes <= 24 * 60; start += SNAP) {
    if (!busy.some((event) => event.start < start + minutes && event.end > start)) return start
  }

  return snap(from)
}

/** What GET /tasks/calendar answers. */
export interface CalendarData {
  today: string
  tasks: Task[]
  unscheduled: Task[]
  /** `days`: where each routine shows, by the rule valid on each day. */
  routines: (Task & { done_dates: string[]; days?: string[]; deleted_at?: string | null })[]
  interviews: { id: string; company: string; role: string | null; interview_on: string; interview_time: string | null }[]
}

/**
 * The change of a move or resize. What the gesture did not touch stays exactly as stored: only a
 * new time goes to the quarter hour, and only a new duration has the minimum of one quarter.
 */
export function movedTime(
  task: Pick<Task, 'due_on' | 'start_time' | 'duration_minutes'>, day: string, start: number, minutes: number,
): { due_on: string; start_time: string; duration_minutes: number | null } | null {
  const stored = task.duration_minutes ?? DEFAULT_MINUTES
  const time = task.start_time && start === toMinutes(task.start_time) ? task.start_time : toTime(snap(start))
  const duration = minutes === stored ? task.duration_minutes : Math.min(1440, Math.max(SNAP, minutes))
  if (day === task.due_on && time === task.start_time && duration === task.duration_minutes) return null

  return { due_on: day, start_time: time, duration_minutes: duration }
}
