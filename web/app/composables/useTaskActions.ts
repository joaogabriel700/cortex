/** The writes shared by the tasks screen and the "Hoje" panel. */
export function useTaskActions(reload: () => Promise<unknown>) {
  const api = useApi()
  const { t } = useI18n()
  const { show } = useToast()
  const busy = ref('')

  async function write(id: string, request: () => Promise<unknown>) {
    if (busy.value) return
    busy.value = id
    try {
      await request()
    } catch (error) {
      show(t(`errors.${describeFailure(error).key}`), { tone: 'danger' })
    }
    await reload()
    busy.value = ''
  }

  const queue = useOutbox()
  const mark = (task: { id: string; title: string }, date: string, done: boolean) =>
    write(task.id, async () => {
      const result = await queue.write({
        kind: 'task_done', recordId: task.id, method: 'PUT', path: apiPath`/tasks/${task.id}/done`,
        body: { date, done }, label: { title: task.title, date },
      })
      if (result === 'queued') show(t('offline.kept'))
    })

  const change = (task: Task, changes: Partial<TaskFields>) =>
    write(task.id, () => api.request('PUT', apiPath`/tasks/${task.id}`, { body: { ...taskBody(task), ...changes }, version: task.sync_version }))

  return { busy, mark, change, write }
}
