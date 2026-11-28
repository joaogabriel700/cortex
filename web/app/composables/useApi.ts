export function useApi() {
  /** Id of the signed-in user. The session flow sets it; it is sent as X-Cortex-User. */
  const userId = useState<string | null>('api-user-id', () => null)
  const { $i18n } = useNuxtApp()

  const client = createApiClient({
    fetch: (url, init) => fetch(url, init),
    readCookies: () => document.cookie,
    locale: () => $i18n.locale.value,
    userId: () => userId.value,
  })

  return { ...client, userId }
}
