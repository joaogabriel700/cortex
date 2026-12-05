<script setup lang="ts">
const props = defineProps<{ record: Application | null; today: string }>()
const emit = defineEmits<{ saved: []; close: [] }>()

const { t } = useI18n()
const { show } = useToast()
const api = useApi()
const online = useOnline()
const { busy, failure, message, run, check } = useSubmit()

const newId = uuidv7()
const open = ref(true)
const current = props.record
const form = reactive(Object.fromEntries(
  (['company', 'role', 'link', 'applied_on', 'interview_on', 'interview_time', 'salary', 'contacts', 'resume_name', 'resume_link', 'notes'] as const)
    .map((key) => [key, current?.[key] ?? (key === 'applied_on' && !current ? props.today : '')]),
) as Record<Exclude<keyof ApplicationFields, 'stage'>, string>)
const stage = ref<string>(current?.stage ?? 'applied')
const more = ref((current?.more_interviews ?? []).map((item) => ({ on: item.on, time: item.time ?? '' })))
const addInterview = () => more.value.length < 10 && more.value.push({ on: '', time: '' })
const stages = computed(() => JOB_STAGES.map((value) => ({ value, label: t(`career.stages.${value}`) })))

watch(open, (value) => {
  if (!value) emit('close')
})

function save() {
  const bad = (text: string) => !!text.trim() && !isWebLink(text.trim()) && 'webLink'
  const valid = check({
    company: !form.company.trim() && 'nameRequired',
    link: bad(form.link),
    resume_link: bad(form.resume_link),
    interview_on: (!!form.interview_time || more.value.some((item) => item.on)) && !form.interview_on && 'dateRequired',
  })
  if (!valid) return

  return run(async () => {
    const value = (key: keyof typeof form) => form[key].trim() || null
    const body = applicationBody({
      company: form.company.trim(), stage: stage.value as JobStage, role: value('role'), link: value('link'),
      applied_on: value('applied_on'), interview_on: value('interview_on'), interview_time: value('interview_time')?.slice(0, 5) ?? null,
      salary: value('salary'), contacts: value('contacts'), resume_name: value('resume_name'), resume_link: value('resume_link'), notes: value('notes'),
      more_interviews: more.value.filter((item) => item.on).map((item) => ({ on: item.on, time: item.time.slice(0, 5) || null })),
    })
    if (current) await api.request('PUT', apiPath`/job-applications/${current.id}`, { body, version: current.sync_version })
    else await api.request('POST', '/job-applications', { body: { id: newId, ...body } })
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
    await api.request('DELETE', apiPath`/job-applications/${current!.id}`, { version: current!.sync_version })
    show(t('cards.removed'), { tone: 'info' })
    emit('saved')
  })
}
</script>

<template>
  <UiModal v-model:open="open" :title="t(record ? 'career.editJob' : 'career.newJob')" :locked="busy">
    <form class="form" novalidate @submit.prevent="save">
      <FinanceFormFailure :failure="failure" />
      <div class="two">
        <UiField v-model="form.company" :label="t('career.company')" maxlength="160" :error="message('company')" />
        <UiField v-model="form.role" :label="t('career.role')" :note="t('common.optional')" maxlength="160" />
      </div>
      <UiSelect v-model="stage" :label="t('studies.stage')" :options="stages" />
      <UiField v-model="form.link" :label="t('career.jobLink')" type="url" maxlength="500" :error="message('link')" />
      <UiField v-model="form.applied_on" type="date" :label="t('career.appliedOn')" />
      <div class="two">
        <UiField v-model="form.interview_on" type="date" :label="t('career.interviewOn')" :error="message('interview_on')" />
        <UiField v-model="form.interview_time" type="time" :label="t('career.interviewTime')" />
      </div>
      <div v-for="(item, index) in more" :key="index" class="two more-interview">
        <UiField v-model="item.on" type="date" :label="t('career.nextInterview', { n: index + 2 })" />
        <div class="row-wrap">
          <UiField v-model="item.time" type="time" :label="t('career.interviewTime')" />
          <UiButton variant="ghost" size="sm" :label="t('career.removeInterview', { n: index + 2 })" @press="more.splice(index, 1)">×</UiButton>
        </div>
      </div>
      <UiButton v-if="more.length < 10" variant="ghost" size="sm" @press="addInterview">{{ t('career.addInterview') }}</UiButton>
      <UiField v-model="form.salary" :label="t('career.salary')" maxlength="80" />
      <UiTextarea v-model="form.contacts" :label="t('career.contacts')" maxlength="1000" />
      <div class="two">
        <UiField v-model="form.resume_name" :label="t('career.resumeName')" :hint="t('career.resumeHint')" maxlength="160" />
        <UiField v-model="form.resume_link" :label="t('career.resumeLink')" type="url" maxlength="500" :error="message('resume_link')" />
      </div>
      <UiTextarea v-model="form.notes" :label="t('statement.notes')" maxlength="5000" />
      <AppAttachments v-if="record" :application-id="record.id" />
      <div class="modal-foot">
        <UiButton v-if="record" variant="danger" class="left" :disabled="busy || !online" @press="remove">{{ t(removing ? 'recurrences.deleteAgain' : 'common.delete') }}</UiButton>
        <UiButton variant="ghost" :disabled="busy" @press="open = false">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t('common.save') }}</UiButton>
      </div>
    </form>
  </UiModal>
</template>
