<script setup lang="ts">
import { ChevronRight, ExternalLink, Pencil, Plus } from '@lucide/vue'

const { t, locale } = useI18n()
const api = useApi()
const online = useOnline()
const route = useRoute()
const { status: session, user } = useSessionState()

useHead({ title: () => t('nav.studies') })

const today = computed(() => todayIn(user.value?.timezone))
const { data, status, load } = useResource(async () => {
  const [concepts, courses] = await Promise.all([
    api.request<{ data: Concept[] }>('GET', '/concepts'),
    api.request<{ data: Course[] }>('GET', '/courses'),
  ])
  return { concepts: concepts.data, courses: courses.data }
})
const reload = () => load({ silent: true })
const concepts = computed(() => data.value?.concepts ?? [])
const courses = computed(() => data.value?.courses ?? [])

const tab = ref<'review' | 'concepts' | 'courses'>('review')
const tabs = computed(() => (['review', 'concepts', 'courses'] as const).map((value) => ({ value, label: t(`studies.tabs.${value}`) })))
const due = computed(() => dueConcepts(concepts.value, today.value))
const search = ref('')
const found = computed(() => concepts.value.filter((item) => matchesSearch(item, search.value)))

// "Hoje" links to one concept with ?conceito=.
const viewingId = ref<string | null>(null)
const viewing = computed(() => concepts.value.find((item) => item.id === viewingId.value) ?? null)
watch(concepts, (list) => {
  const asked = list.find((item) => item.id === route.query.conceito)
  if (asked && viewingId.value === null) viewingId.value = asked.id
}, { once: true })

const conceptEditor = useEditor<Concept>()
const courseEditor = useEditor<Course>()
const editingConcept = conceptEditor.editing
const editingCourse = courseEditor.editing
const create = () => (tab.value === 'courses' ? courseEditor.open() : conceptEditor.open())
useFabAction(create)

async function saved() {
  conceptEditor.close()
  courseEditor.close()
  await reload()
}
function edit() {
  const concept = viewing.value
  viewingId.value = null
  if (concept) conceptEditor.open(concept)
}
async function reviewed() {
  viewingId.value = null
  await reload()
}

const money = (cents: number) => formatMoney(cents, locale.value, 'BRL')
// The price of a course goes to the plan of a month; the same item id makes a retry plan it once.
const planning = shallowRef<Course | null>(null)
const planOpen = computed({ get: () => !!planning.value, set: (value) => { if (!value) planning.value = null } })
const planMonth = ref('')
let planItem = uuidv7()
const { show } = useToast()
const { busy, failure, run } = useSubmit()
function askPlan(course: Course) {
  planMonth.value = todayIn(undefined).slice(0, 7)
  planItem = uuidv7()
  planning.value = course
}
const plan = () => run(async () => {
  await api.request('POST', apiPath`/courses/${planning.value!.id}/plan`, { body: { month: `${planMonth.value}-01`, item_id: planItem } })
  show(t('studies.planned', { month: planMonth.value }))
  planning.value = null
  await load({ silent: true })
})
const courseMeta = (course: Course) =>
  [t(`studies.stages.${course.stage}`), course.platform, course.area, course.price_cents === null ? '' : money(course.price_cents)].filter(Boolean).join(' · ')
const conceptMeta = (concept: Concept) =>
  [t(`studies.levels.${concept.level}`), concept.review_on ? t('studies.reviewOn', { date: formatDate(concept.review_on, locale.value) }) : '', concept.tags.join(', ')].filter(Boolean).join(' · ')
</script>

