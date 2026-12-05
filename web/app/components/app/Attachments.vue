<script setup lang="ts">
import { ApiError } from '~/utils/api-client'

interface Attachment { id: string; file_name: string; media_type: string; size_bytes: number; sync_version: number }
const props = defineProps<{ applicationId?: string; conceptId?: string }>()

const { t } = useI18n()
const api = useApi()
const online = useOnline()
const { userId } = useSessionState()
const { busy, failure, run } = useSubmit()
const owner = computed(() => ({ application_id: props.applicationId ?? null, concept_id: props.conceptId ?? null }))
const { data, load } = useResource(async () => (await api.request<{ data: Attachment[] }>('GET', '/attachments', {
  query: props.applicationId ? { application_id: props.applicationId } : { concept_id: props.conceptId! }, fresh: true,
})).data)
const tooLarge = ref(false)
const size = (bytes: number) => (bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : `${Math.ceil(bytes / 1024)} KB`)

async function pick(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  tooLarge.value = !!file && file.size > 5 * 1024 * 1024
  if (!file || tooLarge.value) return
  await run(async () => {
    await api.request('POST', '/attachments', { body: { id: uuidv7(), ...owner.value, file_name: file.name.slice(0, 255), content: toBase64(await file.arrayBuffer()) } })
    await load({ silent: true })
  })
}

// Always a download, never opened by the app: a lesson page is not shown here.
function download(item: Attachment) {
  return run(async () => {
    const response = await fetch(`/api/v1/attachments/${encodeURIComponent(item.id)}/file`, {
      credentials: 'same-origin', cache: 'no-store', headers: { 'X-Cortex-User': userId.value ?? '' },
    }).catch(() => {
      throw new ApiError(0, 'network_error')
    })
    if (!response.ok) throw new ApiError(response.status, 'not_found')
    const url = URL.createObjectURL(new Blob([await response.arrayBuffer()], { type: 'application/octet-stream' }))
    const link = Object.assign(document.createElement('a'), { href: url, download: item.file_name })
    document.body.append(link)
    link.click()
    link.remove()
    setTimeout(() => URL.revokeObjectURL(url), 10_000)
  })
}

function remove(item: Attachment) {
  return run(async () => {
    await api.request('DELETE', apiPath`/attachments/${item.id}`, { version: item.sync_version })
    await load({ silent: true })
  })
}
</script>

<template>
  <fieldset class="field attachments">
    <legend>{{ t('attachments.title') }}</legend>
    <FinanceFormFailure :failure="failure" />
    <ul v-if="data?.length" class="entity-list" role="list">
      <li v-for="item in data" :key="item.id" class="entity">
        <span class="grow"><span class="name">{{ item.file_name }}</span><span class="meta entry-meta">{{ size(item.size_bytes) }}</span></span>
        <UiButton variant="ghost" size="sm" :disabled="busy" :label="t('attachments.download', { name: item.file_name })" @press="download(item)">{{ t('attachments.get') }}</UiButton>
        <UiButton variant="ghost" size="sm" :disabled="busy || !online" :label="t('attachments.remove', { name: item.file_name })" @press="remove(item)">×</UiButton>
      </li>
    </ul>
    <p v-else class="muted">{{ t('attachments.none') }}</p>
    <input type="file" accept=".pdf,.png,.jpg,.jpeg,.webp,.gif,.html,.htm" :aria-label="t('attachments.add')" :disabled="busy || !online" @change="pick">
    <p v-if="tooLarge" class="neg" role="alert">{{ t('attachments.tooLarge') }}</p>
    <p class="muted">{{ t('attachments.hint') }}</p>
  </fieldset>
</template>
