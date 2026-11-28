// Every route needs a session, except sign in. What really protects the data is the API.
export default defineNuxtRouteMiddleware(async (to) => {
  const session = useSession()
  await session.ensure()

  if (session.status.value === 'out' && to.path !== '/login') return navigateTo('/login', { replace: true })
  if (session.status.value === 'in' && to.path === '/login') return navigateTo('/', { replace: true })
})
