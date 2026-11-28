import { describe, expect, it } from 'vitest'
import en from '../i18n/locales/en.json'
import ptBR from '../i18n/locales/pt-BR.json'
import { ApiError } from '../app/utils/api-client'
import { periodRange, todayIn } from '../app/utils/dates'
import { describeFailure } from '../app/utils/failures'
import {
  CATEGORY_COLORS, CATEGORY_ICONS, SYSTEM_KEYS, accountBody, categoryBody, categoryLook, categoryName,
  categoryOptions, categoryTree, countFilters, statementQuery, transactionBody, visibleTree,
  type Category, type Transaction,
} from '../app/utils/finance'
import { centsToDecimal, centsToInput, formatMoney, parseCents } from '../app/utils/money'
import { uuidv7 } from '../app/utils/uuid'

describe('money in cents', () => {
  it('reads each language without floating point', () => {
    expect(parseCents('1.234,56', 'pt-BR')).toBe(123456)
    expect(parseCents('R$ 0,07', 'pt-BR')).toBe(7)
    expect(parseCents('-50', 'pt-BR')).toBe(-5000)
    expect(parseCents('1,234.5', 'en')).toBe(123450)
    expect(parseCents('90071992547409,91', 'pt-BR')).toBe(Number.MAX_SAFE_INTEGER)
    expect(Object.is(parseCents('-0', 'pt-BR'), 0)).toBe(true)
  })

  it('refuses ambiguous or invalid text instead of guessing', () => {
    for (const text of ['12.50', '1,234.56', '1,234', '12,345', '', 'abc', '1e3', '90071992547409,92']) {
      expect(parseCents(text, 'pt-BR'), text).toBeNull()
    }
    expect(parseCents('12,50', 'en')).toBeNull()
  })

  it('formats every digit', () => {
    expect(centsToDecimal(-5)).toBe('-0.05')
    expect(formatMoney(-5000, 'pt-BR')).toBe('− R$ 50,00')
    expect(formatMoney(Number.MAX_SAFE_INTEGER, 'en')).toContain('90,071,992,547,409.91')
    expect(centsToInput(123456, 'pt-BR')).toBe('1.234,56')
    expect(parseCents(centsToInput(-123456, 'en'), 'en')).toBe(-123456)
  })
})

describe('dates', () => {
  it('builds the periods, across year and leap boundaries', () => {
    expect(periodRange('month', '2028-02-10')).toEqual({ from: '2028-02-01', to: '2028-02-29' })
    expect(periodRange('last', '2027-01-15')).toEqual({ from: '2026-12-01', to: '2026-12-31' })
    expect(periodRange('d90', '2026-11-28')).toEqual({ from: '2026-08-31', to: '2026-11-28' })
    expect(periodRange('all', '2026-11-28')).toEqual({ from: '', to: '' })
  })

  it('uses the day of the account time zone', () => {
    const now = new Date('2026-12-01T01:00:00Z')
    expect(todayIn('America/Sao_Paulo', now)).toBe('2026-11-30')
    expect(todayIn('UTC', now)).toBe('2026-12-01')
  })
})

describe('ids', () => {
  it('are UUIDv7 and sort by time', () => {
    const early = uuidv7(1_000_000)
    expect(early).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/)
    expect(early.startsWith('00000000-000f-424') || early < uuidv7(2_000_000)).toBe(true)
  })
})

const category = (id: string, extra: Partial<Category> = {}): Category => ({
  id, sync_version: 1, parent_id: null, kind: 'expense', name: id, system_key: null, icon: null,
  color: null, sort_order: 0, archived_at: null, ...extra,
})

describe('categories', () => {
  const list = [
    category('food', { system_key: 'expense.food', name: null }),
    category('market', { parent_id: 'food' }),
    category('old', { parent_id: 'food', archived_at: '2026-01-01T00:00:00Z', sort_order: 1 }),
    category('pay', { kind: 'income' }),
  ]

  it('builds two levels per kind and hides archived ones unless chosen', () => {
    const tree = categoryTree(list, 'expense')
    expect(tree.map((node) => [node.category.id, node.children.map((child) => child.id)])).toEqual([['food', ['market', 'old']]])
    expect(visibleTree(tree, false)[0]!.children.map((child) => child.id)).toEqual(['market'])
    expect(categoryOptions(list, 'expense', (item) => item.id).map((option) => option.value)).toEqual(['food', 'market'])
    expect(categoryOptions(list, 'expense', (item) => item.id, 'old')).toHaveLength(3)
  })

  it('translates a default category until it is renamed', () => {
    const t = (key: string) => `t:${key}`
    expect(categoryName(list[0]!, t)).toBe('t:categories.expense.food')
    expect(categoryName(category('x', { system_key: 'expense.food', name: 'Comida' }), t)).toBe('Comida')
  })

  it('gives default categories the look of the prototype and refuses unsafe colors', () => {
    expect(categoryLook(list[0]!)).toEqual({ icon: 'utensils', color: '#FFB547' })
    expect(categoryLook(category('x', { color: 'url(https://example.com)' })).color).toBe('#9AA3BF')
  })

  it('has a translation for every seeder key, color and icon', () => {
    expect(SYSTEM_KEYS).toHaveLength(14)
    for (const messages of [ptBR, en]) {
      for (const key of SYSTEM_KEYS) {
        const [kind, name] = key.split('.') as ['expense', 'food']
        expect(messages.categories[kind][name], key).toBeTruthy()
      }
      for (const [, key] of CATEGORY_COLORS) expect(messages.categoriesPage.colors[key]).toBeTruthy()
      for (const key of CATEGORY_ICONS) expect(messages.categoriesPage.icons[key]).toBeTruthy()
    }
  })
})

