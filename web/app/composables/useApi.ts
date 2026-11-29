export function useApi() {
  const { userId, status } = useSessionState()
  const { $i18n } = useNuxtApp()
  const router = useRouter()
  const guard = useAccountGuard()

  const client = createApiClient({
    fetch: (url, init) => fetch(url, init),
    readCookies: () => document.cookie,
    locale: () => $i18n.locale.value,
    userId: () => userId.value,
    // A lost session only sends the person back to sign in: nothing on the device is erased.
    onSessionLost: () => {
      if (status.value !== 'in') return
      // An ended session must not open offline later. What waits to be sent stays.
      void offlineCache.forgetSession().catch(() => {})
      guard.end()
      void router.replace('/login')
    },
    accountChanged: guard.check,
    onAccountChanged: guard.restart,
  })

  const { staleSince } = useOfflineState()

  /** Reads are kept per user; without the server, the last copy answers, marked as old. */
  async function request<T = unknown>(method: HttpMethod, path: string, input: RequestOptions = {}): Promise<T> {
    const owner = userId.value
    if (method !== 'GET' || !owner || input.fresh || !isCacheable(path)) return client.request<T>(method, path, input)
    const name = cacheName(path, input.query)
    try {
      const data = await client.request<T>(method, path, input)
      // The account may have changed while waiting.
      if (userId.value === owner) void offlineCache.save(owner, name, data).catch(() => {})
      return data
    } catch (error) {
      if (!(error instanceof ApiError) || !(error.status === 0 ? error.code === 'network_error' : error.status >= 500)) throw error
      const saved = await offlineCache.load<T>(owner, name).catch(() => undefined)
      if (!saved || userId.value !== owner) throw error
      if (!staleSince.value || saved.at < staleSince.value) staleSince.value = saved.at
      return saved.data
    }
  }

  return { ...client, request, userId }
}
