// What this tab keeps about the signed-in account, and how it notices that the account changed.

interface Box<T> {
  value: T
}

export interface SessionMemory {
  status: Box<string>
  user: Box<unknown>
  userId: Box<string | null>
  toasts: Box<unknown[]>
}

/** Nothing of the account stays in memory. Toasts go too: their text and "undo" belong to it. */
export function clearSession(memory: SessionMemory): void {
  memory.status.value = 'out'
  memory.user.value = null
  memory.userId.value = null
  memory.toasts.value = []
}

/** Shared by every tab of the browser, like the session cookie. Holds only the user id, or '' after sign out. */
export const SESSION_MARKER = 'cortex-session-user'

export interface MarkerStorage {
  getItem: (key: string) => string | null
  setItem: (key: string, value: string) => void
}

export function createAccountGuard(options: {
  /** null when storage is blocked: the check on focus still works. */
  storage: () => MarkerStorage | null
  userId: () => string | null
  onAccountChanged: () => void
}) {
  function marker(): string | null {
    try {
      return options.storage()?.getItem(SESSION_MARKER) ?? null
    } catch {
      return null
    }
  }

  /** Call with the id the server just confirmed, or null after sign out. */
  function announce(userId: string | null): void {
    try {
      options.storage()?.setItem(SESSION_MARKER, userId ?? '')
    } catch {
      // Without storage the other tabs find out on focus.
    }
  }

  /** True, after reacting, when this tab holds an account that is no longer the signed-in one. */
  function check(): boolean {
    const mine = options.userId()
    const current = marker()
    if (mine === null || current === null || current === mine) return false
    options.onAccountChanged()

    return true
  }

  return { announce, check }
}
