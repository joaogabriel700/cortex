<script setup lang="ts">
import { Briefcase, CalendarPlus, ChevronLeft, ChevronRight, Repeat } from '@lucide/vue'

interface Entry {
  key: string
  kind: 'task' | 'routine' | 'interview'
  date: string
  title: string
  time: string | null
  minutes: number
  done: boolean
  task?: Task
}

const view = defineModel<CalendarView>('view', { required: true })
const date = defineModel<string>('date', { required: true })
const props = defineProps<{ data: CalendarData | null; narrow: boolean; busy: string }>()
const emit = defineEmits<{
  change: [task: Task, changes: Partial<TaskFields>, undo: boolean]
  mark: [task: Task, date: string, done: boolean]
  create: [date: string, time: string | null, minutes: number | null]
  edit: [task: Task]
}>()

const { t, locale } = useI18n()
const online = useOnline()

const HOUR = 56
const px = (minutes: number) => (minutes / 60) * HOUR
const today = computed(() => props.data?.today ?? date.value)
const days = computed(() => viewDays(view.value, date.value, props.narrow))

// ---------------------------------------------------------------- layers and entries
const layers = reactive({ task: true, routine: true, interview: true })
const entries = computed(() => {
  const data = props.data
  const map = new Map<string, Entry[]>(days.value.map((day) => [day, []]))
  if (!data) return map
  const push = (entry: Entry) => layers[entry.kind] && map.get(entry.date)?.push(entry)
  for (const task of data.tasks) {
    push({ key: task.id, kind: 'task', date: task.due_on!, title: task.title, time: task.start_time, minutes: task.duration_minutes ?? DEFAULT_MINUTES, done: !!task.completed_on, task })
  }
  for (const routine of data.routines) {
    for (const day of days.value) {
      // An answer saved before has no `days`: the current rule is used.
      if (routine.days ? routine.days.includes(day) : routineOn(routine, day)) push({ key: `${routine.id}|${day}`, kind: 'routine', date: day, title: routine.title, time: routine.start_time, minutes: routine.duration_minutes ?? DEFAULT_MINUTES, done: routine.done_dates.includes(day), task: routine })
    }
  }
  for (const item of data.interviews) {
    push({ key: `${item.id}|${item.interview_on}|${item.interview_time}`, kind: 'interview', date: item.interview_on, title: t('career.interviewWith', { company: item.company }), time: item.interview_time, minutes: 60, done: false })
  }
  for (const list of map.values()) list.sort((a, b) => (a.time ?? '').localeCompare(b.time ?? '') || a.title.localeCompare(b.title))

  return map
})
const allDay = (day: string) => (entries.value.get(day) ?? []).filter((entry) => !entry.time)
const timed = (day: string) =>
  placeEvents((entries.value.get(day) ?? []).filter((entry) => entry.time).map((entry) => ({ item: entry, start: toMinutes(entry.time!), minutes: entry.minutes })))

