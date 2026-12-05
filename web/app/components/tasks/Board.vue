<script setup lang="ts">
import { GripVertical, Pencil, Plus } from '@lucide/vue'

const props = defineProps<{ tasks: Task[]; today: string; area: string; busy: string }>()
const emit = defineEmits<{ move: [task: Task, column: Column]; add: [title: string, column: Column]; edit: [task: Task] }>()

const { t, locale } = useI18n()
const online = useOnline()

const hideDone = ref(false)
const columns = computed(() =>
  boardColumns(props.tasks.filter((task) => !props.area || task.area === props.area), props.today)
    .filter((column) => !hideDone.value || column.column !== 'done'),
)

const drafts = reactive<Record<string, string>>({})
function add(column: Column) {
  const title = drafts[column]?.trim()
  if (!title || !online.value) return
  drafts[column] = ''
  emit('add', title, column)
}

// Mouse: drag and drop. Touch: the grip of the card (pointer events). Keyboard: the select of the card, or the arrows.
const dragging = ref('')
const over = ref('')
function drop(column: Column) {
  const task = props.tasks.find((item) => item.id === dragging.value)
  dragging.value = over.value = ''
  if (task && columnOf(task) !== column) emit('move', task, column)
}
// The grip does not scroll the page (touch-action: none), so the finger can carry the card.
function grab(event: PointerEvent, task: Task) {
  if (event.pointerType === 'mouse' || !online.value) return
  const grip = event.currentTarget as HTMLElement
  grip.setPointerCapture(event.pointerId)
  dragging.value = task.id
  const track = (e: PointerEvent) => {
    over.value = (document.elementFromPoint(e.clientX, e.clientY)?.closest('[data-column]') as HTMLElement | null)?.dataset.column ?? ''
  }
  const stop = (e: PointerEvent) => {
    grip.removeEventListener('pointermove', track)
    grip.removeEventListener('pointerup', stop)
    grip.removeEventListener('pointercancel', stop)
    if (e.type === 'pointerup') track(e)
    if (e.type === 'pointerup' && over.value) drop(over.value as Column)
    else dragging.value = over.value = ''
  }
  grip.addEventListener('pointermove', track)
  grip.addEventListener('pointerup', stop)
  grip.addEventListener('pointercancel', stop)
}
const announce = ref('')
function step(task: Task, by: 1 | -1) {
  const next = COLUMNS[COLUMNS.indexOf(columnOf(task)) + by]
  if (!next || !online.value) return
  announce.value = t('tasks.movedTo', { title: task.title, column: t(`tasks.columns.${next}`) })
  emit('move', task, next)
}

function when(task: Task) {
  if (!task.due_on) return null
  const tone = task.completed_on || task.due_on > props.today ? 'neutral' : task.due_on < props.today ? 'danger' : 'warning'

  return { tone, text: [formatDate(task.due_on, locale.value), task.start_time].filter(Boolean).join(' · ') }
}
</script>

<template>
  <div>
    <div class="board-bar">
      <span class="toggle-label">
        <UiSwitch v-model="hideDone" :label="t('tasks.hideDone')" />
        <span aria-hidden="true" @click="hideDone = !hideDone">{{ t('tasks.hideDone') }}</span>
      </span>
    </div>
    <p class="sr-only" aria-live="polite">{{ announce }}</p>
    <div class="board kanban">
      <section v-for="column in columns" :key="column.column" :data-column="column.column" class="board-column kcol" :class="over === column.column && 'over'" :aria-label="t(`tasks.columns.${column.column}`)"
        @dragover.prevent="over = column.column" @dragleave.self="over = ''" @drop.prevent="drop(column.column)">
        <h2 class="t-eyebrow">
          {{ t(`tasks.columns.${column.column}`) }} ·
          <span :class="column.column === 'doing' && column.items.length > DOING_LIMIT && 'over-limit'">{{ column.items.length }}<template v-if="column.column === 'doing'">/{{ DOING_LIMIT }}</template></span>
        </h2>
        <p v-if="column.column === 'doing' && column.items.length > DOING_LIMIT" class="over-limit" role="status">{{ t('tasks.overLimit') }}</p>
        <article v-for="task in column.items" :key="task.id" class="card job kcard" :class="[column.column === 'done' && 'done', dragging === task.id && 'ghost']" tabindex="0" :draggable="online"
          :aria-label="task.title" @dragstart="dragging = task.id" @dragend="dragging = over = ''" @keydown.left.self.prevent="step(task, -1)" @keydown.right.self.prevent="step(task, 1)">
          <b class="kcard-title"><span v-if="online" class="handle touch-grip" aria-hidden="true" @pointerdown="grab($event, task)"><GripVertical :size="16" /></span>{{ task.title }}</b>
          <div class="row-wrap">
            <span v-if="task.area" class="chip">{{ task.area }}</span>
            <span v-if="when(task)" class="badge" :class="`badge-${when(task)!.tone}`">{{ when(task)!.text }}</span>
            <span v-if="task.priority" class="badge" :class="task.priority === 1 ? 'badge-danger' : 'badge-neutral'">{{ t(`tasks.priority.${task.priority}`) }}</span>
            <span v-if="task.checklist?.length" class="badge badge-neutral" :aria-label="t('tasks.stepsDone', { done: task.checklist.filter((step) => step.done).length, total: task.checklist.length })">☑ {{ task.checklist.filter((step) => step.done).length }}/{{ task.checklist.length }}</span>
            <NuxtLink v-for="goal in task.goals ?? []" :key="goal.id" to="/objetivos" class="chip" :aria-label="t('tasks.forGoal', { name: goal.name })">🎯 {{ goal.name }}</NuxtLink>
          </div>
          <div class="job-actions">
            <select class="choice" :value="column.column" :aria-label="t('tasks.moveName', { title: task.title })" :disabled="!online || busy === task.id" @change="emit('move', task, ($event.target as HTMLSelectElement).value as Column)">
              <option v-for="option in COLUMNS" :key="option" :value="option">{{ t(`tasks.columns.${option}`) }}</option>
            </select>
            <UiButton variant="ghost" size="sm" icon-only :label="t('common.editName', { name: task.title })" @press="emit('edit', task)"><Pencil aria-hidden="true" /></UiButton>
          </div>
        </article>
        <form v-if="column.column !== 'done'" class="add-row kadd" @submit.prevent="add(column.column)">
          <Plus :size="14" aria-hidden="true" />
          <input v-model="drafts[column.column]" maxlength="200" :aria-label="t('tasks.addCardTo', { column: t(`tasks.columns.${column.column}`) })" :placeholder="t('tasks.addCard')" :disabled="!online">
        </form>
      </section>
    </div>
    <p class="muted board-hint hide-m">{{ t('tasks.boardHint') }}</p>
  </div>
</template>

<style scoped>
.touch-grip { display: inline-grid; vertical-align: middle; margin-right: 4px; width: 28px; height: 28px; }
@media (pointer: fine) { .touch-grip { display: none; } }
</style>
