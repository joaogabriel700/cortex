import type { KeyValueStore } from './offline-store'

// What was last read, kept per user to look at without the server. Erased on sign out and when
// another account signs in here.

/** How long the app may be opened offline after the server last confirmed the session. */
export const OFFLINE_SESSION_DAYS = 14

export interface Cached<T> {
  data: T
  at: string
}

/** The session itself, the files of the import and the export are never kept. */
export const isCacheable = (path: string) => !['/auth/', '/imports', '/backup'].some((start) => path.startsWith(start))

export function cacheName(path: string, query: Record<string, unknown> = {}): string {
  const pairs = Object.entries(query)
    .flatMap(([key, value]) => (Array.isArray(value) ? value : [value]).map((item) => [key, item] as const))
    .filter(([, item]) => item !== null && item !== undefined)
    .map(([key, item]) => `${key}=${String(item)}`)
    .sort()

  return pairs.length ? `${path}?${pairs.join('&')}` : path
}

export function createCache(store: KeyValueStore, now = () => new Date()) {
  const key = (userId: string, name: string) => `cache|${userId}|${name}`

  async function clear(keep: (userId: string) => boolean) {
    for (const item of await store.keys('cache|')) {
      if (!keep(item.split('|')[1]!)) await store.delete(item)
    }
  }

  return {
    save: (userId: string, name: string, data: unknown) => store.set(key(userId, name), { data, at: now().toISOString() }),
    load: <T>(userId: string, name: string) => store.get<Cached<T>>(key(userId, name)),
    clearAll: () => clear(() => false),
    clearOthers: (userId: string) => clear((owner) => owner === userId),
    saveSession: (user: unknown) => store.set('session', { data: user, at: now().toISOString() }),
    forgetSession: () => store.delete('session'),
    async session<T>(): Promise<Cached<T> | null> {
      const found = await store.get<Cached<T>>('session')
      if (!found || now().getTime() - Date.parse(found.at) > OFFLINE_SESSION_DAYS * 86_400_000) return null

      return found
    },
  }
}
