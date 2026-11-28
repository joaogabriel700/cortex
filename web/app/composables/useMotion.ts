export function useMotion() {
  const preference = useState<MotionPreference>('motion-preference', () => 'auto')

  function apply() {
    const nav = navigator as Navigator & { deviceMemory?: number; connection?: { saveData?: boolean } }
    const root = document.documentElement

    root.dataset.motion = resolveMotionLevel(preference.value, matchMedia('(prefers-reduced-motion: reduce)').matches)
    root.dataset.lite = String(
      isLiteDevice({
        smallOrTouch: matchMedia('(max-width: 760px), (pointer: coarse)').matches,
        cores: nav.hardwareConcurrency,
        memoryGb: nav.deviceMemory,
        saveData: nav.connection?.saveData,
      }),
    )
  }

  /** Saved per device. Storage can be blocked, so the app must work without it. */
  function setPreference(value: MotionPreference) {
    preference.value = value
    try {
      localStorage.setItem(MOTION_STORAGE_KEY, value)
    } catch {
      // The choice lasts until the page is closed.
    }
    apply()
  }

  /** Call once, from the client plugin. */
  function start() {
    try {
      preference.value = parseMotionPreference(localStorage.getItem(MOTION_STORAGE_KEY))
    } catch {
      preference.value = 'auto'
    }
    apply()
    for (const query of ['(prefers-reduced-motion: reduce)', '(max-width: 760px), (pointer: coarse)']) {
      matchMedia(query).addEventListener('change', apply)
    }
  }

  return { preference: readonly(preference), setPreference, start }
}
