import { describe, expect, it } from 'vitest'
import { createApiClient, type ApiClientOptions } from '../app/utils/api-client'
import { SESSION_MARKER, clearSession, createAccountGuard } from '../app/utils/session-state'

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status })

describe('end of a session', () => {
  it('leaves no user and no toast in memory', () => {
    const memory = {
      status: { value: 'in' },
      user: { value: { name: 'A' } as unknown },
      userId: { value: 'a' as string | null },
      toasts: { value: [{ message: 'A archived' }] as unknown[] },
    }
    clearSession(memory)

    expect([memory.status.value, memory.user.value, memory.userId.value, memory.toasts.value]).toEqual(['out', null, null, []])
  })
})

/** Two tabs of one browser: same storage, each with its own memory. */
function browser() {
  const values = new Map<string, string>()
  const storage = { getItem: (key: string) => values.get(key) ?? null, setItem: (key: string, value: string) => void values.set(key, value) }

  function tab(userId: string | null) {
    const state = { userId, changes: 0 }
    const guard = createAccountGuard({ storage: () => storage, userId: () => state.userId, onAccountChanged: () => state.changes++ })

    function client(fetch: ApiClientOptions['fetch'], extra: Partial<ApiClientOptions> = {}) {
      return createApiClient({
        fetch, readCookies: () => 'XSRF-TOKEN=t', locale: () => 'en', userId: () => state.userId,
        accountChanged: guard.check, ...extra,
      })
    }

    return { state, guard, client }
  }

  return { values, tab }
}

describe('account changed in another tab', () => {
  it('is noticed after another account signs in, and after sign out', () => {
    for (const next of ['b', null]) {
      const { tab } = browser()
      const old = tab('a')
      old.guard.announce('a')
      expect(old.guard.check()).toBe(false)

      tab(null).guard.announce(next)
      expect(old.guard.check()).toBe(true)
      expect(old.state.changes).toBe(1)
    }
  })

  it('ignores the same account, a tab without a user and blocked storage', () => {
    const { tab, values } = browser()
    tab(null).guard.announce('a')
    expect(tab('a').guard.check()).toBe(false)
    expect(tab(null).guard.check()).toBe(false)
    expect(values.get(SESSION_MARKER)).toBe('a')

    const blocked = createAccountGuard({
      storage: () => { throw new Error('blocked') },
      userId: () => 'a',
      onAccountChanged: () => { throw new Error('must not react') },
    })
    blocked.announce('a')
    expect(blocked.check()).toBe(false)
  })

  it('sends nothing, not even a logout of the other account', async () => {
    const { tab } = browser()
    const old = tab('a')
    tab(null).guard.announce('b')
    let sent = 0
    const client = old.client(async () => { sent++; return json({}) })

    await expect(client.request('GET', '/accounts')).rejects.toMatchObject({ code: 'account_changed' })
    await expect(client.request('POST', '/auth/logout')).rejects.toMatchObject({ code: 'account_changed' })
    expect(sent).toBe(0)
  })

  it('throws away an answer that arrives after the change', async () => {
    const { tab } = browser()
    const old = tab('a')
    old.guard.announce('a')
    const client = old.client(async () => {
      tab(null).guard.announce('b')
      return json({ data: ['records of b'] })
    })

    await expect(client.request('GET', '/accounts')).rejects.toMatchObject({ code: 'account_changed' })
    expect(old.state.changes).toBe(1)
  })

  it('throws away an answer that arrives after this tab left the session', async () => {
    const old = browser().tab('a')
    const client = old.client(async () => {
      old.state.userId = null
      return json({ data: ['records of a'] })
    })

    await expect(client.request('GET', '/accounts')).rejects.toMatchObject({ code: 'account_changed' })
  })

  it('restarts, and does not only ask to sign in, when the API answers user_mismatch', async () => {
    const calls: string[] = []
    const client = browser().tab('a').client(async () => json({ code: 'user_mismatch' }, 409), {
      onSessionLost: () => calls.push('lost'),
      onAccountChanged: () => calls.push('changed'),
    })

    await expect(client.request('PUT', '/accounts/1', { body: {} })).rejects.toMatchObject({ code: 'user_mismatch' })
    expect(calls).toEqual(['changed'])
  })
})
