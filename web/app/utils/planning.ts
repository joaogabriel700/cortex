import type { CategoryKind, Synced } from './finance'
import { uuidv5 } from './uuid5'

export interface Budget extends Synced {
  category_id: string
  month: string
  currency: string
  amount_cents: number
}

export interface CategoryPlannedActual {
  root_id: string | null
  kind: CategoryKind
  planned_cents: number
  actual_cents: number
}

export interface MonthView {
  totals: {
    month: string
    currency: string
    income_planned_cents: number
    income_actual_cents: number
    expense_planned_cents: number
    expense_actual_cents: number
  }
  categories: CategoryPlannedActual[]
}

/** The id the server expects (sync.md §6): one budget per user, category, month and currency. */
export const budgetId = (userId: string, categoryId: string, month: string, currency: string) =>
  uuidv5(`budget|${userId}|${categoryId}|${month}|${currency}`)

/** Share of the planned amount already used, 0 to 100, and whether it went over. */
export function progress(row: Pick<CategoryPlannedActual, 'planned_cents' | 'actual_cents'>) {
  const over = row.actual_cents > row.planned_cents
  if (row.planned_cents <= 0) return { percent: row.actual_cents > 0 ? 100 : 0, over }

  return { percent: Math.min(100, Math.max(0, Math.round((row.actual_cents * 100) / row.planned_cents))), over }
}
