import { describe, expect, it } from 'vitest'
import { toBase64 } from '../app/utils/imports'

describe('toBase64', () => {
  it('encodes binary bytes, large files included', () => {
    expect(toBase64(new Uint8Array([80, 75, 3, 4, 255]).buffer)).toBe('UEsDBP8=')
    expect(toBase64(new Uint8Array(100_000).fill(65).buffer)).toBe(btoa('A'.repeat(100_000)))
  })
})
