import { describe, expect, it } from 'vitest'
import { ApiError } from '../app/utils/api-client'
import { cacheName, createCache } from '../app/utils/offline-cache'
import { memoryStore } from '../app/utils/offline-store'
import { createOutbox, OutboxBusy, type NewOp, type Op, type Transport } from '../app/utils/outbox'

const op = (kind: NewOp['kind'], recordId = 'r1', extra: Partial<NewOp> = {}): NewOp => ({
  userId: 'ana', kind, recordId, method: kind === 'tx_create' ? 'POST' : kind === 'tx_delete' ? 'DELETE' : 'PUT',
  path: '/transactions', body: kind === 'tx_delete' ? undefined : { id: recordId, amount_cents: 500 }, label: { title: 'Café' }, ...extra,
})

/** A server that keeps records by id and can lose the answer after applying. */
function server() {
  const records = new Map<string, Record<string, unknown>>()
  const log: string[] = []
  let lose = 0
  let down = false
  const transport: Transport = {
    send: async (item: Op) => {
      if (down) throw new ApiError(0, 'network_error')
      log.push(item.kind)
      const found = records.get(item.recordId)
      if (item.kind === 'tx_create') {
        if (found && found.amount_cents !== item.body!.amount_cents) throw new ApiError(409, 'write_rejected')
        if (!found) records.set(item.recordId, { ...item.body, sync_version: 1 })
      } else if (item.kind !== 'task_done') {
        if (!found) throw new ApiError(404, 'not_found')
        if (found.sync_version !== item.version) throw new ApiError(412, 'version_conflict')
        if (item.kind === 'tx_delete') records.delete(item.recordId)
        else records.set(item.recordId, { ...found, ...item.body, sync_version: item.version! + 1 })
      }
      if (lose-- > 0) throw new ApiError(0, 'network_error')
    },
    read: async (id) => records.get(id) ?? null,
  }

  return { records, log, transport, loseAnswers: (n: number) => (lose = n), setDown: (value: boolean) => (down = value) }
}