const at = (day: string) => new Date(`${day}T12:00:00Z`)
const format = (day: string, options: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat(locale.value, { timeZone: 'UTC', ...options }).format(at(day))
const period = computed(() => {
  if (view.value === 'month') return format(date.value, { month: 'long', year: 'numeric' })
  if (view.value === 'day') return format(date.value, { weekday: 'long', day: 'numeric', month: 'long' })
  return `${format(days.value[0]!, { day: 'numeric', month: 'short' })} – ${format(days.value.at(-1)!, { day: 'numeric', month: 'short', year: 'numeric' })}`
})
const viewOptions = computed(() => CALENDAR_VIEWS.map((value) => ({ value, label: t(value === 'week' && props.narrow ? 'tasks.views.threeDays' : `tasks.views.${value}`) })))
const label = (entry: Entry) => [entry.title, entry.time, entry.done ? t('tasks.doneWord') : ''].filter(Boolean).join(', ')

// ---------------------------------------------------------------- the hour grid
const scroller = useTemplateRef<HTMLDivElement>('scroller')
// The grid opens at 06:45.
watch([view, scroller], () => nextTick(() => scroller.value && (scroller.value.scrollTop = px(6 * 60 + 45))), { immediate: true })

const now = ref(new Date())
let clock: ReturnType<typeof setInterval>
onMounted(() => (clock = setInterval(() => (now.value = new Date()), 60_000)))
onBeforeUnmount(() => clearInterval(clock))
const nowMinutes = computed(() => now.value.getHours() * 60 + now.value.getMinutes())

const editable = (entry: Entry) => entry.kind === 'task' && !entry.done && online.value && props.busy !== entry.task!.id

/** Moves and resizes: the same change whether by pointer, keyboard or the buttons. */
function reschedule(task: Task, day: string, start: number, minutes: number) {
  const changes = movedTime(task, day, start, minutes)
  if (changes) emit('change', task, changes, true)
}

// Pointer: mouse and pen drag the event or its bottom edge. Touch keeps scrolling and uses the buttons.
const drag = ref<{ key: string; mode: 'move' | 'resize'; x: number; y: number; dx: number; dy: number; moved: boolean } | null>(null)
function press(event: PointerEvent, entry: Entry, mode: 'move' | 'resize') {
  if (!editable(entry) || event.button !== 0 || event.pointerType === 'touch') return
  ;(event.currentTarget as HTMLElement).setPointerCapture(event.pointerId)
  drag.value = { key: entry.key, mode, x: event.clientX, y: event.clientY, dx: 0, dy: 0, moved: false }
}
function drift(event: PointerEvent) {
  const current = drag.value
  if (!current) return
  current.dx = event.clientX - current.x
  current.dy = event.clientY - current.y
  current.moved ||= Math.abs(current.dx) + Math.abs(current.dy) > 4
}
let suppressClick = false
function release(event: PointerEvent, entry: Entry, start: number) {
  const current = drag.value
  drag.value = null
  if (!current?.moved) return
  suppressClick = true
  setTimeout(() => (suppressClick = false))
  const delta = snap(Math.abs((current.dy / HOUR) * 60)) * Math.sign(current.dy)
  if (current.mode === 'resize') return reschedule(entry.task!, entry.date, start, entry.minutes + delta)
  const column = (event.currentTarget as HTMLElement).closest('.tg-day') as HTMLElement
  const over = Math.round(current.dx / column.offsetWidth)
  const index = Math.min(days.value.length - 1, Math.max(0, days.value.indexOf(entry.date) + over))
  reschedule(entry.task!, days.value[index]!, start + delta, entry.minutes)
}
function style(entry: Entry, start: number, end: number, lane: number, lanes: number) {
  const current = drag.value?.key === entry.key ? drag.value : null
  const height = px(end - start) + (current?.mode === 'resize' ? current.dy : 0)

  return {
    top: `${px(start)}px`, height: `${Math.max(18, height)}px`, left: `${(lane / lanes) * 100}%`, width: `${100 / lanes}%`,
    transform: current?.mode === 'move' ? `translate(${current.dx}px, ${current.dy}px)` : undefined,
  }
}

function keys(event: KeyboardEvent, entry: Entry, start: number) {
  if (!editable(entry) || !event.key.startsWith('Arrow')) return
  event.preventDefault()
  const by = event.key === 'ArrowUp' || event.key === 'ArrowLeft' ? -1 : 1
  if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') reschedule(entry.task!, addDays(entry.date, by), start, entry.minutes)
  else if (event.shiftKey) reschedule(entry.task!, entry.date, start, entry.minutes + by * SNAP)
  else reschedule(entry.task!, entry.date, start + by * SNAP, entry.minutes)
}

// A press on an empty slot creates; dragging on it sets the duration.
let creating: { day: string; start: number } | null = null
const minuteAt = (event: PointerEvent | DragEvent) => ((event.clientY - (event.currentTarget as HTMLElement).getBoundingClientRect().top) / HOUR) * 60
function slotDown(event: PointerEvent, day: string) {
  if (event.target === event.currentTarget && event.button === 0 && online.value) creating = { day, start: Math.floor(minuteAt(event) / SNAP) * SNAP }
}
function slotUp(event: PointerEvent, day: string) {
  const from = creating
  creating = null
  if (!from || from.day !== day || event.target !== event.currentTarget) return
  const length = snap(minuteAt(event)) - from.start
  emit('create', day, toTime(from.start), length > SNAP ? length : DEFAULT_MINUTES)
}

// ---------------------------------------------------------------- to schedule
const pulled = ref('')
function schedule(task: Task, day: string, start: number) {
  emit('change', task, { due_on: day, start_time: toTime(snap(start)), duration_minutes: task.duration_minutes ?? DEFAULT_MINUTES }, true)
}
function dropOn(event: DragEvent, day: string) {
  const task = props.data?.unscheduled.find((item) => item.id === pulled.value)
  pulled.value = ''
  if (task) schedule(task, day, Math.floor(minuteAt(event) / SNAP) * SNAP)
}
function scheduleNext(task: Task) {
  const day = today.value
  const busyToday = (props.data?.tasks ?? []).filter((item) => item.due_on === day && item.start_time)
    .map((item) => ({ start: toMinutes(item.start_time!), end: toMinutes(item.start_time!) + (item.duration_minutes ?? DEFAULT_MINUTES) }))
  schedule(task, day, nextFree(busyToday, nowMinutes.value, task.duration_minutes ?? DEFAULT_MINUTES))
}

// ---------------------------------------------------------------- the card of an event
const openKey = ref('')
const selected = computed(() => [...entries.value.values()].flat().find((entry) => entry.key === openKey.value) ?? null)
function show(entry: Entry) {
  if (!suppressClick) openKey.value = entry.key
}
function adjust(minutes: number, day = 0, duration = 0) {
  const entry = selected.value!
  reschedule(entry.task!, addDays(entry.date, day), toMinutes(entry.time!) + minutes, entry.minutes + duration)
}
function edit() {
  const task = selected.value!.task!
  openKey.value = ''
  emit('edit', task)
}
const monthItems = (day: string) => (entries.value.get(day) ?? []).filter((entry) => entry.kind !== 'routine')
function openDay(day: string) {
  date.value = day
  view.value = 'day'
}
</script>

<template>
  <div class="cal">
    <div class="cal-bar">
      <UiButton size="sm" @press="date = today">{{ t('tasks.calendarToday') }}</UiButton>
      <UiButton variant="ghost" size="sm" icon-only :label="t('tasks.previousPeriod')" @press="date = shift(view, date, -1, narrow)"><ChevronLeft aria-hidden="true" /></UiButton>
      <UiButton variant="ghost" size="sm" icon-only :label="t('tasks.nextPeriod')" @press="date = shift(view, date, 1, narrow)"><ChevronRight aria-hidden="true" /></UiButton>
      <h2 class="t-h3 cal-period" aria-live="polite">{{ period }}</h2>
      <span class="spacer" />
      <UiSegmented v-model="view" :label="t('tasks.scale')" :options="viewOptions" />
    </div>
    <div class="row-wrap" role="group" :aria-label="t('tasks.layers')">
      <button v-for="key in (['task', 'routine', 'interview'] as const)" :key="key" type="button" class="chip pick" :aria-pressed="layers[key]" @click="layers[key] = !layers[key]">{{ t(`tasks.layer.${key}`) }}</button>
    </div>

    <div v-if="view === 'month'" class="card mo">
      <div class="mo-grid">
        <span v-for="day in days.slice(0, 7)" :key="day" class="mo-head">{{ format(day, { weekday: 'short' }) }}</span>
        <button v-for="day in days" :key="day" type="button" class="mo-day" :class="[day.slice(0, 7) !== date.slice(0, 7) && 'outside', day === today && 'today']"
          :aria-label="t('tasks.openDay', { date: format(day, { day: 'numeric', month: 'long' }), count: monthItems(day).length })" @click="openDay(day)">
          <b>{{ Number(day.slice(8)) }}</b>
          <span v-for="entry in monthItems(day).slice(0, 3)" :key="entry.key" class="mo-item hide-m" :class="[entry.kind, entry.done && 'done']">{{ [entry.time, entry.title].filter(Boolean).join(' ') }}</span>
          <small v-if="monthItems(day).length > 3" class="hide-m">{{ t('tasks.more', { count: monthItems(day).length - 3 }) }}</small>
          <i v-if="monthItems(day).length" class="mo-dot show-m" aria-hidden="true" />
        </button>
      </div>
    </div>

    <div v-else class="card tg-card">
      <div class="tg-row tg-heads" :style="{ '--days': days.length }">
        <span />
        <button v-for="day in days" :key="day" type="button" class="tg-head" :class="day === today && 'today'" @click="openDay(day)">{{ format(day, { weekday: 'short' }) }} <b>{{ Number(day.slice(8)) }}</b></button>
      </div>
      <div class="tg-row tg-allday" :style="{ '--days': days.length }">
        <span>{{ t('tasks.allDay') }}</span>
        <div v-for="day in days" :key="day">
          <button v-for="entry in allDay(day)" :key="entry.key" type="button" class="mo-item" :class="[entry.kind, entry.done && 'done']" :aria-label="label(entry)" @click="show(entry)">{{ entry.title }}</button>
        </div>
      </div>
      <div ref="scroller" class="tg-scroll">
        <div class="tg-row tg" :style="{ '--days': days.length, height: `${HOUR * 24}px` }">
          <div class="tg-hours" aria-hidden="true"><span v-for="hour in 24" :key="hour" :style="{ top: `${px((hour - 1) * 60)}px` }">{{ toTime((hour - 1) * 60) }}</span></div>
          <div v-for="day in days" :key="day" class="tg-day" :class="day === today && 'today'" @pointerdown="slotDown($event, day)" @pointerup="slotUp($event, day)" @dragover.prevent @drop.prevent="dropOn($event, day)">
            <div v-if="day === today" class="tg-now" :style="{ top: `${px(nowMinutes)}px` }" aria-hidden="true" />
            <div v-for="placed in timed(day)" :key="placed.item.key" class="ev" :class="[placed.item.kind, placed.item.done && 'done', placed.end - placed.start <= 30 && 'short', drag?.key === placed.item.key && 'dragging']"
              :style="style(placed.item, placed.start, placed.end, placed.lane, placed.lanes)" role="button" tabindex="0" :aria-label="label(placed.item)" :data-title="placed.item.title"
              @pointerdown.stop="press($event, placed.item, 'move')" @pointermove="drift" @pointerup.stop="release($event, placed.item, placed.start)" @pointercancel="drag = null"
              @click="show(placed.item)" @keydown.enter.prevent="show(placed.item)" @keydown="keys($event, placed.item, placed.start)">
              <span class="ev-body">
                <Repeat v-if="placed.item.kind === 'routine'" :size="11" aria-hidden="true" /><Briefcase v-else-if="placed.item.kind === 'interview'" :size="11" aria-hidden="true" />
                <b>{{ placed.item.title }}</b>
                <small>{{ placed.item.time }}</small>
              </span>
              <span v-if="editable(placed.item)" class="ev-resize" aria-hidden="true" @pointerdown.stop="press($event, placed.item, 'resize')" @pointermove.stop="drift" @pointerup.stop="release($event, placed.item, placed.start)" />
            </div>
          </div>
        </div>
      </div>
    </div>

    <section class="card unsched" :aria-label="t('tasks.toSchedule')">
      <h2 class="t-h3">{{ t('tasks.toSchedule') }}</h2>
      <p v-if="!data?.unscheduled.length" class="muted">{{ t('tasks.nothingToSchedule') }}</p>
      <ul v-else class="entity-list" role="list">
        <li v-for="task in data.unscheduled" :key="task.id" class="entity" :draggable="online" @dragstart="pulled = task.id" @dragend="pulled = ''">
          <div class="grow"><div class="name">{{ task.title }}</div><div v-if="task.area" class="meta">{{ task.area }}</div></div>
          <UiButton variant="ghost" size="sm" :disabled="!online || busy === task.id" :label="t('tasks.scheduleName', { title: task.title })" @press="scheduleNext(task)"><CalendarPlus aria-hidden="true" />{{ t('tasks.schedule') }}</UiButton>
        </li>
      </ul>
    </section>

    <UiModal v-if="selected" :key="selected.key" :open="true" :title="selected.title" @update:open="openKey = ''">
      <p class="muted">{{ [format(selected.date, { weekday: 'long', day: 'numeric', month: 'long' }), selected.time, t(`tasks.layer.${selected.kind}`), selected.task?.area].filter(Boolean).join(' · ') }}</p>
      <p v-if="selected.task && 'deleted_at' in selected.task && selected.task.deleted_at" class="muted">{{ t('tasks.deletedRoutine') }}</p>
      <template v-else-if="selected.task">
        <p v-if="selected.kind === 'routine'" class="muted">{{ t('tasks.routineHint') }}</p>
        <div class="row-wrap">
          <UiButton size="sm" variant="primary" :disabled="selected.date > today || busy === selected.task.id" @press="emit('mark', selected.task, selected.date, !selected.done)">{{ t(selected.done ? 'tasks.reopen' : 'tasks.complete') }}</UiButton>
          <UiButton size="sm" @press="edit">{{ t('tasks.edit') }}</UiButton>
        </div>
        <div v-if="selected.kind === 'task' && selected.time && !selected.done" class="row-wrap" role="group" :aria-label="t('tasks.adjust')">
          <UiButton size="sm" variant="ghost" :disabled="!online" @press="adjust(-SNAP)">−15 min</UiButton>
          <UiButton size="sm" variant="ghost" :disabled="!online" @press="adjust(SNAP)">+15 min</UiButton>
          <UiButton size="sm" variant="ghost" :disabled="!online" @press="adjust(0, -1)">{{ t('tasks.dayBefore') }}</UiButton>
          <UiButton size="sm" variant="ghost" :disabled="!online" @press="adjust(0, 1)">{{ t('tasks.dayAfter') }}</UiButton>
          <UiButton size="sm" variant="ghost" :disabled="!online" @press="adjust(0, 0, -SNAP)">{{ t('tasks.shorter') }}</UiButton>
          <UiButton size="sm" variant="ghost" :disabled="!online" @press="adjust(0, 0, SNAP)">{{ t('tasks.longer') }}</UiButton>
        </div>
      </template>
      <NuxtLink v-else to="/carreira">{{ t('nav.career') }}</NuxtLink>
    </UiModal>
  </div>
</template>
