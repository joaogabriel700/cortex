import { describe, expect, it } from 'vitest'
import { ApiError, createApiClient, readCookie } from '../app/utils/api-client'

type Call = { url: string; init: RequestInit & { headers: Record<string, string> } }

function setup(responses: Response[], { cookie = 'XSRF-TOKEN=abc%3D', userId = 'user-1' as string | null } = {}) {
  const calls: Call[] = []
  const client = createApiClient({
    fetch: async (url, init) => {
      calls.push({ url, init: init as Call['init'] })
      const next = responses.shift()
      if (!next) throw new TypeError('offline')
      return next
    },
    readCookies: () => cookie,
    locale: () => 'en',
    userId: () => userId,
  })
  return { client, calls }
}

const json = (body: unknown, status = 200, headers: Record<string, string> = {}) =>
  new Response(JSON.stringify(body), { status, headers })
const empty = () => new Response(null, { status: 204 })

describe('api client', () => {
  it('reads with the session cookie and without CSRF or user headers', async () => {
    const { client, calls } = setup([json({ data: [] })])

    await expect(client.request('GET', '/accounts', { query: { limit: 5, cursor: null } })).resolves.toEqual({ data: [] })
    expect(calls[0]!.url).toBe('/api/v1/accounts?limit=5')
    expect(calls[0]!.init.credentials).toBe('same-origin')
    expect(calls[0]!.init.headers).not.toHaveProperty('X-XSRF-TOKEN')
    expect(calls[0]!.init.headers).not.toHaveProperty('X-Cortex-User')
    expect(calls[0]!.init.headers['Accept-Language']).toBe('en')
  })

  it('sends the decoded CSRF token and the user on writes', async () => {
    const { client, calls } = setup([json({}, 201)])

    await client.request('POST', '/accounts', { body: { name: 'A' } })
    expect(calls[0]!.init.headers).toMatchObject({ 'X-XSRF-TOKEN': 'abc=', 'X-Cortex-User': 'user-1' })
  })

  it('asks for the CSRF cookie when there is none, and sends no user on logout', async () => {
    const { client, calls } = setup([empty(), empty()], { cookie: '' })

    await client.request('POST', '/auth/logout')
    expect(calls.map((call) => call.url)).toEqual(['/sanctum/csrf-cookie', '/api/v1/auth/logout'])
    expect(calls[1]!.init.headers).not.toHaveProperty('X-Cortex-User')
  })

  it('refuses a write without a known user, before any request', async () => {
    const { client, calls } = setup([], { userId: null })

    await expect(client.request('PUT', '/accounts/1', { body: {} })).rejects.toMatchObject({ code: 'missing_user' })
    expect(calls).toHaveLength(0)
  })

  it('renews CSRF and repeats only once after a 419', async () => {
    const expired = () => json({ code: 'csrf_token_mismatch' }, 419)
    const { client, calls } = setup([expired(), empty(), expired()])

    await expect(client.request('POST', '/accounts', { body: {} })).rejects.toMatchObject({ status: 419 })
    expect(calls).toHaveLength(3)
  })

  it('turns an RFC 9457 problem into a typed error', async () => {
    const errors = [{ field: 'name', code: 'required' }]
    const problem = { code: 'validation_failed', detail: 'x', errors, request_id: 'r1' }
    const { client } = setup([json(problem, 422, { 'Retry-After': '7' })])
    const error = await client.request('GET', '/accounts').catch((cause: unknown) => cause)

    expect(error).toBeInstanceOf(ApiError)
    expect(error).toMatchObject({ status: 422, code: 'validation_failed', detail: 'x', errors, requestId: 'r1', retryAfter: 7 })
  })

  it('covers non-problem pages and network failures', async () => {
    const { client } = setup([new Response('<html>', { status: 502 })])

    await expect(client.request('GET', '/accounts')).rejects.toMatchObject({ status: 502, code: 'http_error' })
    await expect(client.request('GET', '/accounts')).rejects.toMatchObject({ status: 0, code: 'network_error' })
  })

  it('stays inside /api/v1', async () => {
    const { client, calls } = setup([])

    for (const path of ['accounts', '/../internal/tick']) {
      await expect(client.request('GET', path)).rejects.toMatchObject({ code: 'invalid_path' })
    }
    expect(calls).toHaveLength(0)
  })

  it('does not throw on a malformed cookie', () => {
    expect(readCookie('XSRF-TOKEN=%E0%A4%A', 'XSRF-TOKEN')).toBeNull()
  })
})
