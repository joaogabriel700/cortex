// Writes waiting for the server, in order. The rules that matter:
//  - a record keeps the id made on this device, so sending again never creates a second one;
//  - an operation that may have arrived is never merged or removed by a later one;
//  - a refused operation stays, visible, until the person decides.
import { ApiError, type HttpMethod } from './api-client'
import type { KeyValueStore } from './offline-store'

export type OpKind = 'tx_create' | 'tx_update' | 'tx_delete' | 'task_done'

export interface Op {
  key: string
  userId: string
  kind: OpKind
  recordId: string
  method: HttpMethod
  path: string
  body?: Record<string, unknown>
  /** The version being replaced or removed (If-Match). */
  version?: number
  /** What to show about it: it must make sense without the server. */
  label: { title: string; cents?: number; date?: string }
  state: 'pending' | 'rejected'
  /** It may have reached the server. */
  attempted: boolean
  /** Why it was refused, or the last server failure of one still waiting. */
  error?: { status: number; code: string }
  /** Times the server failed on this operation. */
  failures?: number
  /** The record as the server has it, after a conflict. */
  current?: Record<string, unknown>
}

export type NewOp = Omit<Op, 'key' | 'state' | 'attempted' | 'error' | 'failures' | 'current'>

/** The server, or the way to it, may be down: the first failures stop the whole queue. */
const UNREACHABLE = [502, 503, 504]
const PATIENCE = 2

/** The record already has an operation that cannot be changed: it must be sent or solved first. */
export class OutboxBusy extends Error {
  constructor() {
    super('outbox_busy')
  }
}

export interface Transport {
  send: (op: Op) => Promise<unknown>
  /** The record as the server has it, or null when it does not exist. */
  read: (recordId: string) => Promise<Record<string, unknown> | null>
}

/** Worth trying again later: nothing says the operation itself is wrong. */
export function isTransient(error: unknown): boolean {
  if (!(error instanceof ApiError)) return true

  return (
    error.status === 0 || error.status >= 500 || [401, 408, 419, 429].includes(error.status) ||
    ['user_mismatch', 'invalid_response', 'account_changed', 'missing_user'].includes(error.code)
  )
}

/** The server record already holds what the operation wanted to write. */
export function alreadyApplied(op: Op, record: Record<string, unknown> | null): boolean {
  if (!record || !op.body) return false

  return Object.entries(op.body).every(([field, value]) => field === 'id' || (record[field] ?? null) === (value ?? null))
}

// The date of a mark tells the days of a routine apart.
const sameTarget = (a: Op | NewOp, b: Op | NewOp) =>
  a.recordId === b.recordId && (a.kind !== 'task_done' || a.body?.date === b.body?.date)