describe('offline queue', () => {
  it('never duplicates an entry when the answer is lost', async () => {
    const outbox = createOutbox(memoryStore())
    const remote = server()
    await outbox.add(op('tx_create'))
    remote.loseAnswers(1)
    expect(await outbox.flush('ana', remote.transport)).toEqual({ sent: 0 })
    await outbox.flush('ana', remote.transport)
    expect(remote.records.size).toBe(1)
    expect(await outbox.list('ana')).toEqual([])
  })

  it('treats a repeated update or delete that already arrived as done', async () => {
    const outbox = createOutbox(memoryStore())
    const remote = server()
    remote.records.set('r1', { amount_cents: 100, sync_version: 3 })
    remote.records.set('r2', { amount_cents: 100, sync_version: 3 })
    await outbox.add(op('tx_update', 'r1', { version: 3 }))
    await outbox.add(op('tx_delete', 'r2', { version: 3 }))
    remote.loseAnswers(1)
    await outbox.flush('ana', remote.transport)
    await outbox.flush('ana', remote.transport)
    await outbox.flush('ana', remote.transport)
    expect(await outbox.list('ana')).toEqual([])
    expect([remote.records.get('r1')!.amount_cents, remote.records.has('r2')]).toEqual([500, false])
  })

  it('keeps a conflict visible and lets the person apply theirs or discard it', async () => {
    const outbox = createOutbox(memoryStore())
    const remote = server()
    remote.records.set('r1', { amount_cents: 900, sync_version: 7 })
    await outbox.add(op('tx_update', 'r1', { version: 3 }))
    await outbox.add(op('tx_create', 'r9'))
    await outbox.flush('ana', remote.transport)
    const [refused] = await outbox.list('ana')
    expect([refused!.state, refused!.error!.status, refused!.current!.amount_cents, remote.records.has('r9')]).toEqual(['rejected', 412, 900, true])
    // Nothing is changed behind it.
    await expect(outbox.add(op('tx_delete', 'r1', { version: 7 }))).rejects.toBeInstanceOf(OutboxBusy)
    await outbox.retry(refused!.key)
    await outbox.flush('ana', remote.transport)
    expect([remote.records.get('r1')!.amount_cents, (await outbox.list('ana')).length]).toEqual([500, 0])
  })

  it('merges only what surely never left', async () => {
    const outbox = createOutbox(memoryStore())
    await outbox.add(op('tx_create'))
    await outbox.add(op('tx_update', 'r1', { body: { amount_cents: 700 } }))
    expect((await outbox.list('ana'))[0]!.body).toEqual({ id: 'r1', amount_cents: 700 })
    await outbox.add(op('tx_delete'))
    expect(await outbox.list('ana')).toEqual([])

    const remote = server()
    await outbox.add(op('tx_create'))
    remote.setDown(true)
    await outbox.flush('ana', remote.transport)
    await expect(outbox.add(op('tx_delete'))).rejects.toBeInstanceOf(OutboxBusy)
    expect(await outbox.list('ana')).toHaveLength(1)
  })

  it('does not let one failing item hold the others, and keeps it to send once', async () => {
    const outbox = createOutbox(memoryStore())
    const remote = server()
    let broken = true
    const transport: Transport = {
      ...remote.transport,
      send: async (item) => {
        if (broken && item.recordId === 'r1') throw new ApiError(500, 'internal_error')
        return remote.transport.send(item)
      },
    }
    await outbox.add(op('tx_create', 'r1'))
    await outbox.add(op('tx_create', 'r2'))
    expect(await outbox.flush('ana', transport)).toEqual({ sent: 1 })
    const [stuck] = await outbox.list('ana')
    expect([stuck!.recordId, stuck!.state, stuck!.error!.status, remote.records.has('r2')]).toEqual(['r1', 'pending', 500, true])
    broken = false
    await outbox.flush('ana', transport)
    expect([[...remote.records.keys()].sort(), await outbox.list('ana')]).toEqual([['r1', 'r2'], []])
  })

  it('waits while the server is unreachable, but not forever for the same item', async () => {
    const outbox = createOutbox(memoryStore())
    const sent: string[] = []
    const transport: Transport = {
      read: async () => null,
      send: async (item) => {
        if (item.recordId === 'r1') throw new ApiError(503, 'temporarily_unavailable')
        sent.push(item.recordId)
      },
    }
    await outbox.add(op('tx_create', 'r1'))
    await outbox.add(op('tx_create', 'r2'))
    await outbox.flush('ana', transport)
    await outbox.flush('ana', transport)
    expect(sent).toEqual([])
    await outbox.flush('ana', transport)
    expect([sent, (await outbox.list('ana')).map((item) => item.recordId)]).toEqual([['r2'], ['r1']])
  })

  it.each([500, 422])('does not bring back an item discarded while it was being sent (%i)', async (status) => {
    const outbox = createOutbox(memoryStore())
    const transport: Transport = {
      read: async () => null,
      send: async (item) => {
        await outbox.discard(item.key)
        throw new ApiError(status, 'x')
      },
    }
    await outbox.add(op('tx_create'))
    await outbox.flush('ana', transport)
    expect(await outbox.list('ana')).toEqual([])
  })

  it('keeps only the last mark of a day, and each account to itself', async () => {
    const outbox = createOutbox(memoryStore())
    const mark = (date: string, done: boolean) => op('task_done', 't1', { body: { date, done } })
    await outbox.add(mark('2026-03-01', true))
    await outbox.add(mark('2026-03-02', true))
    await outbox.add(mark('2026-03-01', false))
    expect((await outbox.list('ana')).map((item) => [item.body!.date, item.body!.done])).toEqual([['2026-03-02', true], ['2026-03-01', false]])
    expect(await outbox.list('bia')).toEqual([])
    const remote = server()
    await outbox.flush('bia', remote.transport)
    expect(remote.log).toEqual([])
  })
})

describe('offline cache', () => {
  it('keeps each account apart and erases the others', async () => {
    let time = new Date('2026-03-01T00:00:00Z')
    const cache = createCache(memoryStore(), () => time)
    await cache.save('ana', '/accounts', 1)
    await cache.save('bia', '/accounts', 2)
    await cache.saveSession({ id: 'ana' })
    expect((await cache.load('bia', '/accounts'))!.data).toBe(2)
    await cache.clearOthers('ana')
    expect([await cache.load('bia', '/accounts'), (await cache.load('ana', '/accounts'))!.data]).toEqual([undefined, 1])
    expect((await cache.session())!.data).toEqual({ id: 'ana' })
    time = new Date('2026-03-16T00:00:00Z')
    expect(await cache.session()).toBeNull()
    await cache.clearAll()
    expect(await cache.load('ana', '/accounts')).toBeUndefined()
    expect(cacheName('/transactions', { to: 'b', from: 'a', kind: [], cursor: null })).toBe('/transactions?from=a&to=b')
  })
})
