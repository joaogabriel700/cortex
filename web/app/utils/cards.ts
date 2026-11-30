import { ApiError } from './api-client'
import type { Synced, Transaction } from './finance'

export interface CardFields {
  name: string
  institution: string | null
  last_four: string | null
  currency: string
  closing_day: number
  due_day: number
  credit_limit_cents: number | null
  default_payment_account_id: string | null
  archived_at: string | null
}

export type InvoiceStatus = 'open' | 'closed' | 'partial' | 'paid' | 'overdue'

export interface Invoice {
  sync_version: number
  id: string
  card_id: string
  reference_month: string
  closing_date: string
  due_date: string
  status: InvoiceStatus
  items_cents: number
  paid_cents: number
  previous_balance_cents: number
  remaining_cents: number
  own_open_cents: number
}

export type Card = Synced & CardFields

export type CardSummary = Card & {
  open_invoice: Invoice | null
  days_to_closing: number | null
  used_limit_cents: number
  available_limit_cents: number | null
  overdue: Invoice[]
}

export interface InvoiceItem {
  purchase_id: string
  purchase_sync_version: number
  purchased_on: string
  description: string
  kind: 'purchase' | 'refund'
  number: number
  installment_count: number
  amount_cents: number
  recurring: boolean
}

export type InvoiceDetail = Invoice & { items: InvoiceItem[]; payments: Transaction[] }

// A PUT replaces the whole record: only the writable fields go.
export function cardBody(card: CardFields): CardFields {
  const { name, institution, last_four, currency, closing_day, due_day, credit_limit_cents, default_payment_account_id, archived_at } = card

  return { name, institution, last_four, currency, closing_day, due_day, credit_limit_cents, default_payment_account_id, archived_at }
}

export interface PurchaseDraft {
  card_id: string
  kind: 'purchase' | 'refund'
  category_id: string
  description: string
  purchased_on: string
  /** Value of each installment still to come, or of the whole purchase. */
  amount_cents: number
  /** What the amount is: the whole purchase or one installment. */
  amount_is: 'total' | 'installment'
  installments: number
  /** The first installment that is not paid yet. */
  current: number
}

/** The API receives the sum of the tracked installments and splits it. */
export function purchaseBody(draft: PurchaseDraft): {
  card_id: string
  category_id: string | null
  kind: 'purchase' | 'refund'
  description: string
  purchased_on: string
  total_cents: number
  installment_count: number
  first_installment_number: number
  recurrence_occurrence_id: string | null
  plan_item_id: string | null
} {
  const tracked = draft.installments - draft.current + 1

  return {
    card_id: draft.card_id,
    category_id: draft.category_id || null,
    kind: draft.kind,
    description: draft.description.trim(),
    purchased_on: draft.purchased_on,
    total_cents: draft.amount_is === 'installment' ? draft.amount_cents * tracked : draft.amount_cents,
    installment_count: draft.installments,
    first_installment_number: draft.current,
    recurrence_occurrence_id: null,
    plan_item_id: null,
  }
}

export type Purchase = Synced & ReturnType<typeof purchaseBody>

/** An edit sends the whole purchase: the links to a recurrence or a plan item stay as they are. */
export function purchaseEdit(draft: PurchaseDraft, stored: Purchase) {
  return {
    ...purchaseBody(draft),
    recurrence_occurrence_id: stored.recurrence_occurrence_id,
    plan_item_id: stored.plan_item_id,
  }
}

/** Reference months of the paid invoices a refused change would touch; null for any other error. */
export function paidInvoiceMonths(error: unknown): string[] | null {
  if (!(error instanceof ApiError) || error.code !== 'paid_invoice_change') return null
  const list = Array.isArray(error.problem.invoices) ? (error.problem.invoices as { reference_month: string }[]) : []

  return list.map((item) => item.reference_month)
}

export const monthName = (reference: string, locale: string) =>
  new Intl.DateTimeFormat(locale, { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(`${reference}T12:00:00Z`))

/** Invoices worth showing: an empty one (its purchase was removed) only while it is open. */
export const visibleInvoices = (invoices: readonly Invoice[]) =>
  invoices.filter((item) => item.status === 'open' || item.items_cents !== 0 || item.paid_cents !== 0 || item.remaining_cents !== 0)

export const INVOICE_TONE: Record<InvoiceStatus, 'neutral' | 'info' | 'warning' | 'success' | 'danger'> = {
  open: 'info', closed: 'warning', partial: 'warning', paid: 'success', overdue: 'danger',
}

export interface AttemptStorage {
  getItem: (key: string) => string | null
  setItem: (key: string, value: string) => void
  removeItem: (key: string) => void
}

const memory = new Map<string, string>()
const attemptKey = (invoiceId: string) => `cortex-payment-${invoiceId}`

/**
 * Call when the attempt is over: paid, or the server refused an id the invoice does not show
 * (a payment that was deleted). The next payment gets a new id.
 */
export function forgetPayment(storage: () => AttemptStorage | null, invoiceId: string): void {
  const key = attemptKey(invoiceId)
  memory.delete(key)
  try {
    storage()?.removeItem(key)
  } catch {
    // Storage blocked: only the memory held it.
  }
}

/**
 * The id of the payment of an invoice that is not confirmed yet. It stays the same when the
 * answer gets lost, even after closing the window or reloading, so trying again never pays
 * twice. forgetPayment() drops it once its fate is known.
 */
export function paymentAttempt(
  storage: () => AttemptStorage | null,
  invoiceId: string,
  recorded: readonly string[],
  newId: () => string,
): string {
  const key = attemptKey(invoiceId)
  let stored: string | null = memory.get(key) ?? null
  try {
    stored = storage()?.getItem(key) ?? stored
  } catch {
    // Storage blocked: the memory of the tab still covers closing the window.
  }
  const id = stored && !recorded.includes(stored) ? stored : newId()
  memory.set(key, id)
  try {
    storage()?.setItem(key, id)
  } catch {
    // Same as above.
  }

  return id
}

/** How much a payment goes beyond what the invoice still asks; 0 when it does not. */
export const overpayment = (cents: number, remainingCents: number) => Math.max(0, cents - Math.max(0, remainingCents))
