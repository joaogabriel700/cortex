/** Archive and unarchive are a PUT of the whole record with archived_at changed. */
export function useArchive<T extends { id: string; sync_version: number; archived_at: string | null }>(options: {
  path: (id: string) => string
  body: (record: T) => object
  reload: () => void
}) {
  const api = useApi()
  const { t } = useI18n()
  const { show } = useToast()
  const busy = ref(false)

  async function write(record: T, archivedAt: string | null): Promise<T | null> {
    try {
      const response = await api.request<{ data: T }>('PUT', options.path(record.id), {
        body: { ...options.body(record), archived_at: archivedAt },
        version: record.sync_version,
      })
      return response.data
    } catch (error) {
      show(t(`errors.${describeFailure(error).key}`), { tone: 'danger' })
      return null
    } finally {
      options.reload()
    }
  }

  async function unarchive(record: T, name: string) {
    if (await write(record, null)) show(t('common.unarchived', { name }))
  }

  /** Call after the person confirmed. */
  async function archive(record: T, name: string) {
    if (busy.value) return false
    busy.value = true
    const saved = await write(record, new Date().toISOString())
    busy.value = false
    if (saved) {
      show(t('common.archived', { name }), { action: { label: t('common.undo'), run: () => void unarchive(saved, name) } })
    }
    return !!saved
  }

  return { busy, archive, unarchive }
}
