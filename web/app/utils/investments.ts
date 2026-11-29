import type { Synced } from './finance'

export const PRODUCT_TYPES = ['fixed_income', 'treasury', 'fund', 'stock', 'savings_box', 'pension', 'crypto', 'other'] as const
export type ProductType = (typeof PRODUCT_TYPES)[number]

export interface ProductFields {
  name: string
  institution: string | null
  type: ProductType
  currency: string
  opening_balance_cents: number
  opening_date: string | null
  goal_amount_cents: number | null
  goal_target_date: string | null
  archived_at: string | null
}

export type Product = Synced & ProductFields & {
  estimated_value_cents: number
  contributed_cents: number
  redeemed_cents: number
  total_yield_cents: number
  last_check_on: string | null
  current_annual_rate: string | null
}

export type Rate = Synced & { product_id: string; effective_from: string; annual_rate: string }
export type BalanceCheck = Synced & { product_id: string; checked_on: string; balance_cents: number; note: string | null }

export type ProductDetail = Product & {
  rates: Rate[]
  checks: BalanceCheck[]
  yields: { checked_on: string; yield_cents: number }[]
}

/** "12,25" (percent a year) to the decimal string the API takes, "0.122500". No floating point. */
export function percentToRate(text: string, locale: string): string | null {
  const value = text.trim().replace('%', '').trim()
  const normal = locale === 'en' ? value : value.replace(',', '.')
  const found = /^(-?)(\d{1,4})(?:\.(\d{1,4}))?$/.exec(normal)
  if (!found) return null
  const [, sign = '', whole = '0', fraction = ''] = found
  const units = Number(whole) * 10000 + Number(fraction.padEnd(4, '0'))
  // Greater than -100% and at most 1000%.
  if (sign ? units >= 1000000 : units > 10000000) return null
  const digits = String(units).padStart(7, '0')

  return `${sign && units ? '-' : ''}${digits.slice(0, -6)}.${digits.slice(-6)}`
}

export const formatRate = (rate: string, locale: string) =>
  new Intl.NumberFormat(locale, { style: 'percent', maximumFractionDigits: 4 }).format(Number(rate))

/** Share of a goal already reached, 0 to 100. */
export const goalPercent = (saved: number, goal: number) =>
  goal > 0 ? Math.min(100, Math.max(0, Math.floor((saved * 100) / goal))) : 0
