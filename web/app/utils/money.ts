// Money is always an integer number of cents. Nothing here goes through floating point.

const PATTERNS: Record<string, { valid: RegExp; group: RegExp; decimal: string }> = {
  'pt-BR': { valid: /^-?(\d{1,3}(\.\d{3})+|\d+)(,\d{1,2})?$/, group: /\./g, decimal: ',' },
  en: { valid: /^-?(\d{1,3}(,\d{3})+|\d+)(\.\d{1,2})?$/, group: /,/g, decimal: '.' },
}

/**
 * Text typed by the person to cents. Strict on purpose: "12.50" in Portuguese is refused,
 * never read as 1250.
 */
export function parseCents(text: string, locale: string): number | null {
  const pattern = PATTERNS[locale] ?? PATTERNS['pt-BR']!
  const value = text.replace(/\s|R\$/g, '').replace('−', '-')
  if (!pattern.valid.test(value)) return null

  const [whole = '', fraction = ''] = value.replace(pattern.group, '').split(pattern.decimal)
  const digits = `${whole.replace('-', '')}${fraction.padEnd(2, '0')}`
  const cents = Number(digits)
  if (!Number.isSafeInteger(cents)) return null

  return whole.startsWith('-') && cents !== 0 ? -cents : cents
}

/** Exact decimal string of an amount in cents: 5 -> "0.05". */
export function centsToDecimal(cents: number): string {
  const digits = String(Math.abs(cents)).padStart(3, '0')

  return `${cents < 0 ? '-' : ''}${digits.slice(0, -2)}.${digits.slice(-2)}`
}

function format(cents: number, locale: string, options: Intl.NumberFormatOptions): string {
  // Intl accepts decimal strings and keeps every digit.
  return new Intl.NumberFormat(locale, options).format(centsToDecimal(cents) as unknown as number)
}

export function formatMoney(cents: number, locale: string, currency = 'BRL'): string {
  return format(cents, locale, { style: 'currency', currency }).replace('-', '− ')
}

/** For an input: no currency symbol. */
export function centsToInput(cents: number, locale: string): string {
  return format(cents, locale, { minimumFractionDigits: 2, maximumFractionDigits: 2 })
}
