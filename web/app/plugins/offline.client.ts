// Sends what is waiting, and keeps a copy of the main screens to open without internet.
export default defineNuxtPlugin((nuxtApp) => {
  const { status, user, userId } = useSessionState()
  const { staleSince } = useOfflineState()
  const api = useApi()
  const queue = useOutbox()

  // The same requests the screens make, so the saved copies answer them.
  async function warm() {
    if (!navigator.onLine) return
    const today = todayIn(user.value?.timezone)
    const filters: StatementFilters = { period: 'month', ...periodRange('month', today), account: '', category: '', kinds: [] }
    const reads: [string, Record<string, unknown>?][] = [
      ['/today'], ['/accounts', { include_archived: true, history_points: 0 }], ['/categories', { include_archived: true }],
      ['/transactions', statementQuery(filters)], ['/tasks/day', { date: today }], ['/tasks/routines'],
    ]
    for (const [path, query] of reads) {
      await api.request('GET', path, { query: query as never }).catch(() => {})
    }
  }

  async function start() {
    await queue.refresh()
    if (status.value === 'in') await queue.flush().then(warm)
  }

  nuxtApp.hook('app:mounted', () => {
    watch(userId, () => void start(), { immediate: true })
    nuxtApp.$router.afterEach(() => (staleSince.value = null))
    window.addEventListener('online', () => {
      staleSince.value = null
      void queue.flush().then(warm)
    })
    setInterval(() => void queue.flush(), 30_000)
  })
})
