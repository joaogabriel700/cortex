import { describe, expect, it } from 'vitest'
import { matchCommands } from '../app/utils/commands'

const list = [
  { id: 'a', label: 'Novo lançamento', to: '/financas/extrato', create: true },
  { id: 'b', label: 'Ir para Finanças', to: '/financas' },
  { id: 'c', label: 'Ir para Tarefas', to: '/tarefas' },
]

describe('matchCommands', () => {
  it('ignores accents and case, needs every word and keeps the order', () => {
    expect(matchCommands(list, '').map((c) => c.id)).toEqual(['a', 'b', 'c'])
    expect(matchCommands(list, 'LANCAMENTO').map((c) => c.id)).toEqual(['a'])
    expect(matchCommands(list, 'ir fin').map((c) => c.id)).toEqual(['b'])
    expect(matchCommands(list, 'xyz')).toEqual([])
  })
})
