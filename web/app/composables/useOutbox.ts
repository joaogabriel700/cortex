export function useOutbox() {
  const { pending, synced } = useOfflineState()
  const { userId, status } = useSessionState()
  const api = useApi()

  async function refresh() {
    pending.value = userId.value ? await outbox.list(userId.value).catch(() => pending.value) : []
  }

  const transport: Transport = {
    send: (op) => api.request(op.method, op.path, { body: op.body, version: op.version }),
    read: async (recordId) => {
      try {
        // Straight from the server: a saved copy would hide what really happened.
        return (await api.request<{ data: Record<string, unknown> }>('GET', apiPath`/transactions/${recordId}`, { fresh: true })).data
      } catch (error) {
        if (error instanceof ApiError && error.status === 404) return null
        throw error
      }
    },
  }

  async function flush() {
    const user = userId.value
    if (!user || status.value !== 'in' || !navigator.onLine) return
    if (!(await outbox.list(user).catch(() => [])).some((op) => op.state === 'pending')) return refresh()
    try {
      // The session may have changed while offline: confirm who is signed in before writing.
      const { data } = await api.request<{ data: { user: { id: string } } }>('GET', '/auth/session')
      if (data.user.id !== user) return useAccountGuard().restart()
      const { sent } = await outbox.flush(user, transport)
      if (sent) synced.value++
    } catch {
      // Offline or signed out: everything stays in the queue.
    }
    await refresh()
  }

  /**
   * Sends now when possible; otherwise keeps it to send later. A refusal while online is thrown,
   * so the form shows it as always.
   */
  async function write(input: Omit<NewOp, 'userId'>): Promise<'sent' | 'queued'> {
    const op: NewOp = { ...input, userId: userId.value! }
    const waiting = (await outbox.list(op.userId).catch(() => [])).some((item) => item.recordId === op.recordId)
    let attempted = false

    if (!waiting && navigator.onLine) {
      try {
        await api.request(op.method, op.path, { body: op.body, version: op.version })
        return 'sent'
      } catch (error) {
        if (!isTransient(error) || (error instanceof ApiError && [401, 429].includes(error.status))) throw error
        // It may have arrived: the same id and version make sending again safe.
        attempted = true
      }
    }

    await outbox.add(op, attempted)
    await refresh()
    if (navigator.onLine) void flush()

    return 'queued'
  }

  async function retry(key: string) {
    await outbox.retry(key)
    await refresh()
    await flush()
  }

  async function discard(key: string) {
    await outbox.discard(key)
    synced.value++
    await refresh()
  }

  return { pending, refresh, flush, write, retry, discard }
}
