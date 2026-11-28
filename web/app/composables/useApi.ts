export function useApi() {
  const { userId, status } = useSessionState()
  const { $i18n } = useNuxtApp()
  const router = useRouter()

  const client = createApiClient({
    fetch: (url, init) => fetch(url, init),
    readCookies: () => document.cookie,
    locale: () => $i18n.locale.value,
    userId: () => userId.value,
    // A lost session only sends the person back to sign in: nothing on the device is erased.
    onSessionLost: () => {
      if (status.value !== 'in') return
      status.value = 'out'
      userId.value = null
      void router.replace('/login')
    },
  })

  return { ...client, userId }
}
