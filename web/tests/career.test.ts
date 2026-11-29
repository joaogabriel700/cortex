import { describe, expect, it } from 'vitest'
import { ApiError } from '../app/utils/api-client'
import { achievementText, byStage, type Application } from '../app/utils/career'
import { describeFailure } from '../app/utils/failures'

describe('career and large texts', () => {
  it('keeps the five stages of the board in order', () => {
    const board = byStage([{ stage: 'offer' } as Application])
    expect(board.map((column) => [column.stage, column.items.length])).toEqual([['applied', 0], ['test', 0], ['interview', 0], ['offer', 1], ['closed', 0]])
    expect(achievementText({ title: 'A', context: null, action: 'B', result: 'C', happened_on: '', tags: [] })).toBe('A\nB\nC')
  })

  it('explains a body that is too large, even without a problem document', () => {
    expect(describeFailure(new ApiError(413, 'http_error')).key).toBe('payload_too_large')
  })
})
