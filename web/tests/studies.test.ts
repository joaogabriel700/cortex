import { describe, expect, it } from 'vitest'
import { dueConcepts, isWebLink, lines, matchesSearch, tagList } from '../app/utils/studies'

describe('studies', () => {
  it('lists what is due, oldest first', () => {
    const items = [{ review_on: '2026-03-11' }, { review_on: null }, { review_on: '2026-03-01' }, { review_on: '2026-04-01' }]
    expect(dueConcepts(items, '2026-03-11').map((item) => item.review_on)).toEqual(['2026-03-01', '2026-03-11'])
  })

  it('reads sources and tags, and links only web addresses', () => {
    expect(lines(' a \n\n a\nb')).toEqual(['a', 'b'])
    expect(tagList('sql, , banco,sql')).toEqual(['sql', 'banco'])
    expect(isWebLink('https://example.com/a')).toBe(true)
    expect(isWebLink('javascript:alert(1)')).toBe(false)
    expect(matchesSearch({ title: 'RLS', tags: ['Banco'], note: '' }, 'ban')).toBe(true)
  })
})