describe('write bodies', () => {
  const draft = {
    kind: 'expense' as const, occurred_on: '2026-11-28', amount_cents: 100, description: ' a ',
    notes: ' ', account_id: 'a1', counter_account_id: 'a2', category_id: 'c1',
  }

  it('drops the fields each kind forbids', () => {
    expect(transactionBody(draft)).toMatchObject({ counter_account_id: null, category_id: 'c1', description: 'a', notes: null, plan_item_id: null })
    expect(transactionBody({ ...draft, kind: 'transfer' })).toMatchObject({ counter_account_id: 'a2', category_id: null })
    expect(transactionBody({ ...draft, category_id: '' }).category_id).toBeNull()
  })

  it('keeps the counter amount only for the same accounts and the same amount', () => {
    const current = { kind: 'transfer', amount_cents: 100, account_id: 'a1', counter_account_id: 'a2', counter_amount_cents: 7 } as Transaction
    // A new amount would leave the old credit behind; another kind never has one.
    expect(transactionBody({ ...draft, kind: 'transfer', amount_cents: 200 }, current).counter_amount_cents).toBeNull()
    expect(transactionBody({ ...draft, kind: 'transfer', account_id: 'a3' }, current).counter_amount_cents).toBeNull()
    expect(transactionBody(draft, current).counter_amount_cents).toBeNull()
    expect(transactionBody({ ...draft, kind: 'transfer' }).counter_amount_cents).toBeNull()
    expect(transactionBody({ ...draft, kind: 'transfer' }, current).counter_amount_cents).toBe(7)
    expect(transactionBody({ ...draft, kind: 'transfer', counter_account_id: 'a3' }, current).counter_amount_cents).toBeNull()
  })

  it('sends only writable fields', () => {
    const record = { ...category('x'), balance_cents: 1, deleted_at: null, name: 'x' }
    expect(Object.keys(categoryBody(record))).toEqual(['parent_id', 'kind', 'name', 'icon', 'color', 'sort_order', 'archived_at'])
    expect(Object.keys(accountBody(record as never))).not.toContain('id')
    expect(Object.keys(accountBody(record as never))).not.toContain('balance_cents')
  })
})

describe('statement filters', () => {
  const filters = { period: 'month' as const, from: '2026-11-01', to: '2026-11-30', account: '', category: '', kinds: [] }

  it('sends only what is chosen', () => {
    expect(statementQuery(filters)).toMatchObject({ from: '2026-11-01', account_id: null, kind: [], cursor: null })
    expect(countFilters(filters)).toBe(0)
    expect(countFilters({ ...filters, period: 'all', account: 'a', kinds: ['income', 'expense'] })).toBe(3)
  })
})

describe('failures', () => {
  const failure = (status: number, code: string, fields: { field: string; code: string }[] = []) =>
    describeFailure(new ApiError(status, code, undefined, fields))

  it('maps conflicts, field errors and connection problems', () => {
    expect(failure(412, 'version_conflict').kind).toBe('conflict')
    expect(failure(409, 'currency_immutable').fields).toEqual({ currency: 'currency_immutable' })
    expect(failure(422, 'currency_counter_amount').fields).toEqual({ counter_account_id: 'currency_counter_amount' })
    expect(failure(422, 'category_depth').fields).toEqual({ parent_id: 'category_depth' })
    expect(failure(422, 'validation_failed', [{ field: 'name', code: 'max' }, { field: 'type', code: 'in' }]).fields)
      .toEqual({ name: 'max', type: 'invalid' })
    expect(failure(0, 'network_error').kind).toBe('offline')
    expect(failure(429, 'too_many_requests').kind).toBe('rate')
    expect(failure(500, 'internal_error').key).toBe('unknown')
  })

  it('has a message in both languages for every failure', () => {
    const keys = ['conflict', 'gone', 'network', 'rate', 'busy', 'validation', 'category_depth', 'currency_immutable',
      'currency_counter_amount', 'invalid_reference', 'write_rejected', 'identity_field_immutable', 'unknown'] as const
    for (const key of keys) {
      expect(ptBR.errors[key]).toBeTruthy()
      expect(en.errors[key]).toBeTruthy()
    }
  })
})
