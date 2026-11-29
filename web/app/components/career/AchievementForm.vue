<script setup lang="ts">
const props = defineProps<{ record: Achievement | null; today: string }>()
const emit = defineEmits<{ saved: []; close: [] }>()

const { t } = useI18n()
const { show } = useToast()
const api = useApi()
const online = useOnline()
const { busy, failure, message, run, check } = useSubmit()

const newId = uuidv7()
const open = ref(true)
const current = props.record
const form = reactive({
  date: current?.happened_on ?? props.today,
  title: current?.title ?? '',
  context: current?.context ?? '',
  action: current?.action ?? '',
  result: current?.result ?? '',
  tags: (current?.tags ?? []).join(', '),
})
watch(open, (value) => {
  if (!value) emit('close')
})

function save() {
  const tags = tagList(form.tags)
  const valid = check({
    title: !form.title.trim() && 'nameRequired',
    happened_on: !form.date && 'dateRequired',
    tags: (tags.length > 20 || tags.some((item) => item.length > 40)) && 'max',
  })
  if (!valid) return

  return run(async () => {
    const body: AchievementFields = {
      happened_on: form.date, title: form.title.trim(), context: form.context.trim() || null,
      action: form.action.trim() || null, result: form.result.trim() || null, tags,
    }
    if (current) await api.request('PUT', apiPath`/achievements/${current.id}`, { body, version: current.sync_version })
    else await api.request('POST', '/achievements', { body: { id: newId, ...body } })
    show(t('tasks.saved'))
    emit('saved')
  })
}

const removing = ref(false)
function remove() {
  if (!removing.value) {
    removing.value = true
    return
  }

  return run(async () => {
    await api.request('DELETE', apiPath`/achievements/${current!.id}`, { version: current!.sync_version })
    show(t('cards.removed'), { tone: 'info' })
    emit('saved')
  })
}
</script>

<template>
  <UiModal v-model:open="open" :title="t(record ? 'career.editAchievement' : 'career.newAchievement')" :locked="busy">
    <form class="form" novalidate @submit.prevent="save">
      <FinanceFormFailure :failure="failure" />
      <UiField v-model="form.title" :label="t('career.achievement')" maxlength="160" :error="message('title')" />
      <UiField v-model="form.date" type="date" :label="t('statement.date')" :error="message('happened_on')" />
      <UiTextarea v-model="form.context" :label="t('career.context')" maxlength="2000" />
      <UiTextarea v-model="form.action" :label="t('career.action')" maxlength="2000" />
      <UiTextarea v-model="form.result" :label="t('career.result')" maxlength="2000" />
      <UiField v-model="form.tags" :label="t('career.skills')" :note="t('studies.commaSeparated')" :error="message('tags')" />
      <div class="modal-foot">
        <UiButton v-if="record" variant="danger" class="left" :disabled="busy || !online" @press="remove">{{ t(removing ? 'recurrences.deleteAgain' : 'common.delete') }}</UiButton>
        <UiButton variant="ghost" :disabled="busy" @press="open = false">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t('common.save') }}</UiButton>
      </div>
    </form>
  </UiModal>
</template>
