<script setup lang="ts">
import { BookOpen, ListChecks, Target, Trash2 } from '@lucide/vue'

const { t } = useI18n()
const api = useApi()
const online = useOnline()
const { show } = useToast()
const { status: session } = useSessionState()

useHead({ title: () => t('nav.ideas') })

const { data, status, load } = useResource(async () => (await api.request<{ data: Idea[] }>('GET', '/ideas')).data)
const open = computed(() => (data.value ?? []).filter((item) => !item.converted_to))
const converted = computed(() => (data.value ?? []).filter((item) => item.converted_to))

const text = ref('')
const input = useTemplateRef<HTMLTextAreaElement>('input')
useFabAction(() => input.value?.focus())

// One id per idea being typed: sending again after a lost answer never repeats it.
let newId = uuidv7()
const busy = ref('')
async function write(key: string, request: () => Promise<unknown>) {
  if (busy.value) return
  busy.value = key
  try {
    await request()
  } catch (error) {
    show(t(`errors.${describeFailure(error).key}`), { tone: 'danger' })
  }
  await load({ silent: true })
  busy.value = ''
}

function capture() {
  const content = text.value.trim()
  if (!content || !online.value) return
  // The text only leaves the box once it is saved.
  return write('new', async () => {
    await api.request('POST', '/ideas', { body: { id: newId, content } })
    text.value = ''
    newId = uuidv7()
  })
}

// The record id stays the same for one idea and target, so a retry converts once.
const records = new Map<string, string>()
function convert(idea: Idea, target: 'task' | 'goal' | 'concept') {
  const key = `${idea.id}:${target}`
  const recordId = records.get(key) ?? uuidv7()
  records.set(key, recordId)

  return write(idea.id, async () => {
    await api.request('POST', apiPath`/ideas/${idea.id}/convert`, { body: { target, record_id: recordId } })
    show(t(`ideas.converted.${target}`))
  })
}

const removing = ref('')
function remove(idea: Idea) {
  if (removing.value !== idea.id) {
    removing.value = idea.id
    return
  }
  removing.value = ''

  return write(idea.id, () => api.request('DELETE', apiPath`/ideas/${idea.id}`, { version: idea.sync_version }))
}
</script>

<template>
  <div v-if="session === 'in'">
    <h1 class="t-h1">{{ t('nav.ideas') }}</h1>
    <p class="muted">{{ t('ideas.subtitle') }}</p>

    <form class="card form" @submit.prevent="capture">
      <label class="field">
        <span>{{ t('ideas.new') }}</span>
        <textarea ref="input" v-model="text" class="idea-input" rows="3" maxlength="2000" :placeholder="t('ideas.placeholder')" @keydown.ctrl.enter.prevent="capture" />
      </label>
      <UiButton type="submit" variant="primary" :loading="busy === 'new'" :disabled="!online || !text.trim()">{{ t('ideas.capture') }}</UiButton>
    </form>

    <UiSkeleton v-if="status === 'loading'" />
    <UiLoadError v-else-if="status === 'error'" @retry="load()" />
    <template v-else>
      <p v-if="!open.length" class="muted section-title">{{ t('ideas.empty') }}</p>
      <ul v-else class="card entity-list study-list" role="list">
        <li v-for="idea in open" :key="idea.id" class="entity idea">
          <div class="grow"><div class="pre">{{ idea.content }}</div>
            <div class="row-wrap task-late">
              <UiButton variant="ghost" size="sm" :disabled="!online || !!busy" @press="convert(idea, 'task')"><ListChecks aria-hidden="true" />{{ t('ideas.toTask') }}</UiButton>
              <UiButton variant="ghost" size="sm" :disabled="!online || !!busy" @press="convert(idea, 'goal')"><Target aria-hidden="true" />{{ t('ideas.toGoal') }}</UiButton>
              <UiButton variant="ghost" size="sm" :disabled="!online || !!busy" @press="convert(idea, 'concept')"><BookOpen aria-hidden="true" />{{ t('ideas.toConcept') }}</UiButton>
              <UiButton variant="ghost" size="sm" :disabled="!online || !!busy" @press="remove(idea)"><Trash2 aria-hidden="true" />{{ t(removing === idea.id ? 'recurrences.deleteAgain' : 'common.delete') }}</UiButton>
            </div>
          </div>
        </li>
      </ul>

      <details v-if="converted.length" class="section-title">
        <summary>{{ t('ideas.done', { count: converted.length }) }}</summary>
        <ul class="card entity-list study-list" role="list">
          <li v-for="idea in converted" :key="idea.id" class="entity archived">
            <div class="grow"><div class="pre">{{ idea.content }}</div></div>
            <NuxtLink :to="idea.converted_to === 'task' ? '/tarefas' : idea.converted_to === 'concept' ? { path: '/estudos', query: { conceito: idea.converted_id } } : '/objetivos'">{{ t(`ideas.became.${idea.converted_to}`) }}</NuxtLink>
          </li>
        </ul>
      </details>
    </template>
  </div>
</template>
