import { describe, expect, it } from 'vitest'
import { purchaseBody, visibleInvoices, type Invoice, type PurchaseDraft } from '../app/utils/cards'
import { recurrenceBody, type RecurrenceDraft } from '../app/utils/recurrence'

const draft: PurchaseDraft = {
  card_id: 'c', kind: 'purchase', category_id: '', description: ' TV ', purchased_on: '2026-03-10',
  amount_cents: 10000, amount_is: 'total', installments: 12, current: 5,
}

describe('cards', () => {
  it('sends the sum of the installments still to come', () => {
    expect(purchaseBody(draft)).toMatchObject({ total_cents: 10000, installment_count: 12, first_installment_number: 5, category_id: null })
    expect(purchaseBody({ ...draft, amount_is: 'installment' }).total_cents).toBe(80000)
  })

  it('hides empty invoices that are not open', () => {
    const invoice = (status: string, items: number) => ({ status, items_cents: items, paid_cents: 0, remaining_cents: 0 }) as Invoice
    expect(visibleInvoices([invoice('paid', 0), invoice('open', 0), invoice('paid', 5)])).toHaveLength(2)
  })

  it('puts a recurring expense on a card instead of an account', () => {
    const recurrence: RecurrenceDraft = {
      kind: 'expense', description: '', amount_cents: 1, frequency: 'monthly', interval_count: 1, day: 1, start_date: '2026-01-01',
      end_date: '', account_id: 'a', card_id: 'c', counter_account_id: '', category_id: '',
    }
    expect(recurrenceBody(recurrence)).toMatchObject({ account_id: null, card_id: 'c' })
    expect(recurrenceBody({ ...recurrence, kind: 'income' })).toMatchObject({ account_id: 'a', card_id: null })
  })
})
