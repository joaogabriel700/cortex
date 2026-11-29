import { describe, expect, it } from 'vitest'
import { goalPercent, percentToRate } from '../app/utils/investments'

describe('investments', () => {
  it('turns a percent into the decimal string of the API', () => {
    expect(percentToRate('12,25', 'pt-BR')).toBe('0.122500')
    expect(percentToRate('100', 'pt-BR')).toBe('1.000000')
    expect(percentToRate('-3.5', 'en')).toBe('-0.035000')
    expect(percentToRate('-100', 'en')).toBeNull()
    expect(percentToRate('1001', 'en')).toBeNull()
    expect(percentToRate('abc', 'en')).toBeNull()
  })

  it('caps the goal progress', () => {
    expect(goalPercent(999, 1000)).toBe(99)
    expect(goalPercent(2000, 1000)).toBe(100)
  })
})
