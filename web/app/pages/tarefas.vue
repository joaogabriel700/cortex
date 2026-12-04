<script setup lang="ts">
import { ChevronLeft, ChevronRight, Pencil, Plus } from '@lucide/vue'

const { t, locale } = useI18n()
const api = useApi()
const online = useOnline()
const { status: session, user } = useSessionState()

useHead({ title: () => t('nav.tasks') })

const today = computed(() => todayIn(user.value?.timezone))
const date = ref(today.value)

// ---------------------------------------------------------------- list, board or calendar (#quadro, #calendario-semana)
const SCALES: Record<CalendarView, string> = { day: 'dia', week: 'semana', month: 'mes' }
const route = useRoute()
const hash = route.hash.slice(1)
const tab = ref<'list' | 'board' | 'calendar'>(hash === 'quadro' ? 'board' : hash.startsWith('calendario') ? 'calendar' : 'list')
const scale = ref<CalendarView>(CALENDAR_VIEWS.find((value) => hash === `calendario-${SCALES[value]}`) ?? 'week')
const narrow = ref(false)
onMounted(() => {
  const media = window.matchMedia('(max-width: 760px)')
  const update = () => (narrow.value = media.matches)
  media.addEventListener('change', update)
  onBeforeUnmount(() => media.removeEventListener('change', update))
  update()
})
const tabs = computed(() => (['list', 'board', 'calendar'] as const).map((value) => ({ value, label: t(`tasks.tabs.${value}`) })))
watch([tab, scale], () => {
  const target = tab.value === 'board' ? '#quadro' : tab.value === 'calendar' ? `#calendario-${SCALES[scale.value]}` : ''
  window.history.replaceState(window.history.state, '', `${window.location.pathname}${target}`)
})
const { data, status, load } = useResource(async () => {
  const [day, routines] = await Promise.all([
    api.request<{ data: Day }>('GET', '/tasks/day', { query: { date: date.value } }),
    api.request<{ data: (Task & { streak: number })[] }>('GET', '/tasks/routines'),
  ])
  return { day: day.data, routines: routines.data }
})
const reload = () => Promise.all([load({ silent: true }), loadView()])
watch(date, () => load({ silent: true }))
const day = computed(() => data.value?.day)

// The board and the calendar read their own data, only while open.
const board = shallowRef<Task[]>([])
const calendar = shallowRef<CalendarData | null>(null)
const viewFailed = ref(false)
let asked = 0
async function loadView() {
  const mine = ++asked
  viewFailed.value = false
  try {
    if (tab.value === 'board') {
      const found = (await api.request<{ data: Task[] }>('GET', '/tasks')).data
      if (mine === asked) board.value = found
    } else if (tab.value === 'calendar') {
      const days = viewDays(scale.value, date.value, narrow.value)
      const found = (await api.request<{ data: CalendarData }>('GET', '/tasks/calendar', { query: { from: days[0], to: days.at(-1) } })).data
      if (mine === asked) calendar.value = found
    }
  } catch {
    if (mine === asked) viewFailed.value = true
  }
}
watch([tab, scale, date, narrow], () => void loadView())
onMounted(() => void loadView())

// ---------------------------------------------------------------- areas
const area = ref('')
const areas = computed(() => [...new Set((tab.value === 'board' ? board.value : [...(day.value?.routines ?? []), ...(day.value?.tasks ?? [])]).map((item) => item.area).filter(Boolean) as string[])].sort())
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
/** Set when the new task comes from a slot of the calendar. */
const slot = ref<{ date: string; time: string | null; minutes: number | null } | null>(null)
function open(record: Task | null = null) {
  slot.value = null
  editor.open(record)
}
function createAt(when: string, time: string | null, minutes: number | null) {
  slot.value = { date: when, time, minutes }
  editor.open()
}
useFabAction(() => open())
async function saved() {
  editor.close()
  await reload()
}

// ---------------------------------------------------------------- board and calendar writes
const { show } = useToast()

async function move(task: Task, column: Column) {
  if (column === 'done') return actions.mark(task, today.value, true).then(loadView)
  const erases = column === 'inbox' && !!task.due_on
  if (!task.completed_on) return reschedule(task, moveChanges(task, column, today.value), erases, 'tasks.movedToInbox')
  // Leaving "done": reopen first, then change the record the server has now.
  let moved: Task | null = null
  await actions.write(task.id, async () => {
    await api.request('PUT', apiPath`/tasks/${task.id}/done`, { body: { date: today.value, done: false } })
    const fresh = (await api.request<{ data: Task[] }>('GET', '/tasks', { fresh: true })).data.find((item) => item.id === task.id)
    if (fresh) moved = (await api.request<{ data: Task }>('PUT', apiPath`/tasks/${task.id}`, { body: { ...taskBody(fresh), ...moveChanges(fresh, column, today.value) }, version: fresh.sync_version })).data
  })
  if (moved && erases) offerUndo(task, moved, 'tasks.movedToInbox')
}

/** Puts back the date, time and column the record had before. */
function offerUndo(before: Task, after: Task, message: string) {
  const back: Partial<TaskFields> = {
    due_on: before.due_on, start_time: before.start_time, duration_minutes: before.duration_minutes, board_stage: before.board_stage,
  }
  show(t(message), { action: { label: t('common.undo'), run: () => void reschedule(after, back, false) } })
}

