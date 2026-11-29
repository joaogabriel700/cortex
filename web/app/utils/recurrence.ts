import type { CategoryKind, Synced, TxKind } from './finance'

export const FREQUENCIES = ['weekly', 'monthly', 'yearly'] as const
export type Frequency = (typeof FREQUENCIES)[number]

export interface RecurrenceFields {
  kind: TxKind
  description: string
  amount_cents: number
  frequency: Frequency
  interval_count: number
  day_of_month: number | null
  start_date: string
  end_date: string | null
  account_id: string | null
  counter_account_id: string | null
  category_id: string | null
  card_id: string | null
  // Not accepted by the API yet: always null.
  investment_product_id: null
}
export type Recurrence = Synced & RecurrenceFields

export interface Occurrence {
  id: string
  recurrence_id: string
  due_on: string
  amount_cents: number
  status: 'pending' | 'confirmed' | 'skipped'
  description: string
  kind: TxKind
  account_id: string | null
  card_id: string | null
  skipped_at: string | null
  sync_version: number
  record: { id: string; paid_on: string; amount_cents: number } | null
}

export interface RecurrenceDraft {
  kind: TxKind
  description: string
  amount_cents: number
  frequency: Frequency
  interval_count: number
  day: number
  start_date: string
  end_date: string
  account_id: string
  /** Chosen instead of the account, for an expense. */
  card_id?: string
  counter_account_id: string
  category_id: string
}

/** Weekly follows the weekday of the start date; yearly, its day and month. */
export function recurrenceBody(draft: RecurrenceDraft): RecurrenceFields {
  const transfer = draft.kind === 'transfer'
  const day = { weekly: null, monthly: draft.day, yearly: Number(draft.start_date.slice(8, 10)) }[draft.frequency]

  return {
    kind: draft.kind,
    description: draft.description.trim(),
    amount_cents: draft.amount_cents,
    frequency: draft.frequency,
    interval_count: draft.interval_count,
    day_of_month: day,
    start_date: draft.start_date,
    end_date: draft.end_date || null,
    account_id: draft.kind === 'expense' && draft.card_id ? null : draft.account_id || null,
    counter_account_id: transfer ? draft.counter_account_id || null : null,
    category_id: transfer ? null : ((draft.category_id || null) as string | null),
    card_id: (draft.kind === 'expense' && draft.card_id) || null,
    investment_product_id: null,
  }
}

/** What the month expects and what was already paid. Transfers move money, they are neither. */
export function monthTotals(occurrences: readonly Occurrence[]) {
  const sum = (kind: CategoryKind) => {
    const mine = occurrences.filter((item) => item.kind === kind && item.status !== 'skipped')

    return {
      expected: mine.reduce((total, item) => total + item.amount_cents, 0),
      paid: mine.reduce((total, item) => total + (item.record?.amount_cents ?? 0), 0),
    }
  }

  return { expense: sum('expense'), income: sum('income') }
}

/** "2026-12" moved by a number of months. */
export function shiftMonth(month: string, by: number): string {
  const [year = 0, number = 1] = month.split('-').map(Number)

  return new Date(Date.UTC(year, number - 1 + by, 1)).toISOString().slice(0, 7)
}

export function monthRange(month: string): { from: string; to: string } {
  const [year = 0, number = 1] = month.split('-').map(Number)

  return { from: `${month}-01`, to: new Date(Date.UTC(year, number, 0)).toISOString().slice(0, 10) }
}

/**
 * A paid month keeps its payment: a new day (or frequency or start) can add another due date in
 * the same month.
 */
export function mayRepeatPaidMonth(before: RecurrenceFields, after: RecurrenceFields, paidThisMonth: boolean): boolean {
  const changed =
    before.day_of_month !== after.day_of_month || before.frequency !== after.frequency || before.start_date !== after.start_date

  return paidThisMonth && changed
}
