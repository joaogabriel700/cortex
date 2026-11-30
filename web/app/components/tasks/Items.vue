<script setup lang="ts">
import { Check, Flame, Pencil } from '@lucide/vue'

const props = defineProps<{ routines: RoutineTask[]; tasks: OnceTask[]; date: string; today: string; busy: string; compact?: boolean }>()
const emit = defineEmits<{ mark: [task: Task, done: boolean]; reschedule: [task: Task, date: string]; discard: [task: Task]; edit: [task: Task] }>()

const { t, locale } = useI18n()
const online = useOnline()
// A mark waiting to be sent shows as done or not done.
const { pending } = useOfflineState()
const marked = <T extends { id: string; done: boolean; kind: string }>(items: T[]) =>
  items.map((item) => {
    const op = pending.value.findLast((o) => o.kind === 'task_done' && o.state === 'pending' && o.recordId === item.id && (item.kind === 'once' || o.body?.date === props.date))
    return op ? { ...item, done: op.body!.done as boolean } : item
  })
const shownRoutines = computed(() => marked(props.routines))
const shownTasks = computed(() => marked(props.tasks))
const future = computed(() => props.date > props.today)
// Which late task is choosing a new day.
const moving = ref('')
// The second press confirms.
const discarding = ref('')

function discard(task: Task) {
  if (discarding.value !== task.id) {
    discarding.value = task.id
    return
  }
  discarding.value = ''
  emit('discard', task)
}

const frequency = (item: RoutineTask) =>
  item.frequency === 'weekly_count' ? t('tasks.weekCount', { done: item.week_done, target: item.times_per_week }) : t(`tasks.frequency.${item.frequency}`)
</script>

<template>
  <ul class="entity-list" role="list">
    <li v-for="item in shownRoutines" :key="item.id" class="entity task" :class="item.done && 'done'">
      <button type="button" role="checkbox" class="check habit" :aria-checked="item.done" :aria-label="item.title" :disabled="future || !!item.deleted_at || busy === item.id" @click="emit('mark', item, !item.done)"><Check aria-hidden="true" /></button>
      <div class="grow">
        <div class="name title">{{ item.title }}</div>
        <div class="meta">
          <span v-if="item.deleted_at" class="badge badge-neutral">{{ t('tasks.deletedBadge') }}</span>
          {{ frequency(item) }}<template v-if="item.area"> · {{ item.area }}</template>
          <span v-if="item.streak" class="streak"><Flame :size="13" aria-hidden="true" />{{ t(item.frequency === 'weekly_count' ? 'tasks.streakWeeks' : 'tasks.streak', { count: item.streak }, item.streak) }}</span>
        </div>
      </div>
      <div v-if="!compact && !item.deleted_at" class="acts"><UiButton variant="ghost" size="sm" icon-only :label="t('common.editName', { name: item.title })" @press="emit('edit', item)"><Pencil aria-hidden="true" /></UiButton></div>
    </li>
    <li v-for="item in shownTasks" :key="item.id" class="entity task" :class="item.done && 'done'">
      <button type="button" role="checkbox" class="check" :aria-checked="item.done" :aria-label="item.title" :disabled="future || item.moved || busy === item.id" @click="emit('mark', item, !item.done)"><Check aria-hidden="true" /></button>
      <div class="grow">
        <div class="name title">{{ item.title }}</div>
        <div v-if="item.area || item.late || item.moved" class="meta">
          <span v-if="item.late" class="badge badge-warning">{{ t('tasks.late', { date: formatDate(item.due_on!, locale) }) }}</span>
          <span v-if="item.moved" class="badge badge-neutral">{{ t('tasks.moved') }}</span>
          <template v-if="item.area">{{ item.area }}</template>
        </div>
        <div v-if="item.late && !item.moved" class="row-wrap task-late">
          <UiButton variant="ghost" size="sm" :disabled="!online" @press="emit('reschedule', item, today)">{{ t('tasks.toToday') }}</UiButton>
          <UiButton variant="ghost" size="sm" :disabled="!online" @press="emit('reschedule', item, addDays(today, 1))">{{ t('tasks.toTomorrow') }}</UiButton>
          <input v-if="moving === item.id" type="date" class="choice" :min="today" :aria-label="t('tasks.newDate')" @change="(event) => { const value = (event.target as HTMLInputElement).value; if (value) { moving = ''; emit('reschedule', item, value) } }">
          <UiButton v-else variant="ghost" size="sm" :disabled="!online" @press="moving = item.id">{{ t('tasks.reschedule') }}</UiButton>
          <UiButton variant="ghost" size="sm" :disabled="!online" @press="discard(item)">{{ t(discarding === item.id ? 'tasks.discardAgain' : 'tasks.discard') }}</UiButton>
        </div>
      </div>
      <div v-if="!compact" class="acts"><UiButton variant="ghost" size="sm" icon-only :label="t('common.editName', { name: item.title })" @press="emit('edit', item)"><Pencil aria-hidden="true" /></UiButton></div>
    </li>
  </ul>
</template>
