/** A small key-value store on this device. IndexedDB in the app, memory in the tests. */
export interface KeyValueStore {
  get: <T>(key: string) => Promise<T | undefined>
  set: (key: string, value: unknown) => Promise<void>
  delete: (key: string) => Promise<void>
  /** In key order. */
  keys: (prefix: string) => Promise<string[]>
}

export function memoryStore(): KeyValueStore {
  const data = new Map<string, unknown>()

  return {
    get: async <T>(key: string) => structuredClone(data.get(key)) as T | undefined,
    set: async (key, value) => void data.set(key, structuredClone(value)),
    delete: async (key) => void data.delete(key),
    keys: async (prefix) => [...data.keys()].filter((key) => key.startsWith(prefix)).sort(),
  }
}

export function indexedDbStore(name = 'cortex-offline'): KeyValueStore {
  let opened: Promise<IDBDatabase> | null = null
  const open = () =>
    (opened ??= new Promise<IDBDatabase>((resolve, reject) => {
      const request = indexedDB.open(name, 1)
      request.onupgradeneeded = () => request.result.createObjectStore('items')
      request.onsuccess = () => resolve(request.result)
      request.onerror = () => reject(request.error)
    }).catch((error) => {
      opened = null
      throw error
    }))

  // A write only counts once its transaction completes.
  async function run<T>(mode: IDBTransactionMode, work: (items: IDBObjectStore) => IDBRequest): Promise<T> {
    const database = await open()

    return new Promise<T>((resolve, reject) => {
      const transaction = database.transaction('items', mode)
      const request = work(transaction.objectStore('items'))
      transaction.oncomplete = () => resolve(request.result as T)
      transaction.onerror = transaction.onabort = () => reject(transaction.error ?? request.error)
    })
  }

  // Vue proxies cannot be cloned by IndexedDB.
  const plain = (value: unknown) => JSON.parse(JSON.stringify(value)) as unknown

  return {
    get: <T>(key: string) => run<T | undefined>('readonly', (items) => items.get(key)),
    set: async (key, value) => void (await run('readwrite', (items) => items.put(plain(value), key))),
    delete: async (key) => void (await run('readwrite', (items) => items.delete(key))),
    keys: async (prefix) => (await run<string[]>('readonly', (items) => items.getAllKeys(IDBKeyRange.bound(prefix, `${prefix}\uffff`)))),
  }
}
