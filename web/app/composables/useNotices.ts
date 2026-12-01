import type { Notice, NoticeType } from '~/utils/notices'

interface Center {
  items: Notice[]
  preferences: Record<NoticeType, boolean>
}

const POLL_MS = 5 * 60 * 1000

/** The notification center. Browser alerts only work while the app is open. */
export function useNotices() {
  const api = useApi()
  const { userId, status } = useSessionState()
  const { t } = useI18n()
  const router = useRouter()
  const center = useState<(Center & { owner: string }) | null>('notices', () => null)
  const seen = useState<string[]>('notices-seen', () => [])
  const alerts = useState('notices-alerts', () => false)

  const mine = computed(() => (center.value && center.value.owner === userId.value ? center.value : null))
  const unseen = computed(() => unknownNotices(mine.value?.items ?? [], seen.value).length)

  const key = (name: string) => `cortex.notices.${name}.${userId.value}`
  const read = (name: string): string[] => {
    try {
      const value: unknown = JSON.parse(localStorage.getItem(key(name)) ?? '[]')
      return Array.isArray(value) ? value.map(String) : []
    } catch {
      return []
    }
  }
  const write = (name: string, value: string[]) => {
    try {
      localStorage.setItem(key(name), JSON.stringify(value))
    } catch {
      // Storage full or blocked: the worst case is announcing again.
    }
  }

  const supported = () => typeof Notification !== 'undefined'

  async function show(title: string, body: string, path: string) {
    const options = { body, icon: '/icons/cortex-mark.svg', tag: `cortex:${path}:${body}` }
    try {
      const alert = new Notification(title, options)
      alert.onclick = () => {
        window.focus()
        void router.push(path)
      }
    } catch {
      // Some phones only allow it through the service worker.
      const registration = await navigator.serviceWorker?.getRegistration().catch(() => undefined)
      await registration?.showNotification(title, options).catch(() => {})
    }
  }

  function announce(items: Notice[]) {
    if (!alerts.value || !supported() || Notification.permission !== 'granted') return
    const shown = read('shown')
    const news = unknownNotices(items, shown)
    // Only what is still pending is remembered, so the list does not grow.
    write('shown', items.map((item) => item.key))
    if (news.length > 3) return void show('Cortex', t('notices.many', { count: news.length }), '/')
    for (const item of news) {
      void show(t(`notices.types.${item.type}`), item.title || t(`kinds.${item.kind}`), NOTICE_PATHS[item.type])
    }
  }

  async function load() {
    const owner = userId.value
    if (!owner || status.value !== 'in') return
    seen.value = read('seen')
    alerts.value = read('alerts')[0] === 'on'
    try {
      const { data } = await api.request<{ data: Center }>('GET', '/notifications', { fresh: true })
      if (userId.value !== owner) return
      center.value = { ...data, owner }
      announce(data.items)
    } catch {
      // Offline: what is on screen stays.
    }
  }

  function markSeen() {
    if (!mine.value) return
    seen.value = mine.value.items.map((item) => item.key)
    write('seen', seen.value)
  }

  async function setAlerts(on: boolean) {
    if (on && (!supported() || (await Notification.requestPermission()) !== 'granted')) return false
    alerts.value = on
    write('alerts', on ? ['on'] : [])
    if (on) announce(mine.value?.items ?? [])
    return true
  }

  async function save(preferences: Record<NoticeType, boolean>) {
    await api.request('PATCH', '/notification-preferences', { body: preferences })
    await load()
  }

  /** Called once, by the layout. */
  function watchNotices() {
    let timer: ReturnType<typeof setInterval> | undefined
    const onVisible = () => {
      if (document.visibilityState === 'visible') void load()
    }
    onMounted(() => {
      document.addEventListener('visibilitychange', onVisible)
      // Without alerts there is no polling, which would keep an idle session alive.
      timer = setInterval(() => alerts.value && void load(), POLL_MS)
    })
    onBeforeUnmount(() => {
      document.removeEventListener('visibilitychange', onVisible)
      clearInterval(timer)
    })
    // Also on every screen change, so what was just done leaves the list.
    watch([userId, status, () => router.currentRoute.value.path], () => void load(), { immediate: true })
  }

  return { center: mine, unseen, alerts, supported, load, markSeen, setAlerts, save, watchNotices }
}
