<script setup lang="ts">
import { ExternalLink, Pencil, Plus } from '@lucide/vue'

const { t, locale } = useI18n()
const api = useApi()
const online = useOnline()
const { user } = useSessionState()

const { status: session } = useSessionState()

useHead({ title: () => t('nav.goals') })

const today = computed(() => todayIn(user.value?.timezone))
const { data, status, load } = useResource(async () => {
  const [goals, accounts, products, tasks, courses] = await Promise.all([
    api.request<{ data: Goal[] }>('GET', '/goals'),
    api.request<AccountList>('GET', '/accounts', { query: { include_archived: true, history_points: 0 } }),
    api.request<{ data: Product[] }>('GET', '/investment-products', { query: { include_archived: true } }),
    api.request<{ data: Task[] }>('GET', '/tasks'),
    api.request<{ data: Course[] }>('GET', '/courses'),
  ])
  return { goals: goals.data, accounts: accounts.data, products: products.data, tasks: tasks.data, courses: courses.data }
})
const goals = computed(() => data.value?.goals ?? [])
const money = (cents: number) => formatMoney(cents, locale.value, 'BRL')
const needed = (goal: Goal) => (goal.target_cents === null ? null : monthlyNeeded(goal.target_cents - goal.current_cents, today.value, goal.target_date))

const editor = useEditor<Goal>()
const { editing } = editor
useFabAction(() => editor.open())
async function saved() {
  editor.close()
  await load({ silent: true })
}
</script>

<template>
  <div v-if="session === 'in'">
    <FinancePageHead :title="t('nav.goals')" :text="t('goals.subtitle')" :action="t('goals.new')" :disabled="!online || status !== 'ready'" @create="editor.open()" />

    <UiSkeleton v-if="status === 'loading'" />
    <UiLoadError v-else-if="status === 'error' || !data" @retry="load()" />
    <UiState v-else-if="!goals.length" :title="t('goals.emptyTitle')" :text="t('goals.emptyText')">
      <UiButton variant="primary" :disabled="!online" @press="editor.open()"><Plus aria-hidden="true" />{{ t('goals.new') }}</UiButton>
    </UiState>
    <ul v-else class="card entity-list" role="list">
      <li v-for="goal in goals" :key="goal.id" class="entity" :class="goal.purchased_at && 'archived'">
        <div class="grow">
          <div class="name">
            {{ goal.name }}<template v-if="goal.quantity > 1"> × {{ goal.quantity }}</template>
            <span v-if="goal.purchased_at" class="badge badge-success">{{ t('goals.bought') }}</span>
            <span v-else-if="goal.priority === 1" class="badge badge-warning">{{ t('goals.priorities.1') }}</span>
            <a v-if="goal.link && /^https?:/i.test(goal.link)" :href="goal.link" target="_blank" rel="noopener noreferrer" :aria-label="t('goals.openLink', { name: goal.name })"><ExternalLink :size="14" aria-hidden="true" /></a>
          </div>
          <div class="bar" role="progressbar" :aria-label="goal.name" :aria-valuenow="goal.progress.percent" aria-valuemin="0" aria-valuemax="100"><i :style="{ width: `${goal.progress.percent}%` }" /></div>
          <div class="meta">
            <b>{{ goal.progress.percent }}%</b>
            <template v-for="part in goal.progress.parts" :key="part.type">
              · {{ part.type === 'money' ? t('goals.partMoney', { saved: money(part.done), target: money(part.total) }) : t(`goals.parts.${part.type}`, { done: part.done, total: part.total }) }}
            </template>
            <template v-if="!goal.progress.parts.length"> · {{ t('goals.nothingLinked') }}</template>
            <template v-if="!goal.purchased_at && goal.target_date"> · {{ t('goals.until', { date: formatDate(goal.target_date, locale) }) }}</template>
            <template v-if="!goal.purchased_at && needed(goal)"> · {{ t('goals.perMonth', { amount: money(needed(goal)!) }) }}</template>
          </div>
        </div>
        <div class="acts">
          <UiButton variant="ghost" size="sm" icon-only :label="t('common.editName', { name: goal.name })" @press="editor.open(goal)"><Pencil aria-hidden="true" /></UiButton>
        </div>
      </li>
    </ul>

    <FinanceGoalForm v-if="editing && data" :key="editing.key" :record="editing.record" :accounts="data.accounts" :products="data.products" :tasks="data.tasks" :courses="data.courses" @saved="saved" @close="editor.close()" />
  </div>
</template>
