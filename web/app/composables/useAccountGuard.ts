export function useAccountGuard() {
  const memory = { ...useSessionState(), toasts: useState<Toast[]>('toasts', () => []) }

  /** Another account (or none) took over this browser: forget everything and load from scratch. */
  function restart() {
    clearSession(memory)
    // A full load, so no screen, cache or pending answer of the previous account survives.
    window.location.replace('/')
  }

  const guard = createAccountGuard({
    storage: () => window.localStorage,
    userId: () => memory.userId.value,
    onAccountChanged: restart,
  })

  return { ...guard, restart, end: () => clearSession(memory) }
}
