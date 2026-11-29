import { describe, expect, it } from 'vitest'
import { transactionBody, type Transaction } from '../app/utils/finance'
import { mayRepeatPaidMonth, monthRange, monthTotals, recurrenceBody, shiftMonth, type Occurrence, type RecurrenceDraft } from '../app/utils/recurrence'

const draft: RecurrenceDraft = {
  kind: 'expense', description: ' Aluguel ', amount_cents: 150000, frequency: 'monthly', interval_count: 1, day: 10,
  start_date: '2026-03-07', end_date: '', account_id: 'a', counter_account_id: 'b', category_id: '',
}

describe('recurring entries', () => {
  it('sends the day only where the frequency uses it', () => {
    expect(recurrenceBody(draft)).toMatchObject({ day_of_month: 10, description: 'Aluguel', end_date: null, counter_account_id: null })
    expect(recurrenceBody({ ...draft, frequency: 'weekly' }).day_of_month).toBeNull()
    expect(recurrenceBody({ ...draft, frequency: 'yearly' }).day_of_month).toBe(7)
  })

  it('adds what the month expects and what was paid, without skipped dates or transfers', () => {
    const item = (kind: Occurrence['kind'], status: Occurrence['status'], amount: number, paid?: number) =>
      ({ kind, status, amount_cents: amount, record: paid ? { id: 'r', paid_on: '2026-03-10', amount_cents: paid } : null }) as Occurrence

    expect(monthTotals([
      item('expense', 'confirmed', 1000, 900), item('expense', 'pending', 500), item('expense', 'skipped', 700),
      item('income', 'pending', 3000), item('transfer', 'pending', 9999),
    ])).toEqual({ expense: { expected: 1500, paid: 900 }, income: { expected: 3000, paid: 0 } })
  })

  it('warns only when a paid month may get another due date', () => {
    const before = recurrenceBody(draft)
    expect(mayRepeatPaidMonth(before, recurrenceBody({ ...draft, day: 25 }), true)).toBe(true)
    expect(mayRepeatPaidMonth(before, recurrenceBody({ ...draft, day: 25 }), false)).toBe(false)
    expect(mayRepeatPaidMonth(before, recurrenceBody({ ...draft, amount_cents: 1 }), true)).toBe(false)
  })

  it('moves between months across years', () => {
    expect(shiftMonth('2026-12', 1)).toBe('2027-01')
    expect(monthRange('2028-02')).toEqual({ from: '2028-02-01', to: '2028-02-29' })
  })

  it('keeps the link of a confirmed transaction when it is edited', () => {
    const body = transactionBody(
      { kind: 'expense', occurred_on: '2026-03-10', amount_cents: 1, description: '', notes: '', account_id: 'a', counter_account_id: '', category_id: '' },
      { kind: 'expense', recurrence_occurrence_id: 'occ' } as Transaction,
    )
    expect(body.recurrence_occurrence_id).toBe('occ')
  })
})
