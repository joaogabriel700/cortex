import { describe, expect, it } from 'vitest'
import { choiceCounts, decodeStatement, defaultChoices, type PreviewRow } from '../app/utils/imports'

describe('statement import', () => {
  it('imports the new lines, links the matches and leaves duplicates out', () => {
    expect(defaultChoices([{ row_number: 9, status: 'probable_duplicate' } as PreviewRow])).toEqual({ 9: 'skip' })
    const rows = (['new', 'possible_match', 'duplicate', 'error'] as const).map((status, i) => ({ row_number: i + 1, status }) as PreviewRow)
    expect(defaultChoices(rows)).toEqual({ 1: 'import', 2: 'match' })
    expect(choiceCounts(defaultChoices(rows))).toEqual({ imported: 1, matched: 1 })
  })

  it('reads UTF-8 and Windows-1252 files', () => {
    expect(decodeStatement(new TextEncoder().encode('Café').buffer as ArrayBuffer)).toBe('Café')
    expect(decodeStatement(new Uint8Array([67, 97, 102, 0xe9]).buffer)).toBe('Café')
  })
})
