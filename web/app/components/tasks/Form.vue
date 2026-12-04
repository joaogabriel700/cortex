<script setup lang="ts">
const props = defineProps<{
  record: Task | null
  date: string
  today: string
  /** Where the new task was asked for: a slot of the calendar. */
  start?: { time: string | null; minutes: number | null } | null
}>()
const emit = defineEmits<{ saved: []; close: [] }>()

const { t, locale } = useI18n()
const { show } = useToast()
const api = useApi()
const online = useOnline()
const { busy, failure, message, run, check } = useSubmit()

const newId = uuidv7()
const open = ref(true)
const current = props.record
const form = reactive({
  kind: (current?.kind ?? 'once') as 'once' | 'routine',
  title: current?.title ?? '',
  area: current?.area ?? '',
  due: current ? (current.due_on ?? '') : props.date,
  time: current?.start_time ?? props.start?.time ?? '',
  minutes: String(current?.duration_minutes ?? props.start?.minutes ?? ''),
  frequency: (current?.frequency ?? 'daily') as string,
  days: maskDays(current?.weekdays ?? null),
  times: String(current?.times_per_week ?? 3),
  start: current?.start_on ?? props.today,
  end: current?.ended_on ?? '',
  priority: String(current?.priority ?? ''),
  steps: (current?.checklist ?? []).map((step) => ({ ...step })),
  step: '',
})
const priorities = computed(() => [{ value: '', label: t('tasks.noPriority') }, ...['1', '2', '3'].map((value) => ({ value, label: t(`tasks.priority.${value}`) }))])
function addStep() {
  const title = form.step.trim()
  if (!title || form.steps.length >= 20) return
  form.steps.push({ title, done: false })
  form.step = ''
}
const kinds = computed(() => (['once', 'routine'] as const).map((value) => ({ value, label: t(`tasks.kinds.${value}`) })))
const frequencies = computed(() => FREQUENCIES_OF_ROUTINE.map((value) => ({ value, label: t(`tasks.frequency.${value}`) })))
// Monday first; 2024-01-01 was a Monday.
const weekdays = computed(() => [0, 1, 2, 3, 4, 5, 6].map((index) => new Intl.DateTimeFormat(locale.value, { weekday: 'short', timeZone: 'UTC' }).format(new Date(Date.UTC(2024, 0, 1 + index)))))
const areas = computed(() => AREA_KEYS.map((key) => t(`tasks.areas.${key}`)))
const toggle = (index: number) => (form.days = form.days.includes(index) ? form.days.filter((item) => item !== index) : [...form.days, index])

watch(open, (value) => {
  if (!value) emit('close')
})

function save() {
  const once = form.kind === 'once'
  const valid = check({
    title: !form.title.trim() && 'nameRequired',
    due_on: once && !!form.time && !form.due && 'dateRequired',
    duration_minutes: !!form.time && !!form.minutes.trim() && !(/^\d{1,4}$/.test(form.minutes.trim()) && Number(form.minutes) >= 5 && Number(form.minutes) <= 1440) && 'out_of_range',
    start_on: !once && !form.start && 'dateRequired',
    weekdays: !once && form.frequency === 'days' && !form.days.length && 'required',
    times_per_week: !once && form.frequency === 'weekly_count' && !/^[1-7]$/.test(form.times.trim()) && 'out_of_range',
    ended_on: !once && !!form.end && form.end < form.start && 'out_of_range',
  })
  if (!valid) return

  return run(async () => {
    const body: TaskFields = {
      ...emptyTask,
      title: form.title.trim(),
      area: form.area.trim() || null,
      kind: form.kind,
      start_time: form.time.slice(0, 5) || null,
      duration_minutes: form.time && form.minutes.trim() ? Number(form.minutes) : null,
      priority: form.priority ? (Number(form.priority) as 1 | 2 | 3) : null,
      checklist: form.steps.filter((step) => step.title.trim()).map((step) => ({ title: step.title.trim().slice(0, 200), done: step.done })),
      board_stage: once && form.due ? (current?.board_stage ?? null) : null,
      ...(once
        ? { due_on: form.due || null, completed_on: current?.completed_on ?? null, discarded_at: current?.discarded_at ?? null }
        : {
            frequency: form.frequency as RoutineFrequency,
            weekdays: form.frequency === 'days' ? weekdayMask(form.days) : null,
            times_per_week: form.frequency === 'weekly_count' ? Number(form.times) : null,
            start_on: form.start,
            ended_on: form.end || null,
          }),
    }
    if (current) await api.request('PUT', apiPath`/tasks/${current.id}`, { body, version: current.sync_version })
    else await api.request('POST', '/tasks', { body: { id: newId, ...body } })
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
    await api.request('DELETE', apiPath`/tasks/${current!.id}`, { version: current!.sync_version })
    show(t('cards.removed'), { tone: 'info' })
    emit('saved')
  })
}
</script>

