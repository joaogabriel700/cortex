// Records of the API (AccountFields, CategoryFields, TransactionFields) and the pure rules of the screens.

export const ACCOUNT_TYPES = ['checking', 'savings', 'cash', 'digital_wallet', 'other'] as const
export type AccountType = (typeof ACCOUNT_TYPES)[number]
export const TX_KINDS = ['income', 'expense', 'transfer'] as const
export type TxKind = (typeof TX_KINDS)[number]
export type CategoryKind = 'income' | 'expense'

export interface Synced {
  id: string
  sync_version: number
}

export interface AccountFields {
  name: string
  type: AccountType
  institution: string | null
  currency: string
  opening_balance_cents: number
  opening_date: string
  include_in_total: boolean
  sort_order: number
  archived_at: string | null
}
export type Account = Synced & AccountFields
export type AccountWithBalance = Account & { balance_cents: number }

export interface AccountList {
  data: AccountWithBalance[]
  meta: { as_of: string; totals: { currency: string; cents: number }[] }
}

export interface CategoryFields {
  parent_id: string | null
  kind: CategoryKind
  name: string | null
  icon: string | null
  color: string | null
  sort_order: number
  archived_at: string | null
}
export type Category = Synced & CategoryFields & { system_key: string | null }

export interface TransactionFields {
  /** Card payments are made on the invoice, investments on their screen: not in the statement form. */
  kind: TxKind | 'card_payment' | 'investment_in' | 'investment_out'
  occurred_on: string
  amount_cents: number
  description: string
  notes: string | null
  account_id: string | null
  counter_account_id: string | null
  counter_amount_cents: number | null
  category_id: string | null
  card_invoice_id: string | null
  investment_product_id: string | null
  /** Set by "confirm payment" only; an edit sends back what is stored. */
  recurrence_occurrence_id: string | null
  /** Made by "link" on the month plan; an edit sends back what is stored. */
  plan_item_id: string | null
}
export type Transaction = Synced & TransactionFields

export interface StatementPage {
  data: Transaction[]
  meta: { next_cursor: string | null; limit: number }
}

// A PUT replaces the whole record: only the writable fields go, never id, sync columns or system_key.
export function accountBody(record: AccountFields): AccountFields {
  const { name, type, institution, currency, opening_balance_cents, opening_date, include_in_total, sort_order, archived_at } = record

  return { name, type, institution, currency, opening_balance_cents, opening_date, include_in_total, sort_order, archived_at }
}

export function categoryBody(record: CategoryFields): CategoryFields {
  const { parent_id, kind, name, icon, color, sort_order, archived_at } = record

  return { parent_id, kind, name, icon, color, sort_order, archived_at }
}

export interface TransactionDraft {
  kind: TxKind
  occurred_on: string
  amount_cents: number
  description: string
  notes: string
  account_id: string
  counter_account_id: string
  category_id: string
}

/** A transfer has no category; income and expense have no destination. */
export function transactionBody(draft: TransactionDraft, current?: Transaction): TransactionFields {
  const transfer = draft.kind === 'transfer'
  // The contract wants it if, and only if, the two currencies differ. It is the amount credited, and no
  // screen edits it: the stored one is only valid for the same accounts and the same amount debited.
  // Otherwise null goes, and the API refuses a transfer between currencies instead of saving a stale credit.
  const keepCounterAmount =
    transfer &&
    current?.kind === 'transfer' &&
    current.account_id === draft.account_id &&
    current.counter_account_id === draft.counter_account_id &&
    current.amount_cents === draft.amount_cents

  return {
    kind: draft.kind,
    occurred_on: draft.occurred_on,
    amount_cents: draft.amount_cents,
    description: draft.description.trim(),
    notes: draft.notes.trim() || null,
    account_id: draft.account_id || null,
    counter_account_id: transfer ? draft.counter_account_id || null : null,
    counter_amount_cents: keepCounterAmount ? current.counter_amount_cents : null,
    category_id: transfer ? null : draft.category_id || null,
    card_invoice_id: current?.card_invoice_id ?? null,
    investment_product_id: current?.investment_product_id ?? null,
    recurrence_occurrence_id: current?.recurrence_occurrence_id ?? null,
    plan_item_id: current?.plan_item_id ?? null,
  }
}

// ---------------------------------------------------------------- categories

const GRAY = '#9AA3BF'

