import type { Synced } from './finance'

export const STAGES = ['wishlist', 'in_progress', 'paused', 'done'] as const
export const LEVELS = ['want', 'studying', 'mastered'] as const
export type Stage = (typeof STAGES)[number]
export type Level = (typeof LEVELS)[number]

export interface CourseFields {
  name: string
  area: string | null
  platform: string | null
  link: string | null
  price_cents: number | null
  currency: string
  priority: number
  stage: Stage
}
export type Course = Synced & CourseFields & { planned_month?: string | null }

export interface Flashcard {
  question: string
  answer: string
}

export interface ConceptFields {
  title: string
  note: string
  sources: string[]
  tags: string[]
  cards: Flashcard[]
  level: Level
  course_ids: string[]
  related_ids: string[]
}
export type Concept = Synced & ConceptFields & { review_on: string | null; last_reviewed_on: string | null }

/** Only web addresses become links; any other source stays as text. */
export const isWebLink = (text: string) => /^https?:\/\/\S+$/i.test(text)

export const lines = (text: string) => [...new Set(text.split('\n').map((line) => line.trim()).filter(Boolean))]
export const tagList = (text: string) => [...new Set(text.split(',').map((tag) => tag.trim()).filter(Boolean))]

/** Due today or before, the oldest first. */
export const dueConcepts = <T extends { review_on: string | null }>(concepts: readonly T[], today: string): T[] =>
  concepts.filter((item) => item.review_on !== null && item.review_on <= today).sort((a, b) => a.review_on!.localeCompare(b.review_on!))

export function matchesSearch(concept: Pick<ConceptFields, 'title' | 'tags' | 'note'>, search: string): boolean {
  const wanted = search.trim().toLowerCase()

  return !wanted || [concept.title, concept.note, ...concept.tags].some((text) => text.toLowerCase().includes(wanted))
}
