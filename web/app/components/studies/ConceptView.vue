<script setup lang="ts">
import { Pencil } from '@lucide/vue'

const props = defineProps<{ concept: Concept; concepts: Concept[]; courses: Course[]; today: string }>()
const emit = defineEmits<{ reviewed: []; close: []; edit: []; open: [id: string] }>()

const { t, locale } = useI18n()
const { show } = useToast()
const api = useApi()
const online = useOnline()
const { busy, failure, run } = useSubmit()

const open = ref(true)
// Which answers are showing.
const shown = ref<number[]>([])
watch(open, (value) => {
  if (!value) emit('close')
})

const due = computed(() => !!props.concept.review_on && props.concept.review_on <= props.today)
const linkedCourses = computed(() => props.courses.filter((item) => props.concept.course_ids.includes(item.id)))
const related = computed(() => props.concepts.filter((item) => props.concept.related_ids.includes(item.id)))

function review(remembered: boolean) {
  return run(async () => {
    const saved = (await api.request<{ data: Concept }>('POST', apiPath`/concepts/${props.concept.id}/review`, { body: { remembered } })).data
    show(t('studies.nextReview', { date: formatDate(saved.review_on!, locale.value) }))
    emit('reviewed')
  })
}
</script>

<template>
  <UiModal v-model:open="open" :title="concept.title" :locked="busy">
    <FinanceFormFailure :failure="failure" />
    <p class="muted">
      <span class="badge badge-neutral">{{ t(`studies.levels.${concept.level}`) }}</span>
      <template v-if="concept.review_on"> {{ t(due ? 'studies.dueNow' : 'studies.reviewOn', { date: formatDate(concept.review_on, locale) }) }}</template>
    </p>

    <template v-if="concept.cards.length">
      <div v-for="(card, index) in concept.cards" :key="index" class="flash">
        <b>{{ card.question }}</b>
        <p v-if="shown.includes(index)" class="pre">{{ card.answer }}</p>
        <UiButton v-else variant="secondary" size="sm" @press="shown.push(index)">{{ t('studies.showAnswer') }}</UiButton>
      </div>
    </template>
    <details v-if="concept.note" :open="!concept.cards.length">
      <summary>{{ t('studies.note') }}</summary>
      <p class="pre">{{ concept.note }}</p>
    </details>
    <ul v-if="concept.sources.length" class="sources">
      <li v-for="source in concept.sources" :key="source">
        <a v-if="isWebLink(source)" :href="source" target="_blank" rel="noopener noreferrer">{{ source }}</a>
        <span v-else>{{ source }}</span>
      </li>
    </ul>
    <p v-if="concept.tags.length" class="row-wrap"><span v-for="tag in concept.tags" :key="tag" class="chip">{{ tag }}</span></p>
    <p v-if="linkedCourses.length" class="muted">{{ t('studies.linkedCourses') }}: {{ linkedCourses.map((item) => item.name).join(', ') }}</p>
    <div v-if="related.length" class="row-wrap">
      <span class="muted">{{ t('studies.relatedConcepts') }}:</span>
      <UiButton v-for="item in related" :key="item.id" variant="ghost" size="sm" @press="emit('open', item.id)">{{ item.title }}</UiButton>
    </div>

    <div v-if="due" class="review-actions">
      <UiButton variant="secondary" :disabled="!online || busy" @press="review(false)">{{ t('studies.forgot') }}</UiButton>
      <UiButton variant="primary" :loading="busy" :disabled="!online" @press="review(true)">{{ t('studies.remembered') }}</UiButton>
    </div>
    <div class="modal-foot">
      <UiButton variant="ghost" class="left" @press="emit('edit')"><Pencil aria-hidden="true" />{{ t('studies.editConcept') }}</UiButton>
    </div>
  </UiModal>
</template>
