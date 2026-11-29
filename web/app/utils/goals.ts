import type { Synced } from './finance'

export interface GoalFields {
  name: string
  /** Null: a goal without money. */
  unit_price_cents: number | null
  quantity: number
  saved_cents: number
  currency: string
  priority: number
  link: string | null
  target_date: string | null
  purchased_at: string | null
  account_id: string | null
  investment_product_id: string | null
  task_ids: string[]
  course_ids: string[]
}

export interface GoalPart {
  type: 'money' | 'tasks' | 'habits' | 'courses'
  done: number
  total: number
  percent: number
}
export type Goal = Synced & GoalFields & { target_cents: number | null; current_cents: number; progress: { percent: number; parts: GoalPart[] } }

export function goalBody(goal: GoalFields): GoalFields {
  const { name, unit_price_cents, quantity, saved_cents, currency, priority, link, target_date, purchased_at, account_id, investment_product_id, task_ids, course_ids } = goal

  return { name, unit_price_cents, quantity, saved_cents, currency, priority, link, target_date, purchased_at, account_id, investment_product_id, task_ids, course_ids }
}

/** What to save each month, this one included, to reach the goal by its date. Null without a date or with nothing left. */
export function monthlyNeeded(missing: number, today: string, targetDate: string | null): number | null {
  if (!targetDate || missing <= 0) return null
  const index = (date: string) => Number(date.slice(0, 4)) * 12 + Number(date.slice(5, 7))

  return Math.ceil(missing / Math.max(1, index(targetDate) - index(today) + 1))
}
