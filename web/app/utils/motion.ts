export const MOTION_PREFERENCES = ['auto', 'full', 'reduced', 'off'] as const
export type MotionPreference = (typeof MOTION_PREFERENCES)[number]
export type MotionLevel = Exclude<MotionPreference, 'auto'>

export const MOTION_STORAGE_KEY = 'cortex-motion'

export function parseMotionPreference(value: unknown): MotionPreference {
  return MOTION_PREFERENCES.find((item) => item === value) ?? 'auto'
}

/** An explicit choice wins. "Follow the system" honours prefers-reduced-motion. */
export function resolveMotionLevel(preference: MotionPreference, systemReduced: boolean): MotionLevel {
  if (preference !== 'auto') return preference

  return systemReduced ? 'reduced' : 'full'
}

export interface DeviceHints {
  smallOrTouch: boolean
  cores?: number
  memoryGb?: number
  saveData?: boolean
}

/** Lite mode turns heavy effects off on phones and weak devices. */
export function isLiteDevice({ smallOrTouch, cores, memoryGb, saveData }: DeviceHints): boolean {
  return smallOrTouch || (cores ?? 8) <= 4 || (memoryGb ?? 8) <= 4 || saveData === true
}
