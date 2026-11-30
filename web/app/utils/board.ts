import { addDays, type Task, type TaskFields } from './tasks'

/** The columns of the approved prototype. "Doing" shows a warning above its limit. */
export const COLUMNS = ['inbox', 'todo', 'doing', 'done'] as const
export type Column = (typeof COLUMNS)[number]
export const DOING_LIMIT = 3
/** Older finished tasks leave the board. */
const DONE_DAYS = 14

export function columnOf(task: Task): Column {
  if (task.completed_on) return 'done'
  if (task.board_stage === 'doing') return 'doing'

  return task.due_on ? 'todo' : 'inbox'
}

export function boardColumns(tasks: readonly Task[], today: string) {
  const mine = tasks.filter((task) => task.kind === 'once' && !task.discarded_at)

  return COLUMNS.map((column) => ({
    column,
    items: mine
      .filter((task) => columnOf(task) === column && (column !== 'done' || task.completed_on! >= addDays(today, -DONE_DAYS)))
      .sort((a, b) => (a.due_on ?? '').localeCompare(b.due_on ?? '') || a.id.localeCompare(b.id)),
  }))
}

/** What changes in the record to put it in a column; "done" is marked apart. */
export function moveChanges(task: Task, column: Exclude<Column, 'done'>, today: string): Partial<TaskFields> {
  if (column === 'inbox') return { due_on: null, board_stage: null, start_time: null, duration_minutes: null }

  return { due_on: task.due_on ?? today, board_stage: column === 'doing' ? 'doing' : null }
}
