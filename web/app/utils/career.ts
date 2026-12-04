import type { Synced } from './finance'

export const JOB_STAGES = ['applied', 'test', 'interview', 'offer', 'closed'] as const
export type JobStage = (typeof JOB_STAGES)[number]

export interface ApplicationFields {
  company: string
  role: string | null
  stage: JobStage
  link: string | null
  applied_on: string | null
  interview_on: string | null
  interview_time: string | null
  salary: string | null
  contacts: string | null
  resume_name: string | null
  resume_link: string | null
  notes: string | null
  /** The interviews after the first one (interview_on). */
  more_interviews: { on: string; time: string | null }[]
}
export type Application = Synced & ApplicationFields

export interface AchievementFields {
  happened_on: string
  title: string
  context: string | null
  action: string | null
  result: string | null
  tags: string[]
}
export type Achievement = Synced & AchievementFields

export interface Interview {
  id: string
  company: string
  role: string | null
  interview_on: string
  interview_time: string | null
}

export function applicationBody(item: ApplicationFields): ApplicationFields {
  const { company, role, stage, link, applied_on, interview_on, interview_time, salary, contacts, resume_name, resume_link, notes, more_interviews } = item

  return { company, role, stage, link, applied_on, interview_on, interview_time, salary, contacts, resume_name, resume_link, notes, more_interviews }
}

export const byStage = <T extends { stage: JobStage }>(items: readonly T[]) =>
  JOB_STAGES.map((stage) => ({ stage, items: items.filter((item) => item.stage === stage) }))

/** The text to paste into a resume. */
export const achievementText = (item: AchievementFields) => [item.title, item.context, item.action, item.result].filter(Boolean).join('\n')

export interface Idea extends Synced {
  content: string
  converted_to: 'task' | 'goal' | 'concept' | null
  converted_id: string | null
}
