// One cache and one queue for the whole app.
const store = import.meta.client && typeof indexedDB !== 'undefined' ? indexedDbStore() : memoryStore()
export const offlineCache = createCache(store)
// Tabs of the same browser take turns on the queue.
export const outbox = createOutbox(
  store,
  typeof navigator !== 'undefined' && navigator.locks
    ? { lock: <T>(work: () => Promise<T>) => navigator.locks.request('cortex-outbox', work) as Promise<T> }
    : {},
)

export function useOfflineState() {
  return {
    /** When the data on screen was saved, if it did not come from the server just now. */
    staleSince: useState<string | null>('stale-since', () => null),
    pending: useState<Op[]>('outbox', () => []),
    /** Grows after something was sent: screens reload. */
    synced: useState<number>('outbox-synced', () => 0),
  }
}
