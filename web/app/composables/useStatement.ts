/** The paginated statement: first page when the filters change, then "load more" by cursor. */
export function useStatement(filters: StatementFilters, valid: () => boolean) {
  const api = useApi()
  const items = shallowRef<Transaction[]>([])
  const status = ref<'loading' | 'ready' | 'error'>('loading')
  const cursor = ref<string | null>(null)
  const loadingMore = ref(false)
  const moreFailed = ref(false)
  /** No record at all, not just none with these filters. */
  const never = ref(false)
  let latest = 0

  const fetchPage = (after?: string | null) =>
    api.request<StatementPage>('GET', '/transactions', { query: statementQuery(filters, after) })

  async function load({ silent = false } = {}) {
    if (!valid()) return
    const mine = ++latest
    loadingMore.value = moreFailed.value = false
    if (!silent) status.value = 'loading'
    try {
      const page = await fetchPage()
      let none = false
      if (!page.data.length) {
        // Only picks the empty message: without it (offline), the list still shows.
        const any = await api.request<StatementPage>('GET', '/transactions', { query: { limit: 1 } }).catch(() => null)
        none = !!any && !any.data.length
      }
      if (mine !== latest) return
      items.value = page.data
      cursor.value = page.meta.next_cursor
      never.value = none
      status.value = 'ready'
    } catch {
      if (mine === latest) status.value = 'error'
    }
  }

  async function more() {
    if (!cursor.value || loadingMore.value) return
    const mine = latest
    loadingMore.value = true
    moreFailed.value = false
    try {
      const page = await fetchPage(cursor.value)
      // The filters changed meanwhile: this page belongs to the old list.
      if (mine !== latest) return
      const seen = new Set(items.value.map((item) => item.id))
      items.value = [...items.value, ...page.data.filter((item) => !seen.has(item.id))]
      cursor.value = page.meta.next_cursor
    } catch {
      if (mine === latest) moreFailed.value = true
    } finally {
      if (mine === latest) loadingMore.value = false
    }
  }

  watch(() => JSON.stringify(filters), () => load())
  watch(useOfflineState().synced, () => void load({ silent: true }))
  onMounted(() => load())
  onBeforeUnmount(() => latest++)

  return { items, status, cursor, loadingMore, moreFailed, never, load, more }
}