<template>
  <UiModal v-model:open="open" :title="t(record ? 'tasks.edit' : 'tasks.new')" :locked="busy">
    <form class="form" novalidate @submit.prevent="save">
      <FinanceFormFailure :failure="failure" />
      <UiSegmented v-if="!record" v-model="form.kind" class="start" :label="t('statement.type')" :options="kinds" />
      <UiField v-model="form.title" :label="t('tasks.title')" maxlength="200" :error="message('title')" />
      <UiField v-model="form.area" :label="t('tasks.area')" :note="t('common.optional')" maxlength="40" list="task-areas" />
      <datalist id="task-areas"><option v-for="area in areas" :key="area" :value="area" /></datalist>
      <UiField v-if="form.kind === 'once'" v-model="form.due" type="date" :label="t('statement.date')" :hint="t('tasks.noDateHint')" :error="message('due_on')" />
      <template v-else>
        <UiSelect v-model="form.frequency" :label="t('recurrences.repeats')" :options="frequencies" />
        <div v-if="form.frequency === 'days'" class="field">
          <span>{{ t('tasks.whichDays') }}</span>
          <div class="row-wrap" role="group" :aria-label="t('tasks.whichDays')">
            <button v-for="(name, index) in weekdays" :key="index" type="button" class="chip pick" :aria-pressed="form.days.includes(index)" @click="toggle(index)">{{ name }}</button>
          </div>
          <span v-if="message('weekdays')" class="err">{{ message('weekdays') }}</span>
        </div>
        <UiField v-if="form.frequency === 'weekly_count'" v-model="form.times" :label="t('tasks.timesPerWeek')" inputmode="numeric" maxlength="1" :error="message('times_per_week')" />
        <div class="two">
          <UiField v-model="form.start" type="date" :label="t('recurrences.start')" :error="message('start_on')" />
          <UiField v-model="form.end" type="date" :label="t('recurrences.end')" :note="t('common.optional')" :error="message('ended_on')" />
        </div>
      </template>
      <div class="two">
        <UiField v-model="form.time" type="time" :label="t('tasks.startTime')" :note="t('common.optional')" :error="message('start_time')" />
        <UiField v-model="form.minutes" :label="t('tasks.duration')" :note="t('common.optional')" inputmode="numeric" maxlength="4" :disabled="!form.time" :error="message('duration_minutes')" />
      </div>
      <UiSelect v-model="form.priority" :label="t('tasks.priorityLabel')" :options="priorities" />
      <fieldset class="field steps">
        <legend>{{ t('tasks.steps') }}</legend>
        <div v-for="(step, index) in form.steps" :key="index" class="row-wrap step">
          <input v-model="step.done" type="checkbox" :aria-label="t('tasks.stepDone', { title: step.title })">
          <input v-model="step.title" class="grow" maxlength="200" :aria-label="t('tasks.stepTitle', { n: index + 1 })">
          <UiButton variant="ghost" size="sm" :label="t('common.delete')" @press="form.steps.splice(index, 1)">×</UiButton>
        </div>
        <input v-if="form.steps.length < 20" v-model="form.step" maxlength="200" :aria-label="t('tasks.addStep')" :placeholder="t('tasks.addStep')" @keydown.enter.prevent="addStep" @blur="addStep">
      </fieldset>
      <div class="modal-foot">
        <UiButton v-if="record" variant="danger" class="left" :disabled="busy || !online" @press="remove">{{ t(removing ? 'recurrences.deleteAgain' : 'common.delete') }}</UiButton>
        <UiButton variant="ghost" :disabled="busy" @press="open = false">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t('common.save') }}</UiButton>
      </div>
    </form>
  </UiModal>
</template>

<style scoped>
.steps { border: 0; padding: 0; margin: 0; display: grid; gap: 6px; }
.step { align-items: center; gap: 8px; }
.step .grow { flex: 1; min-width: 0; }
</style>
