export type RowStatus = 'new' | 'duplicate' | 'probable_duplicate' | 'possible_match' | 'error'
export type Choice = 'import' | 'skip' | 'match'

export interface Mapping {
  date: string
  amount: string | null
  debit: string | null
  credit: string | null
  description: string
  external_id: string | null
  date_format: 'dd/mm/yyyy' | 'yyyy-mm-dd' | 'mm/dd/yyyy'
  decimal_separator: ',' | '.'
  delimiter: ',' | ';' | '\t'
}

export interface PreviewRow {
  row_number: number
  occurred_on: string | null
  amount_cents: number | null
  description: string
  status: RowStatus
  error: string | null
  before_opening: boolean
  /** Card lines: a credit starts left out; an installment is warned about. */
  credit?: boolean
  installment?: boolean
  /** The same line was read before with the opposite sign. */
  inverted?: boolean
  match: { transaction_id: string; occurred_on: string; description: string } | null
}

export interface Inspection {
  columns: string[]
  mapping: Mapping | null
  rows: PreviewRow[]
  positive_is_purchase?: boolean
}

export interface Batch {
  id: string
  file_name: string
  created_at: string
  counts: Record<'imported' | 'matched' | 'duplicate' | 'ignored' | 'error', number>
}

/** What happens to each line unless the person changes it. Duplicates and errors never enter. */
export function defaultChoices(rows: readonly PreviewRow[]): Record<number, Choice> {
  return Object.fromEntries(
    rows.filter((row) => row.status === 'new' || row.status === 'possible_match' || row.status === 'probable_duplicate')
      .map((row) => [row.row_number, row.status === 'new' ? (row.credit ? 'skip' : 'import') : row.status === 'possible_match' ? 'match' : 'skip']),
  )
}

export function choiceCounts(choices: Record<number, Choice>) {
  const values = Object.values(choices)

  return { imported: values.filter((v) => v === 'import').length, matched: values.filter((v) => v === 'match').length }
}

/** Bank files come in UTF-8 or Windows-1252. */
export function decodeStatement(bytes: ArrayBuffer): string {
  try {
    return new TextDecoder('utf-8', { fatal: true }).decode(bytes)
  } catch {
    return new TextDecoder('windows-1252').decode(bytes)
  }
}

export function toBase64(bytes: ArrayBuffer): string {
  const view = new Uint8Array(bytes)
  let text = ''
  for (let i = 0; i < view.length; i += 0x8000) text += String.fromCharCode(...view.subarray(i, i + 0x8000))
  return btoa(text)
}
