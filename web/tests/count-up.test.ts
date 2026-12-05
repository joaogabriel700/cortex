import { describe, expect, it } from 'vitest'
import { countAt } from '../app/utils/count-up'

describe('countAt', () => {
  it('starts at the old value, ends exactly at the new one and never passes it', () => {
    expect(countAt(0, 12345, 0, 700)).toBe(0)
    expect(countAt(0, 12345, 700, 700)).toBe(12345)
    expect(countAt(0, 12345, 5000, 700)).toBe(12345)
    const half = countAt(0, 12345, 350, 700)
    expect(half).toBeGreaterThan(6172)
    expect(half).toBeLessThan(12345)
    expect(countAt(500, -500, 700, 700)).toBe(-500)
  })
})
