<script setup lang="ts">
import { Plus, Trash2 } from '@lucide/vue'

const props = defineProps<{ record: Concept | null; concepts: Concept[]; courses: Course[] }>()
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
  title: current?.title ?? '',
  level: (current?.level ?? 'studying') as string,
  note: current?.note ?? '',
  sources: (current?.sources ?? []).join('\n'),
  tags: (current?.tags ?? []).join(', '),
  cards: (current?.cards ?? []).map((card) => ({ ...card })),
  courses: [...(current?.course_ids ?? [])],
  related: [...(current?.related_ids ?? [])],
})
const levels = computed(() => LEVELS.map((value) => ({ value, label: t(`studies.levels.${value}`) })))
const others = computed(() => props.concepts.filter((item) => item.id !== current?.id))
const toggle = (list: string[], id: string) => {
  const index = list.indexOf(id)
  if (index === -1) list.push(id)
  else list.splice(index, 1)
}

watch(open, (value) => {
  if (!value) emit('close')
})

function save() {
  const filled = form.cards.filter((card) => card.question.trim() || card.answer.trim())
  const sources = lines(form.sources)
  const tags = tagList(form.tags)
  const valid = check({
    title: !form.title.trim() && 'nameRequired',
    cards: filled.some((card) => !card.question.trim() || !card.answer.trim()) && 'cardIncomplete',
    sources: (sources.length > 20 || sources.some((item) => item.length > 500)) && 'max',
    tags: (tags.length > 20 || tags.some((item) => item.length > 40)) && 'max',
  })
  if (!valid) return

  return run(async () => {
    const body: ConceptFields = {
      title: form.title.trim(), level: form.level as Level, note: form.note, sources, tags,
      cards: filled.map((card) => ({ question: card.question.trim(), answer: card.answer.trim() })),
      course_ids: form.courses, related_ids: form.related,
    }
    if (current) await api.request('PUT', apiPath`/concepts/${current.id}`, { body, version: current.sync_version })
    else await api.request('POST', '/concepts', { body: { id: newId, ...body } })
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
    await api.request('DELETE', apiPath`/concepts/${current!.id}`, { version: current!.sync_version })
    show(t('cards.removed'), { tone: 'info' })
    emit('saved')
  })
}
</script>

<template>
  <UiModal v-model:open="open" :title="t(record ? 'studies.editConcept' : 'studies.newConcept')" :locked="busy">
    <form class="form" novalidate @submit.prevent="save">
      <FinanceFormFailure :failure="failure" />
      <UiField v-model="form.title" :label="t('studies.concept')" maxlength="160" :error="message('title')" />
      <UiSelect v-model="form.level" :label="t('studies.level')" :options="levels" :hint="t('studies.levelHint')" />
      <UiTextarea v-model="form.note" :label="t('studies.note')" maxlength="20000" />
      <UiTextarea v-model="form.sources" :label="t('studies.sources')" :note="t('studies.onePerLine')" />
      <span v-if="message('sources')" class="neg">{{ message('sources') }}</span>
      <UiField v-model="form.tags" :label="t('studies.tags')" :note="t('studies.commaSeparated')" :error="message('tags')" />
      <div v-if="courses.length" class="field">
        <span>{{ t('studies.linkedCourses') }}</span>
        <div class="row-wrap" role="group" :aria-label="t('studies.linkedCourses')">
          <button v-for="item in courses" :key="item.id" type="button" class="chip pick" :aria-pressed="form.courses.includes(item.id)" @click="toggle(form.courses, item.id)">{{ item.name }}</button>
        </div>
      </div>
      <div v-if="others.length" class="field">
        <span>{{ t('studies.relatedConcepts') }}</span>
        <div class="row-wrap chips-scroll" role="group" :aria-label="t('studies.relatedConcepts')">
          <button v-for="item in others" :key="item.id" type="button" class="chip pick" :aria-pressed="form.related.includes(item.id)" @click="toggle(form.related, item.id)">{{ item.title }}</button>
        </div>
      </div>
      <b>{{ t('studies.flashcards') }}</b>
      <div v-for="(card, index) in form.cards" :key="index" class="flash-edit">
        <UiField v-model="card.question" :label="t('studies.question', { n: index + 1 })" maxlength="500" />
        <UiTextarea v-model="card.answer" :label="t('studies.answer', { n: index + 1 })" maxlength="2000" />
        <UiButton variant="ghost" size="sm" @press="form.cards.splice(index, 1)"><Trash2 aria-hidden="true" />{{ t('studies.removeCard') }}</UiButton>
      </div>
      <span v-if="message('cards')" class="neg" role="alert">{{ message('cards') }}</span>
      <UiButton v-if="form.cards.length < 30" variant="secondary" size="sm" @press="form.cards.push({ question: '', answer: '' })"><Plus aria-hidden="true" />{{ t('studies.addCard') }}</UiButton>
      <AppAttachments v-if="record" :concept-id="record.id" />
      <div class="modal-foot">
        <UiButton v-if="record" variant="danger" class="left" :disabled="busy || !online" @press="remove">{{ t(removing ? 'recurrences.deleteAgain' : 'common.delete') }}</UiButton>
        <UiButton variant="ghost" :disabled="busy" @press="open = false">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t('common.save') }}</UiButton>
      </div>
    </form>
  </UiModal>
</template>