async function addCard(title: string, column: Column) {
  const id = uuidv7()
  await actions.write(id, () =>
    api.request('POST', '/tasks', {
      body: { id, ...emptyTask, title, area: area.value || null, due_on: column === 'inbox' ? null : today.value, board_stage: column === 'doing' ? 'doing' : null },
    }),
  )
}

/** Every move on the calendar can be undone from its notice. */
async function reschedule(task: Task, changes: Partial<TaskFields>, undo: boolean, message = 'tasks.scheduled') {
  let after: Task | null = null
  await actions.write(task.id, async () => {
    after = (await api.request<{ data: Task }>('PUT', apiPath`/tasks/${task.id}`, { body: { ...taskBody(task), ...changes }, version: task.sync_version })).data
  })
  if (after && undo) offerUndo(task, after, message)
}

const at = (value: string) => new Date(`${value}T12:00:00Z`)
const longDate = computed(() => new Intl.DateTimeFormat(locale.value, { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' }).format(at(date.value)))
const shortDay = (value: string) => new Intl.DateTimeFormat(locale.value, { weekday: 'short', timeZone: 'UTC' }).format(at(value))
const level = (item: { done: number; total: number }) => (item.total ? 0.12 + (0.78 * item.done) / item.total : 0)
</script>

<template>
  <div v-if="session === 'in'">
    <FinancePageHead :title="t('nav.tasks')" :text="`${longDate} · ${t('tasks.progress', progress)}`" :action="t('tasks.new')" :disabled="!online || status !== 'ready'" @create="open()" />
    <UiSegmented v-model="tab" class="start view-tabs" :label="t('tasks.viewsLabel')" :options="tabs" />

    <UiSkeleton v-if="status === 'loading'" />
    <UiLoadError v-else-if="status === 'error' || !data || !day" @retry="load()" />
    <template v-else-if="tab === 'board'">
      <div v-if="areas.length" class="row-wrap area-filter" role="group" :aria-label="t('tasks.area')">
        <button type="button" class="chip pick" :aria-pressed="!area" @click="area = ''">{{ t('tasks.allAreas') }}</button>
        <button v-for="name in areas" :key="name" type="button" class="chip pick" :aria-pressed="area === name" @click="area = name">{{ name }}</button>
      </div>
      <UiLoadError v-if="viewFailed" @retry="loadView" />
      <TasksBoard v-else :tasks="board" :today="day.today" :area="area" :busy="busy" @move="move" @add="addCard" @edit="open" />
    </template>

    <template v-else-if="tab === 'calendar'">
      <UiLoadError v-if="viewFailed" @retry="loadView" />
      <TasksCalendar v-else v-model:view="scale" v-model:date="date" :data="calendar" :narrow="narrow" :busy="busy"
        @change="reschedule" @mark="(task, when, done) => actions.mark(task, when, done)" @create="createAt" @edit="open" />
    </template>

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
        <NuxtLink v-for="item in day.interviews" :key="`${item.id}|${item.interview_on}|${item.interview_time}`" to="/carreira" class="entity bill">
          <span class="grow"><span class="name">{{ t('career.interviewWith', { company: item.company }) }}</span><span class="meta entry-meta">{{ [item.interview_time, item.role].filter(Boolean).join(' · ') }}</span></span>
        </NuxtLink>
        <TasksItems :routines="shown(day.routines)" :tasks="shown(day.tasks)" :date="date" :today="day.today" :busy="busy"
          @mark="(task, done) => actions.mark(task, date, done)" @reschedule="(task, to) => actions.change(task, { due_on: to })"
          @discard="actions.discard" @edit="(task) => open(task)" />
        <p v-if="!shown(day.routines).length && !shown(day.tasks).length" class="muted">{{ t('tasks.emptyDay') }}</p>
        <form class="add-row" @submit.prevent="add">
          <Plus :size="16" aria-hidden="true" />
          <input v-model="quick" maxlength="200" enterkeyhint="done" :aria-label="t('tasks.quickAdd')" :placeholder="t('tasks.quickAdd')" :disabled="!online">
          <UiButton v-if="quick.trim()" type="submit" size="sm" :disabled="!online">{{ t('tasks.add') }}</UiButton>
        </form>
      </div>

      <details v-if="day.discarded?.length" class="discarded">
        <summary>{{ t('tasks.discardedList', { count: day.discarded.length }) }}</summary>
        <ul class="card entity-list" role="list">
          <li v-for="item in day.discarded" :key="item.id" class="entity archived">
            <div class="grow">
              <div class="name">{{ item.title }}</div>
              <div class="meta">{{ [item.area, item.due_on ? formatDate(item.due_on, locale) : ''].filter(Boolean).join(' · ') }}</div>
            </div>
            <UiButton variant="ghost" size="sm" :disabled="!online || busy === item.id" :label="t('tasks.restoreName', { title: item.title })" @press="actions.restore(item)">{{ t('tasks.restore') }}</UiButton>
          </li>
        </ul>
      </details>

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
            <div class="acts"><UiButton variant="ghost" size="sm" icon-only :label="t('common.editName', { name: item.title })" @press="open(item)"><Pencil aria-hidden="true" /></UiButton></div>
          </li>
        </ul>
      </template>
    </template>

    <TasksForm v-if="editing && day" :key="editing.key" :record="editing.record" :date="slot?.date ?? date" :start="slot" :today="day.today" @saved="saved" @close="editor.close()" />
  </div>
</template>
