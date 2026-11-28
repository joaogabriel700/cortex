// Calendar dates are "YYYY-MM-DD" strings. Arithmetic is done in UTC so no time zone shifts a day.

export const PERIODS = ['month', 'last', 'd90', 'all', 'custom'] as const
export type Period = (typeof PERIODS)[number]

/** Today for the user, in the time zone of the account. */
export function todayIn(timeZone: string | undefined, now = new Date()): string {
  const options: Intl.DateTimeFormatOptions = { year: 'numeric', month: '2-digit', day: '2-digit' }
  try {
    return new Intl.DateTimeFormat('en-CA', { ...options, timeZone }).format(now)
  } catch {
    return new Intl.DateTimeFormat('en-CA', options).format(now)
  }
}

const iso = (year: number, monthIndex: number, day: number) =>
  new Date(Date.UTC(year, monthIndex, day)).toISOString().slice(0, 10)

export function periodRange(period: Exclude<Period, 'custom'>, today: string): { from: string; to: string } {
  const [year = 0, month = 1, day = 1] = today.split('-').map(Number)

  if (period === 'month') return { from: iso(year, month - 1, 1), to: iso(year, month, 0) }
  if (period === 'last') return { from: iso(year, month - 2, 1), to: iso(year, month - 1, 0) }
  if (period === 'd90') return { from: iso(year, month - 1, day - 89), to: today }

  return { from: '', to: '' }
}

const at = (date: string) => new Date(`${date}T12:00:00Z`)

export function formatDate(date: string, locale: string): string {
  return new Intl.DateTimeFormat(locale, { timeZone: 'UTC' }).format(at(date))
}

export function formatDayHeading(date: string, locale: string): string {
  return new Intl.DateTimeFormat(locale, { weekday: 'short', day: '2-digit', month: 'long', timeZone: 'UTC' }).format(
    at(date),
  )
}
