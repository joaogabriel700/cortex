<script setup lang="ts">
import { ApiError } from '~/utils/api-client'

const { t } = useI18n()
const { userId } = useSessionState()
const { pending } = useOfflineState()
const online = useOnline()
const { busy, failure, run } = useSubmit()

const NAMES = { json: 'cortex-backup', csv: 'cortex-lancamentos' }

// A plain fetch: the answer is a file, and it is never kept on the device.
function download(format: 'json' | 'csv') {
  return run(async () => {
    const response = await fetch(`/api/v1/backup/export?format=${format}`, {
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { 'Accept': 'application/json', 'X-Cortex-User': userId.value ?? '' },
    }).catch(() => {
      throw new ApiError(0, 'network_error')
    })
    if (!response.ok) throw new ApiError(response.status, 'export_failed')

    const url = URL.createObjectURL(await response.blob())
    const link = Object.assign(document.createElement('a'), { href: url, download: `${NAMES[format]}-${new Date().toISOString().slice(0, 10)}.${format}` })
    document.body.append(link)
    link.click()
    link.remove()
    setTimeout(() => URL.revokeObjectURL(url), 10_000)
  })
}
</script>

<template>
  <div class="form">
    <FinanceFormFailure :failure="failure" />
    <p class="muted">{{ t('profile.exportText') }}</p>
    <UiBanner tone="warning">{{ t('profile.exportCsvNoCards') }}</UiBanner>
    <UiBanner v-if="pending.length" tone="warning" role="status">{{ t('profile.exportPending', { count: pending.length }) }}</UiBanner>
    <UiButton :loading="busy" :disabled="!online" @press="download('json')">{{ t('profile.exportJson') }}</UiButton>
    <UiButton :loading="busy" :disabled="!online" @press="download('csv')">{{ t('profile.exportCsv') }}</UiButton>
  </div>
</template>
