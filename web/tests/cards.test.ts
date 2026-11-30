import { describe, expect, it } from 'vitest'
import { ApiError } from '../app/utils/api-client'
import { overpayment, forgetPayment, paidInvoiceMonths, paymentAttempt, purchaseBody, purchaseEdit, visibleInvoices, type Purchase, type Invoice, type PurchaseDraft } from '../app/utils/cards'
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

  it('keeps the links of the purchase being edited', () => {
    const stored = { recurrence_occurrence_id: 'o', plan_item_id: null } as Purchase
    expect(purchaseEdit(draft, stored)).toMatchObject({ recurrence_occurrence_id: 'o', plan_item_id: null, total_cents: 10000 })
  })

  it('reads which paid invoices a refused change would touch', () => {
    const refused = new ApiError(409, 'paid_invoice_change', undefined, [], undefined, undefined, { invoices: [{ reference_month: '2026-03-01' }] })
    expect(paidInvoiceMonths(refused)).toEqual(['2026-03-01'])
    expect(paidInvoiceMonths(new ApiError(409, 'write_rejected'))).toBeNull()
  })

  it('reuses the payment id until the invoice shows it', () => {
    const kept = new Map<string, string>()
    const storage = () => ({ getItem: (k: string) => kept.get(k) ?? null, setItem: (k: string, v: string) => void kept.set(k, v), removeItem: () => {} })
    let n = 0
    const next = () => `id-${++n}`
    expect(paymentAttempt(storage, 'inv', [], next)).toBe('id-1')
    expect(paymentAttempt(storage, 'inv', [], next)).toBe('id-1')
    expect(paymentAttempt(storage, 'inv', ['id-1'], next)).toBe('id-2')
  })

  it('uses a new payment id after the attempt is over, so a deleted payment is never sent again', () => {
    const kept = new Map<string, string>()
    const storage = () => ({ getItem: (k: string) => kept.get(k) ?? null, setItem: (k: string, v: string) => void kept.set(k, v), removeItem: (k: string) => void kept.delete(k) })
    let n = 0
    const next = () => `pay-${++n}`
    expect(paymentAttempt(storage, 'inv-2', [], next)).toBe('pay-1')
    forgetPayment(storage, 'inv-2')
    expect(kept.size).toBe(0)
    // The payment was deleted: the invoice no longer lists it, and its id must not come back.
    expect(paymentAttempt(storage, 'inv-2', [], next)).toBe('pay-2')
  })

  it('knows when a payment goes beyond the invoice', () => {
    expect([overpayment(500, 500), overpayment(501, 500), overpayment(100, 0), overpayment(100, -50)]).toEqual([0, 1, 100, 100])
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