export function createOutbox(
  store: KeyValueStore,
  options: { lock?: <T>(work: () => Promise<T>) => Promise<T>; now?: () => number } = {},
) {
  // Keeps two writers (tabs) from changing the queue at once.
  let chain: Promise<unknown> = Promise.resolve()
  const lock = options.lock ?? (<T>(work: () => Promise<T>) => {
    const result = chain.then(work, work)
    chain = result.catch(() => {})

    return result
  })
  const now = options.now ?? (() => Date.now())
  let last = 0

  async function list(userId: string): Promise<Op[]> {
    const keys = await store.keys(`op|${userId}|`)
    const found = await Promise.all(keys.map((key) => store.get<Op>(key)))

    return found.filter((op): op is Op => !!op)
  }

  function nextKey(userId: string) {
    last = Math.max(last + 1, now() * 1000)

    return `op|${userId}|${String(last).padStart(20, '0')}`
  }

  const save = (op: Op) => store.set(op.key, op)

  /** Records the outcome of a send, unless the person discarded the item while it was leaving. */
  const keep = (op: Op) =>
    lock(async () => {
      if (await store.get<Op>(op.key)) await save(op)
    })

  /** `attempted` says the first send already happened and may have arrived. */
  function add(input: NewOp, attempted = false) {
    return lock(async () => {
      const mine = (await list(input.userId)).filter((op) => sameTarget(op, input))
      // Only an operation that surely never left can be changed or dropped.
      const open = mine.find((op) => op.state === 'pending' && !op.attempted)

      if (input.kind !== 'task_done') {
        if (mine.some((op) => op !== open)) throw new OutboxBusy()
        if (open && !attempted) {
          if (input.kind === 'tx_update') {
            const body = open.kind === 'tx_create' ? { ...input.body, id: open.recordId } : input.body
            return save({ ...open, body, label: input.label })
          }
          if (input.kind === 'tx_delete') {
            await store.delete(open.key)
            // Created and removed before being sent: the server never needs to know.
            if (open.kind === 'tx_create') return
          }
        } else if (open) throw new OutboxBusy()
      } else if (open && !attempted) {
        await store.delete(open.key)
      }

      await save({ ...input, key: nextKey(input.userId), state: 'pending', attempted })
    })
  }

  let flushing: Promise<{ sent: number }> | null = null

  async function send(userId: string, transport: Transport) {
    let sent = 0
    const blocked = new Set<string>()

    for (const queued of await list(userId)) {
      // Marked before leaving, so a crash in the middle still counts as maybe arrived.
      const op = await lock(async () => {
        const current = await store.get<Op>(queued.key)
        if (!current) return null
        if (current.state === 'rejected' || blocked.has(current.recordId)) {
          blocked.add(current.recordId)
          return null
        }
        const marked = { ...current, attempted: true }
        await save(marked)

        return marked
      })
      if (!op) continue

      let failure: unknown = null
      let current: Record<string, unknown> | null = null
      try {
        await transport.send(op)
      } catch (error) {
        failure = error
        if (error instanceof ApiError && error.status >= 500) {
          // It stays waiting, visible, and goes again later with the same id and version.
          const failures = (op.failures ?? 0) + 1
          await keep({ ...op, failures, error: { status: error.status, code: error.code } })
          // One that keeps failing only holds what comes after it for the same record.
          if (UNREACHABLE.includes(error.status) && failures <= PATIENCE) break
          blocked.add(op.recordId)
          continue
        }
        // Order matters: nothing later goes before this one.
        if (isTransient(error)) break

        const api = error as ApiError
        if (op.kind === 'tx_delete' && api.status === 404) failure = null
        else if ((op.kind === 'tx_create' && api.status === 409) || (op.kind === 'tx_update' && api.status === 412) || (op.kind === 'tx_delete' && api.status === 412)) {
          try {
            current = await transport.read(op.recordId)
          } catch (readError) {
            if (isTransient(readError)) break
          }
          // The first try arrived and only its answer was lost.
          if (op.kind !== 'tx_delete' && alreadyApplied(op, current)) failure = null
        }
      }

      if (!failure) {
        await lock(() => store.delete(op.key))
        sent++
        continue
      }

      const api = failure as ApiError
      blocked.add(op.recordId)
      await keep({ ...op, state: 'rejected', error: { status: api.status, code: api.code }, current: current ?? undefined })
    }

    return { sent }
  }

  /** One flush at a time. */
  function flush(userId: string, transport: Transport) {
    return (flushing ??= send(userId, transport).finally(() => (flushing = null)))
  }

  /** Asked by the person on a refused operation. With a newer version, "mine" replaces it. */
  function retry(key: string) {
    return lock(async () => {
      const op = await store.get<Op>(key)
      if (!op) return
      const version = typeof op.current?.sync_version === 'number' ? op.current.sync_version : op.version
      await save({ ...op, version, state: 'pending', attempted: false, error: undefined, failures: undefined, current: undefined })
    })
  }

  const discard = (key: string) => lock(() => store.delete(key))

  async function discardAll(userId: string) {
    for (const op of await list(userId)) await discard(op.key)
  }

  return { list, add, flush, retry, discard, discardAll }
}
