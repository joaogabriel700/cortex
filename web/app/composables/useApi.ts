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
      guard.end()
      void router.replace('/login')
    },
    accountChanged: guard.check,
    onAccountChanged: guard.restart,
  })

  return { ...client, userId }
}
