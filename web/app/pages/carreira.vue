<script setup lang="ts">
import { Copy, ExternalLink, Pencil, Plus } from '@lucide/vue'

const { t, locale } = useI18n()
const api = useApi()
const online = useOnline()
const { show } = useToast()
const { status: session, user } = useSessionState()

useHead({ title: () => t('nav.career') })

const today = computed(() => todayIn(user.value?.timezone))
const { data, status, load } = useResource(async () => {
  const [jobs, achievements] = await Promise.all([
    api.request<{ data: Application[] }>('GET', '/job-applications'),
    api.request<{ data: Achievement[] }>('GET', '/achievements'),
  ])
  return { jobs: jobs.data, achievements: achievements.data }
})
const reload = () => load({ silent: true })

const tab = ref<'jobs' | 'achievements'>('jobs')
const tabs = computed(() => (['jobs', 'achievements'] as const).map((value) => ({ value, label: t(`career.tabs.${value}`) })))
const columns = computed(() => byStage(data.value?.jobs ?? []))

const jobEditor = useEditor<Application>()
const achievementEditor = useEditor<Achievement>()
const editingJob = jobEditor.editing
const editingAchievement = achievementEditor.editing
const create = () => (tab.value === 'jobs' ? jobEditor.open() : achievementEditor.open())
useFabAction(create)
async function saved() {
  jobEditor.close()
  achievementEditor.close()
  await reload()
}

// Moving on the board is a change of stage.
const moving = ref('')
async function move(job: Application, stage: string) {
  if (moving.value) return
  moving.value = job.id
  try {
    await api.request('PUT', apiPath`/job-applications/${job.id}`, { body: { ...applicationBody(job), stage }, version: job.sync_version })
  } catch (error) {
    show(t(`errors.${describeFailure(error).key}`), { tone: 'danger' })
  }
  await reload()
  moving.value = ''
}

async function copy(item: Achievement) {
  try {
    await navigator.clipboard.writeText(achievementText(item))
    show(t('career.copied'))
  } catch {
    show(t('errors.unknown'), { tone: 'danger' })
  }
}

const interview = (job: Application) => {
  if (!job.interview_on) return ''
  const first = t('career.interviewAt', { date: formatDate(job.interview_on, locale.value), time: job.interview_time ?? '' })
  const others = job.more_interviews?.length ?? 0
  return others ? `${first} ${t('career.moreInterviews', { count: others })}` : first
}
</script>

<template>
  <div v-if="session === 'in'">
    <FinancePageHead :title="t('nav.career')" :text="t('career.subtitle')" :action="t(tab === 'jobs' ? 'career.newJob' : 'career.newAchievement')" :disabled="!online || status !== 'ready'" @create="create" />
    <UiSegmented v-model="tab" class="start" :label="t('nav.career')" :options="tabs" />

    <UiSkeleton v-if="status === 'loading'" />
    <UiLoadError v-else-if="status === 'error' || !data" @retry="load()" />
    <template v-else-if="tab === 'jobs'">
      <UiState v-if="!data.jobs.length" :title="t('career.noJobsTitle')" :text="t('career.noJobsText')">
        <UiButton variant="primary" :disabled="!online" @press="create"><Plus aria-hidden="true" />{{ t('career.newJob') }}</UiButton>
      </UiState>
      <div v-else class="board">
        <section v-for="column in columns" :key="column.stage" class="board-column" :aria-label="t(`career.stages.${column.stage}`)">
          <h2 class="t-eyebrow">{{ t(`career.stages.${column.stage}`) }} · {{ column.items.length }}</h2>
          <article v-for="job in column.items" :key="job.id" class="card job">
            <div class="name">
              <b>{{ job.company }}</b>
              <a v-if="job.link && isWebLink(job.link)" :href="job.link" target="_blank" rel="noopener noreferrer" :aria-label="t('goals.openLink', { name: job.company })"><ExternalLink :size="14" aria-hidden="true" /></a>
            </div>
            <div class="meta">{{ [job.role, interview(job), job.salary].filter(Boolean).join(' · ') }}</div>
            <div class="job-actions">
              <select class="choice" :value="job.stage" :aria-label="t('career.moveName', { name: job.company })" :disabled="!online || !!moving" @change="move(job, ($event.target as HTMLSelectElement).value)">
                <option v-for="stage in JOB_STAGES" :key="stage" :value="stage">{{ t(`career.stages.${stage}`) }}</option>
              </select>
              <UiButton variant="ghost" size="sm" icon-only :label="t('common.editName', { name: job.company })" @press="jobEditor.open(job)"><Pencil aria-hidden="true" /></UiButton>
            </div>
          </article>
        </section>
      </div>
    </template>
    <template v-else>
      <UiState v-if="!data.achievements.length" :title="t('career.noAchievementsTitle')" :text="t('career.noAchievementsText')">
        <UiButton variant="primary" :disabled="!online" @press="create"><Plus aria-hidden="true" />{{ t('career.newAchievement') }}</UiButton>
      </UiState>
      <ul v-else class="card entity-list study-list" role="list">
        <li v-for="item in data.achievements" :key="item.id" class="entity">
          <div class="grow">
            <div class="name">{{ item.title }}</div>
            <div class="meta">{{ [formatDate(item.happened_on, locale), item.tags.join(', ')].filter(Boolean).join(' · ') }}</div>
            <p v-if="item.result" class="pre muted">{{ item.result }}</p>
          </div>
          <div class="acts">
            <UiButton variant="ghost" size="sm" icon-only :label="t('career.copyName', { name: item.title })" @press="copy(item)"><Copy aria-hidden="true" /></UiButton>
            <UiButton variant="ghost" size="sm" icon-only :label="t('common.editName', { name: item.title })" @press="achievementEditor.open(item)"><Pencil aria-hidden="true" /></UiButton>
          </div>
        </li>
      </ul>
    </template>

    <CareerApplicationForm v-if="editingJob" :key="editingJob.key" :record="editingJob.record" :today="today" @saved="saved" @close="jobEditor.close()" />
    <CareerAchievementForm v-if="editingAchievement" :key="editingAchievement.key" :record="editingAchievement.record" :today="today" @saved="saved" @close="achievementEditor.close()" />
  </div>
</template>
