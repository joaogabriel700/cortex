<script setup lang="ts">
import { ExternalLink, Pencil, Plus } from '@lucide/vue'

const { t, locale } = useI18n()
const api = useApi()
const online = useOnline()
const { user } = useSessionState()

useHead({ title: () => t('finance.goals') })

const today = computed(() => todayIn(user.value?.timezone))
const { data, status, load } = useResource(async () => {
  const [goals, accounts, products] = await Promise.all([
    api.request<{ data: Goal[] }>('GET', '/goals'),
    api.request<AccountList>('GET', '/accounts', { query: { include_archived: true, history_points: 0 } }),
    api.request<{ data: Product[] }>('GET', '/investment-products', { query: { include_archived: true } }),
  ])
  return { goals: goals.data, accounts: accounts.data, products: products.data }
})
const goals = computed(() => data.value?.goals ?? [])
const money = (cents: number) => formatMoney(cents, locale.value, 'BRL')
const needed = (goal: Goal) => monthlyNeeded(goal.target_cents - goal.current_cents, today.value, goal.target_date)

const editor = useEditor<Goal>()
const { editing } = editor
useFabAction(() => editor.open())
async function saved() {
  editor.close()
  await load({ silent: true })
}
</script>

<template>
  <div>
    <FinancePageHead :title="t('finance.goals')" :text="t('goals.subtitle')" :action="t('goals.new')" :disabled="!online || status !== 'ready'" @create="editor.open()" />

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
          <div class="bar" role="progressbar" :aria-label="goal.name" :aria-valuenow="goalPercent(goal.current_cents, goal.target_cents)" aria-valuemin="0" aria-valuemax="100"><i :style="{ width: `${goalPercent(goal.current_cents, goal.target_cents)}%` }" /></div>
          <div class="meta">
            {{ t('goals.progress', { saved: money(goal.current_cents), target: money(goal.target_cents), percent: goalPercent(goal.current_cents, goal.target_cents) }) }}
            <template v-if="!goal.purchased_at && goal.target_date"> · {{ t('goals.until', { date: formatDate(goal.target_date, locale) }) }}</template>
            <template v-if="!goal.purchased_at && needed(goal)"> · {{ t('goals.perMonth', { amount: money(needed(goal)!) }) }}</template>
          </div>
        </div>
        <div class="acts">
          <UiButton variant="ghost" size="sm" icon-only :label="t('common.editName', { name: goal.name })" @press="editor.open(goal)"><Pencil aria-hidden="true" /></UiButton>
        </div>
      </li>
    </ul>

    <FinanceGoalForm v-if="editing && data" :key="editing.key" :record="editing.record" :accounts="data.accounts" :products="data.products" @saved="saved" @close="editor.close()" />
  </div>
</template>