<template>
  <div v-if="session === 'in'">
    <FinancePageHead :title="t('nav.studies')" :text="t('studies.subtitle')" :action="t(tab === 'courses' ? 'studies.newCourse' : 'studies.newConcept')" :disabled="!online || status !== 'ready'" @create="create" />
    <UiSegmented v-model="tab" class="start" :label="t('nav.studies')" :options="tabs" />

    <UiSkeleton v-if="status === 'loading'" />
    <UiLoadError v-else-if="status === 'error' || !data" @retry="load()" />
    <template v-else-if="tab === 'courses'">
      <UiState v-if="!courses.length" :title="t('studies.noCoursesTitle')" :text="t('studies.noCoursesText')">
        <UiButton variant="primary" :disabled="!online" @press="create"><Plus aria-hidden="true" />{{ t('studies.newCourse') }}</UiButton>
      </UiState>
      <ul v-else class="card entity-list study-list" role="list">
        <li v-for="course in courses" :key="course.id" class="entity" :class="course.stage === 'done' && 'archived'">
          <div class="grow">
            <div class="name">
              {{ course.name }}
              <span v-if="course.priority === 1" class="badge badge-warning">{{ t('goals.priorities.1') }}</span>
              <a v-if="course.link && isWebLink(course.link)" :href="course.link" target="_blank" rel="noopener noreferrer" :aria-label="t('goals.openLink', { name: course.name })"><ExternalLink :size="14" aria-hidden="true" /></a>
            </div>
            <div class="meta">{{ courseMeta(course) }}<template v-if="course.planned_month"> · {{ t('studies.inPlan', { month: course.planned_month.slice(0, 7) }) }}</template></div>
            <UiButton v-if="course.price_cents && !course.planned_month && course.stage !== 'done'" variant="ghost" size="sm" :disabled="!online" @press="askPlan(course)">{{ t('studies.planPrice') }}</UiButton>
          </div>
          <div class="acts"><UiButton variant="ghost" size="sm" icon-only :label="t('common.editName', { name: course.name })" @press="courseEditor.open(course)"><Pencil aria-hidden="true" /></UiButton></div>
        </li>
      </ul>
    </template>
    <template v-else>
      <UiField v-if="tab === 'concepts' && concepts.length" v-model="search" class="study-search" :label="t('studies.search')" type="search" />
      <UiState v-if="tab === 'review' && !due.length" :title="t('studies.nothingDueTitle')" :text="t('studies.nothingDueText')" />
      <UiState v-else-if="tab === 'concepts' && !concepts.length" :title="t('studies.noConceptsTitle')" :text="t('studies.noConceptsText')">
        <UiButton variant="primary" :disabled="!online" @press="create"><Plus aria-hidden="true" />{{ t('studies.newConcept') }}</UiButton>
      </UiState>
      <p v-else-if="tab === 'concepts' && !found.length" class="muted">{{ t('studies.noMatch') }}</p>
      <div v-else class="card study-list">
        <button v-for="concept in tab === 'review' ? due : found" :key="concept.id" type="button" class="entity row-button" @click="viewingId = concept.id">
          <span class="grow">
            <span class="name">{{ concept.title }}</span>
            <span class="meta entry-meta">{{ conceptMeta(concept) }}</span>
          </span>
          <ChevronRight class="chevron" aria-hidden="true" />
        </button>
      </div>
    </template>

    <StudiesConceptView v-if="viewing && data" :key="viewing.id" :concept="viewing" :concepts="concepts" :courses="courses" :today="today" @reviewed="reviewed" @edit="edit" @open="(id) => (viewingId = id)" @close="viewingId = null" />
    <StudiesConceptForm v-if="editingConcept && data" :key="editingConcept.key" :record="editingConcept.record" :concepts="concepts" :courses="courses" @saved="saved" @close="conceptEditor.close()" />
    <StudiesCourseForm v-if="editingCourse && data" :key="editingCourse.key" :record="editingCourse.record" @saved="saved" @close="courseEditor.close()" />
    <UiModal v-if="planning" v-model:open="planOpen" :title="t('studies.planPrice')">
      <form class="form" novalidate @submit.prevent="plan">
        <FinanceFormFailure :failure="failure" />
        <p class="muted">{{ planning.name }} · {{ money(planning.price_cents ?? 0) }}</p>
        <UiField v-model="planMonth" type="month" :label="t('studies.planMonth')" />
        <div class="modal-foot">
          <UiButton variant="ghost" @press="planning = null">{{ t('common.cancel') }}</UiButton>
          <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online || !planMonth">{{ t('common.save') }}</UiButton>
        </div>
      </form>
    </UiModal>
  </div>
</template>
