export default defineNuxtPlugin(() => {
  const guard = useAccountGuard()
  const { status, userId } = useSessionState()
  const api = useApi()
  let asking = false

  // Fires in this tab when another one signs in or out.
  window.addEventListener('storage', (event) => {
    if (event.key === SESSION_MARKER || event.key === null) guard.check()
  })

  // On the way back to the tab, ask the server who is signed in: covers blocked storage.
  async function confirm() {
    if (document.hidden || status.value !== 'in' || asking || guard.check()) return
    asking = true
    const mine = userId.value
    try {
      const { data } = await api.request<{ data: { user: { id: string } } }>('GET', '/auth/session')
      if (userId.value === mine && data.user.id !== mine) guard.restart()
    } catch {
      // A 401 is already handled by the client; offline keeps the screen as it is.
    } finally {
      asking = false
    }
  }
  document.addEventListener('visibilitychange', () => void confirm())
  window.addEventListener('focus', () => void confirm())
})
