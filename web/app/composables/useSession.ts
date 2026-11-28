export interface SessionUser {
  id: string
  name: string
  email: string
  locale: string
  timezone: string
  default_currency: string
  is_demo: boolean
}

interface SessionEnvelope {
  data: { user: SessionUser }
}

/** "unavailable": the server could not be asked (offline, error), so nobody was signed out. */
export type SessionStatus = 'unknown' | 'in' | 'out' | 'unavailable'

export function useSessionState() {
  return {
    status: useState<SessionStatus>('session-status', () => 'unknown'),
    user: useState<SessionUser | null>('session-user', () => null),
    userId: useState<string | null>('api-user-id', () => null),
    /** The account reached the end of its deletion period. */
    closed: useState<boolean>('session-closed', () => false),
  }
}

export function useSession() {
  const { status, user, userId, closed } = useSessionState()
  const api = useApi()

  function enter(envelope: SessionEnvelope) {
    user.value = envelope.data.user
    userId.value = envelope.data.user.id
    closed.value = false
    status.value = 'in'
  }

  function leave() {
    user.value = null
    userId.value = null
    status.value = 'out'
  }

  async function ensure() {
    if (status.value === 'in' || status.value === 'out') return
    try {
      enter(await api.request<SessionEnvelope>('GET', '/auth/session'))
    } catch (error) {
      if (error instanceof ApiError && error.code === 'account_deletion_due') closed.value = true
      if (closed.value || (error instanceof ApiError && error.status === 401)) leave()
      else status.value = 'unavailable'
    }
  }

  async function login(email: string, password: string) {
    enter(await api.request<SessionEnvelope>('POST', '/auth/login', { body: { email, password } }))
  }

  async function logout() {
    try {
      await api.request('POST', '/auth/logout')
    } catch (error) {
      // Already signed out counts as success. Anything else keeps the person signed in.
      if (!(error instanceof ApiError && error.status === 401)) throw error
    }
    leave()
    await navigateTo('/login', { replace: true })
  }

  return { status, user, closed, ensure, login, logout }
}
