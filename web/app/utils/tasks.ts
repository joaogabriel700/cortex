import type { Synced } from './finance'

export const FREQUENCIES_OF_ROUTINE = ['daily', 'weekdays', 'days', 'weekly_count'] as const
export type RoutineFrequency = (typeof FREQUENCIES_OF_ROUTINE)[number]
/** The suggested areas (decision 17); any other text is accepted. */
export const AREA_KEYS = ['studies', 'work', 'personal', 'faith'] as const

export interface TaskFields {
  title: string
  area: string | null
  kind: 'once' | 'routine'
  due_on: string | null
  completed_on: string | null
  discarded_at: string | null
  frequency: RoutineFrequency | null
  weekdays: number | null
  times_per_week: number | null
  start_on: string | null
  ended_on: string | null
  board_stage: 'doing' | null
  start_time: string | null
  duration_minutes: number | null
  priority: 1 | 2 | 3 | null
  checklist: { title: string; done: boolean }[]
}

export type Task = Synced & TaskFields & { goals?: { id: string; name: string }[] }
export type OnceTask = Task & { done: boolean; late: boolean; moved: boolean }
/** `deleted_at` set: a past day of a routine that was deleted, only to look at. */
export type RoutineTask = Task & { done: boolean; week_done: number; streak: number; deleted_at?: string | null }

export interface Day {
  date: string
  today: string
  routines: RoutineTask[]
  tasks: OnceTask[]
  discarded?: Task[]
  interviews: { id: string; company: string; role: string | null; interview_on: string; interview_time: string | null }[]
  week: { date: string; done: number; total: number }[]
  history: { date: string; done: number; total: number }[]
}

export function taskBody(task: TaskFields): TaskFields {
  const { title, area, kind, due_on, completed_on, discarded_at, frequency, weekdays, times_per_week, start_on, ended_on, board_stage, start_time, duration_minutes, priority, checklist } = task

  return { title, area, kind, due_on, completed_on, discarded_at, frequency, weekdays, times_per_week, start_on, ended_on, board_stage, start_time, duration_minutes, priority, checklist }
}

export const emptyTask: TaskFields = {
  title: '', area: null, kind: 'once', due_on: null, completed_on: null, discarded_at: null, frequency: null,
  weekdays: null, times_per_week: null, start_on: null, ended_on: null, board_stage: null, start_time: null, duration_minutes: null,
  priority: null, checklist: [],
}

/** Bit 0 is Monday, as in the API. */
export const weekdayMask = (chosen: readonly number[]) => chosen.reduce((mask, index) => mask | (1 << index), 0)
export const maskDays = (mask: number | null) => [0, 1, 2, 3, 4, 5, 6].filter((index) => ((mask ?? 0) & (1 << index)) !== 0)

export function addDays(date: string, by: number): string {
  const [year = 0, month = 1, day = 1] = date.split('-').map(Number)

  return new Date(Date.UTC(year, month - 1, day + by)).toISOString().slice(0, 10)
}

/** What counts in a day. "X times a week" counts as done once the week reached its target. */
export function dayProgress(day: Pick<Day, 'routines' | 'tasks'>) {
  const items = [
    ...day.tasks.map((task) => task.done),
    ...day.routines.map((item) => item.done || (item.frequency === 'weekly_count' && item.week_done >= (item.times_per_week ?? 0))),
  ]
  const done = items.filter(Boolean).length

  return { done, total: items.length, percent: items.length ? Math.round((done * 100) / items.length) : 0 }
}
