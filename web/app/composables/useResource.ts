/** Data of one screen. A slow answer never replaces a newer one. */
export function useResource<T>(loader: () => Promise<T>) {
  const data = shallowRef<T | null>(null)
  const status = ref<'loading' | 'ready' | 'error'>('loading')
  let latest = 0

  /** "silent" keeps what is on screen while it refreshes, after a write. */
  async function load({ silent = false } = {}) {
    const mine = ++latest
    if (!silent) status.value = 'loading'
    try {
      const result = await loader()
      if (mine !== latest) return
      data.value = result
      status.value = 'ready'
    } catch {
      if (mine === latest) status.value = 'error'
    }
  }

  onMounted(() => load())
  // Something waiting was sent: show what the server has now.
  watch(useOfflineState().synced, () => void load({ silent: true }))
  onBeforeUnmount(() => latest++)

  return { data, status, load }
}
