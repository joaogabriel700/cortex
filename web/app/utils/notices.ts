// What the notification center remembers on this device: only record keys, never their text.

export type NoticeType = 'bills' | 'tasks' | 'habits' | 'reviews' | 'interviews'

export const NOTICE_TYPES: NoticeType[] = ['bills', 'tasks', 'habits', 'reviews', 'interviews']

export interface Notice {
  key: string
  type: NoticeType
  title: string
  kind: string | null
  date: string
  late: boolean
}

export const NOTICE_PATHS: Record<NoticeType, string> = {
  bills: '/', tasks: '/tarefas', habits: '/tarefas', reviews: '/estudos', interviews: '/carreira',
}

export const unknownNotices = (items: Notice[], known: readonly string[]) => {
  const set = new Set(known)
  return items.filter((item) => !set.has(item.key))
}
