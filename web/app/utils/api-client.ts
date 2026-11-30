// Same-origin client for the Laravel API: Sanctum cookie session, CSRF and RFC 9457 errors.
// No token is ever stored. A 401 is only reported: it never erases anything.

export type HttpMethod = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE'

export interface FieldError {
  field: string
  code: string
  message?: string
}

export class ApiError extends Error {
  override readonly name = 'ApiError'

  constructor(
    /** 0 when there was no HTTP response. */
    readonly status: number,
    /** Stable code: screens decide by it, never by the text. */
    readonly code: string,
    readonly detail?: string,
    readonly errors: FieldError[] = [],
    readonly requestId?: string,
    /** Seconds, from Retry-After. */
    readonly retryAfter?: number,
    /** The whole problem document, for the members only some codes have. */
    readonly problem: Record<string, unknown> = {},
  ) {
    super(code)
  }
}

export interface ApiClientOptions {
  fetch: (url: string, init: RequestInit) => Promise<Response>
  readCookies: () => string
  locale: () => string
  userId: () => string | null
  /** The session is gone (401). */
  onSessionLost?: () => void
  /** The server says another account is signed in on this browser. */
  onAccountChanged?: () => void
  /** True when another tab changed the account. The check reacts by itself. */
  accountChanged?: () => boolean
}

type QueryValue = string | number | boolean | null | undefined

export interface RequestOptions {
  body?: unknown
  /** An array repeats the parameter: kind=income&kind=expense. */
  query?: Record<string, QueryValue | readonly QueryValue[]>
  /** Version being replaced or removed, sent as If-Match. */
  version?: number
  /** A write that must create, sent as If-None-Match: *. */
  onlyNew?: boolean
  /** A read that must come from the server, never from the copy kept on the device. */
  fresh?: boolean
  signal?: AbortSignal
}

const BASE = '/api/v1'

/** Builds a path with every interpolated value encoded: apiPath`/accounts/${id}`. */
export function apiPath(strings: TemplateStringsArray, ...values: string[]): string {
  return strings.reduce((path, text, index) => path + text + (index < values.length ? encodeURIComponent(values[index]!) : ''), '')
}

// The only writes that do not carry X-Cortex-User.
const WITHOUT_USER = new Set(['/auth/login', '/auth/logout'])

export function readCookie(cookies: string, name: string): string | null {
  const entry = cookies.split('; ').find((item) => item.startsWith(`${name}=`))

  if (!entry) return null
  try {
    return decodeURIComponent(entry.slice(name.length + 1))
  } catch {
    return null
  }
}

export async function toApiError(response: Response): Promise<ApiError> {
  let body: Record<string, unknown> = {}

  try {
    const parsed: unknown = await response.json()
    if (typeof parsed === 'object' && parsed !== null) body = parsed as Record<string, unknown>
  } catch {
    // A proxy or crash page: there is no problem document to read.
  }

  const text = (value: unknown) => (typeof value === 'string' && value !== '' ? value : undefined)
  const retryAfter = Number(response.headers.get('Retry-After') ?? Number.NaN)

  return new ApiError(
    response.status,
    text(body.code) ?? 'http_error',
    text(body.detail),
    Array.isArray(body.errors) ? (body.errors as FieldError[]) : [],
    text(body.request_id),
    Number.isFinite(retryAfter) ? retryAfter : undefined,
    body,
  )
}

export function createApiClient(options: ApiClientOptions) {
  async function send(url: string, init: RequestInit): Promise<Response> {
    try {
      return await options.fetch(url, { ...init, credentials: 'same-origin', redirect: 'error' })
    } catch (cause) {
      if (cause instanceof Error && cause.name === 'AbortError') throw cause
      throw new ApiError(0, 'network_error')
    }
  }

  async function refreshCsrf(): Promise<void> {
    const response = await send('/sanctum/csrf-cookie', { method: 'GET', headers: { Accept: 'application/json' } })

    if (!response.ok) throw await toApiError(response)
  }

  /** `path` is relative to /api/v1 and starts with a slash. */
  async function request<T = unknown>(method: HttpMethod, path: string, input: RequestOptions = {}): Promise<T> {
    // No query, fragment, backslash or dot segment (plain or encoded) can arrive inside a path.
    if (!path.startsWith('/') || /\.\.|%2e|[?#\\]/i.test(path)) throw new ApiError(0, 'invalid_path')

    const write = method !== 'GET'
    const query = new URLSearchParams()
    for (const [key, value] of Object.entries(input.query ?? {})) {
      for (const item of Array.isArray(value) ? value : [value]) {
        if (item !== null && item !== undefined) query.append(key, String(item))
      }
    }
    const search = query.toString()
    const url = `${BASE}${path}${search ? `?${search}` : ''}`

    // Read once: a retry must never go out under another account.
    const userId = options.userId()
    const needsUser = write && !WITHOUT_USER.has(path)
    if (needsUser && !userId) throw new ApiError(0, 'missing_user')

    // Reads carry no user header, so a request must not cross a change of account.
    const guardAccount = () => {
      if (options.accountChanged?.() || (userId !== null && options.userId() !== userId)) {
        throw new ApiError(0, 'account_changed')
      }
    }

    const attempt = async () => {
      guardAccount()
      const headers: Record<string, string> = {
        Accept: 'application/json, application/problem+json',
        'Accept-Language': options.locale(),
      }
      if (input.body !== undefined) headers['Content-Type'] = 'application/json'
      if (needsUser && userId) headers['X-Cortex-User'] = userId
      if (input.version !== undefined) headers['If-Match'] = `"${input.version}"`
      if (input.onlyNew) headers['If-None-Match'] = '*'
      if (write) {
        if (!readCookie(options.readCookies(), 'XSRF-TOKEN')) await refreshCsrf()
        const token = readCookie(options.readCookies(), 'XSRF-TOKEN')
        if (token) headers['X-XSRF-TOKEN'] = token
      }

      return send(url, {
        method,
        headers,
        body: input.body === undefined ? undefined : JSON.stringify(input.body),
        signal: input.signal,
      })
    }

    let response = await attempt()
    // Expired CSRF token: renew it and repeat once.
    if (write && response.status === 419) {
      await refreshCsrf()
      response = await attempt()
    }
    if (!response.ok) {
      const error = await toApiError(response)
      if (error.status === 401) options.onSessionLost?.()
      if (error.code === 'user_mismatch') options.onAccountChanged?.()
      throw error
    }
    // Logout answers 204 and must be able to finish.
    if (response.status === 204) return undefined as T

    let data: T
    try {
      data = (await response.json()) as T
    } catch {
      throw new ApiError(response.status, 'invalid_response')
    }
    // The answer may already belong to the other account: it is thrown away.
    guardAccount()

    return data
  }

  return { request, refreshCsrf }
}
