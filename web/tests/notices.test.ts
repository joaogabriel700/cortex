import { describe, expect, it } from 'vitest'
import { unknownNotices, type Notice } from '../app/utils/notices'

const notice = (key: string): Notice => ({ key, type: 'tasks', title: key, kind: null, date: '2026-12-01', late: false })

describe('unknownNotices', () => {
  it('keeps only what was not announced yet', () => {
    expect(unknownNotices([notice('a'), notice('b')], ['a', 'gone']).map((item) => item.key)).toEqual(['b'])
  })
})
