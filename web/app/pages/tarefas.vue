<script setup lang="ts">
import { ChevronLeft, ChevronRight, Pencil, Plus } from '@lucide/vue'

const { t, locale } = useI18n()
const api = useApi()
const online = useOnline()
const { status: session, user } = useSessionState()

useHead({ title: () => t('nav.tasks') })

const today = computed(() => todayIn(user.value?.timezone))
const date = ref(today.value)
const { data, status, load } = useResource(async () => {
  const [day, routines] = await Promise.all([
    api.request<{ data: Day }>('GET', '/tasks/day', { query: { date: date.value } }),
    api.request<{ data: (Task & { streak: number })[] }>('GET', '/tasks/routines'),
  ])
  return { day: day.data, routines: routines.data }
})
const reload = () => load({ silent: true })
watch(date, () => load({ silent: true }))
const day = computed(() => data.value?.day)

// ---------------------------------------------------------------- areas
const area = ref('')
const areas = computed(() => [...new Set([...(day.value?.routines ?? []), ...(day.value?.tasks ?? [])].map((item) => item.area).filter(Boolean) as string[])].sort())
const shown = <T extends { area: string | null }>(items: readonly T[] = []) => items.filter((item) => !area.value || item.area === area.value)
const progress = computed(() => dayProgress(day.value ?? { routines: [], tasks: [] }))

const actions = useTaskActions(reload)
const { busy } = actions

// ---------------------------------------------------------------- quick add: a one time task on this day
const quick = ref('')
let quickId = uuidv7()
async function add() {
  const title = quick.value.trim()
  if (!title || !online.value) return
  await actions.write(quickId, async () => {
    await api.request('POST', '/tasks', { body: { id: quickId, ...emptyTask, title, area: area.value || null, due_on: date.value } })
    quick.value = ''
    quickId = uuidv7()
  })
}

const editor = useEditor<Task>()
const { editing } = editor
useFabAction(() => editor.open())
async function saved() {
  editor.close()
  await reload()
}

const at = (value: string) => new Date(`${value}T12:00:00Z`)
const longDate = computed(() => new Intl.DateTimeFormat(locale.value, { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' }).format(at(date.value)))
const shortDay = (value: string) => new Intl.DateTimeFormat(locale.value, { weekday: 'short', timeZone: 'UTC' }).format(at(value))
const level = (item: { done: number; total: number }) => (item.total ? 0.12 + (0.78 * item.done) / item.total : 0)
</script>

<template>
  <div v-if="session === 'in'">
    <FinancePageHead :title="t('nav.tasks')" :text="`${longDate} · ${t('tasks.progress', progress)}`" :action="t('tasks.new')" :disabled="!online || status !== 'ready'" @create="editor.open()" />

    <UiSkeleton v-if="status === 'loading'" />
    <UiLoadError v-else-if="status === 'error' || !data || !day" @retry="load()" />
    <template v-else>
      <div class="card week-card">
        <UiButton variant="ghost" size="sm" icon-only :label="t('tasks.previousWeek')" @press="date = addDays(date, -7)"><ChevronLeft aria-hidden="true" /></UiButton>
        <div class="week" role="group" :aria-label="t('tasks.weekDays')">
          <button v-for="item in day.week" :key="item.date" type="button" :aria-pressed="item.date === date" :class="item.date === day.today && 'today'" @click="date = item.date">
            <span>{{ shortDay(item.date) }}</span><b>{{ Number(item.date.slice(8)) }}</b><small>{{ item.total ? `${item.done}/${item.total}` : '–' }}</small>
          </button>
        </div>
        <UiButton variant="ghost" size="sm" icon-only :label="t('tasks.nextWeek')" @press="date = addDays(date, 7)"><ChevronRight aria-hidden="true" /></UiButton>
      </div>
      <UiButton v-if="date !== day.today" variant="ghost" size="sm" @press="date = day.today">{{ t('tasks.backToToday') }}</UiButton>

      <div v-if="areas.length" class="row-wrap area-filter" role="group" :aria-label="t('tasks.area')">
        <button type="button" class="chip pick" :aria-pressed="!area" @click="area = ''">{{ t('tasks.allAreas') }}</button>
        <button v-for="name in areas" :key="name" type="button" class="chip pick" :aria-pressed="area === name" @click="area = name">{{ name }}</button>
      </div>

      <div class="card">
        <NuxtLink v-for="item in day.interviews" :key="item.id" to="/carreira" class="entity bill">
          <span class="grow"><span class="name">{{ t('career.interviewWith', { company: item.company }) }}</span><span class="meta entry-meta">{{ [item.interview_time, item.role].filter(Boolean).join(' · ') }}</span></span>
        </NuxtLink>
        <TasksItems :routines="shown(day.routines)" :tasks="shown(day.tasks)" :date="date" :today="day.today" :busy="busy"
          @mark="(task, done) => actions.mark(task, date, done)" @reschedule="(task, to) => actions.change(task, { due_on: to })"
          @discard="(task) => actions.change(task, { discarded_at: new Date().toISOString() })" @edit="(task) => editor.open(task)" />
        <p v-if="!shown(day.routines).length && !shown(day.tasks).length" class="muted">{{ t('tasks.emptyDay') }}</p>
        <form class="add-row" @submit.prevent="add">
          <Plus :size="16" aria-hidden="true" />
          <input v-model="quick" maxlength="200" enterkeyhint="done" :aria-label="t('tasks.quickAdd')" :placeholder="t('tasks.quickAdd')" :disabled="!online">
          <UiButton v-if="quick.trim()" type="submit" size="sm" :disabled="!online">{{ t('tasks.add') }}</UiButton>
        </form>
      </div>

      <template v-if="data.routines.length">
        <h2 class="t-h3 section-title">{{ t('tasks.history') }}</h2>
        <div class="card">
          <div class="heat" role="img" :aria-label="t('tasks.historyLabel', { done: day.history.reduce((n, d) => n + d.done, 0), total: day.history.reduce((n, d) => n + d.total, 0) })">
            <i v-for="item in day.history" :key="item.date" :style="{ '--a': level(item) }" :title="`${formatDate(item.date, locale)}: ${item.done}/${item.total}`" />
          </div>
          <p class="muted">{{ t('tasks.historyHint') }}</p>
        </div>

        <h2 class="t-h3 section-title">{{ t('tasks.routines') }}</h2>
        <ul class="card entity-list" role="list">
          <li v-for="item in data.routines" :key="item.id" class="entity" :class="item.ended_on && item.ended_on < day.today && 'archived'">
            <div class="grow">
              <div class="name">{{ item.title }}</div>
              <div class="meta">{{ t(`tasks.frequency.${item.frequency}`) }} · {{ t(item.frequency === 'weekly_count' ? 'tasks.streakWeeks' : 'tasks.streak', { count: item.streak }, item.streak) }}</div>
            </div>
            <div class="acts"><UiButton variant="ghost" size="sm" icon-only :label="t('common.editName', { name: item.title })" @press="editor.open(item)"><Pencil aria-hidden="true" /></UiButton></div>
          </li>
        </ul>
      </template>
    </template>

    <TasksForm v-if="editing && day" :key="editing.key" :record="editing.record" :date="date" :today="day.today" @saved="saved" @close="editor.close()" />
  </div>
</template>
