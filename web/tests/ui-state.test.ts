import { describe, expect, it } from 'vitest'
import { isLiteDevice, parseMotionPreference, resolveMotionLevel } from '../app/utils/motion'
import { enqueueToast, type Toast } from '../app/utils/toast-queue'

describe('visual effects preference', () => {
  it('follows the system only when set to auto', () => {
    expect(resolveMotionLevel('auto', true)).toBe('reduced')
    expect(resolveMotionLevel('auto', false)).toBe('full')
    expect(resolveMotionLevel('full', true)).toBe('full')
    expect(resolveMotionLevel('off', false)).toBe('off')
  })

  it('falls back to auto on unknown saved values', () => {
    expect(parseMotionPreference('turbo')).toBe('auto')
    expect(parseMotionPreference(null)).toBe('auto')
    expect(parseMotionPreference('reduced')).toBe('reduced')
  })

  it('uses lite mode on phones, weak devices and data saver', () => {
    expect(isLiteDevice({ smallOrTouch: false })).toBe(false)
    expect(isLiteDevice({ smallOrTouch: true })).toBe(true)
    expect(isLiteDevice({ smallOrTouch: false, cores: 4 })).toBe(true)
    expect(isLiteDevice({ smallOrTouch: false, saveData: true })).toBe(true)
  })
})

describe('toasts', () => {
  it('keeps at most three, dropping the oldest', () => {
    let list: Toast[] = []
    for (let id = 1; id <= 4; id++) list = enqueueToast(list, { id, message: 'x', tone: 'info' })

    expect(list.map((toast) => toast.id)).toEqual([2, 3, 4])
  })
})