/** The API gives default categories no icon or color: these come from the approved prototype. */
const DEFAULT_LOOK: Record<string, [icon: string, color: string]> = {
  'expense.housing': ['house', '#5CC8FF'],
  'expense.food': ['utensils', '#FFB547'],
  'expense.transport': ['bus', '#7C9BFF'],
  'expense.health': ['heart-pulse', '#4ADE80'],
  'expense.education': ['graduation-cap', '#B98CFF'],
  'expense.leisure': ['party-popper', '#FF8A9A'],
  'expense.shopping': ['shopping-bag', '#E7C27D'],
  'expense.subscriptions': ['repeat', '#5EEAD4'],
  'expense.fees_taxes': ['receipt', GRAY],
  'expense.other': ['tag', GRAY],
  'income.salary': ['briefcase', '#4ADE80'],
  'income.freelance': ['sparkles', '#B4F06A'],
  'income.refunds': ['undo-2', '#5CC8FF'],
  'income.other': ['tag', GRAY],
}
export const SYSTEM_KEYS = Object.keys(DEFAULT_LOOK)

export const CATEGORY_COLORS = [
  ['#5CC8FF', 'lightBlue'], ['#7C9BFF', 'blue'], ['#B98CFF', 'violet'], ['#FF8A9A', 'pink'],
  ['#FF9F6E', 'orange'], ['#FFB547', 'amber'], ['#E7C27D', 'sand'], ['#B4F06A', 'lime'],
  ['#4ADE80', 'green'], ['#5EEAD4', 'teal'], [GRAY, 'gray'],
] as const

export const CATEGORY_ICONS = [
  'tag', 'house', 'utensils', 'shopping-bag', 'bus', 'fuel', 'plane', 'heart-pulse',
  'graduation-cap', 'party-popper', 'repeat', 'receipt', 'briefcase', 'sparkles', 'undo-2', 'gift',
] as const

export function categoryLook(category: Category): { icon: string; color: string } {
  const [icon, color] = (category.system_key && DEFAULT_LOOK[category.system_key]) || ['tag', GRAY]
  // Only #RRGGBB reaches a style attribute.
  const own = category.color && /^#[0-9A-Fa-f]{6}$/.test(category.color) ? category.color : null

  return { icon: category.icon || icon, color: own ?? color }
}

/** A null name means "translate system_key". */
export function categoryName(category: Category, t: (key: string) => string): string {
  return category.name ?? (category.system_key ? t(`categories.${category.system_key}`) : '')
}

const byOrder = (a: Category, b: Category) => a.sort_order - b.sort_order || a.id.localeCompare(b.id)

export interface CategoryNode {
  category: Category
  children: Category[]
}

/** Two levels. A child whose parent is not in the list is shown as a root, never hidden. */
export function categoryTree(categories: readonly Category[], kind: CategoryKind): CategoryNode[] {
  const mine = categories.filter((item) => item.kind === kind).sort(byOrder)
  const ids = new Set(mine.map((item) => item.id))

  return mine
    .filter((item) => !item.parent_id || !ids.has(item.parent_id))
    .map((category) => ({ category, children: mine.filter((item) => item.parent_id === category.id) }))
}

/** An archived parent stays visible while it has a visible child. */
export function visibleTree(tree: readonly CategoryNode[], showArchived: boolean): CategoryNode[] {
  const visible = (item: Category) => showArchived || !item.archived_at

  return tree
    .map((node) => ({ category: node.category, children: node.children.filter(visible) }))
    .filter((node) => visible(node.category) || node.children.length > 0)
}

/** Options of a category select; archived ones only when already chosen. */
export function categoryOptions(
  categories: readonly Category[],
  kind: CategoryKind,
  label: (category: Category) => string,
  chosen = '',
): { value: string; label: string }[] {
  return categoryTree(categories, kind)
    .flatMap((node) => [node.category, ...node.children])
    .filter((item) => !item.archived_at || item.id === chosen)
    .map((item) => ({ value: item.id, label: `${item.parent_id ? '   ↳ ' : ''}${label(item)}` }))
}

export const nextSortOrder = (items: readonly { sort_order: number }[]) =>
  items.reduce((highest, item) => Math.max(highest, item.sort_order), -1) + 1

// ---------------------------------------------------------------- statement

export interface StatementFilters {
  period: 'month' | 'last' | 'd90' | 'all' | 'custom'
  from: string
  to: string
  account: string
  category: string
  kinds: TxKind[]
}

export function statementQuery(filters: StatementFilters, cursor?: string | null) {
  return {
    from: filters.from || null,
    to: filters.to || null,
    account_id: filters.account || null,
    category_id: filters.category || null,
    kind: filters.kinds,
    cursor: cursor ?? null,
    limit: 30,
  }
}

export const countFilters = (filters: StatementFilters) =>
  Number(filters.period !== 'month') + Number(!!filters.account) + Number(!!filters.category) + Number(filters.kinds.length > 0)
