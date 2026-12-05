/** Ease-out position of a count from `from` to `to`, at `elapsed` of `duration` ms. Whole cents only. */
export function countAt(from: number, to: number, elapsed: number, duration: number): number {
  if (elapsed >= duration || duration <= 0) return to
  const progress = 1 - (1 - Math.max(0, elapsed) / duration) ** 3

  return Math.round(from + (to - from) * progress)
}
