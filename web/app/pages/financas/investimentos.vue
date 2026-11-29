<script setup lang="ts">
import { ChevronRight, Plus, TrendingUp } from '@lucide/vue'

const { t, locale } = useI18n()
const api = useApi()
const online = useOnline()
const { user } = useSessionState()

useHead({ title: () => t('finance.investments') })

const today = computed(() => todayIn(user.value?.timezone))
const { data, status, load } = useResource(async () => {
  const [products, accounts] = await Promise.all([
    api.request<{ data: Product[] }>('GET', '/investment-products', { query: { include_archived: true } }),
    api.request<AccountList>('GET', '/accounts', { query: { include_archived: true, history_points: 0 } }),
  ])
  return { products: products.data, accounts: accounts.data }
})
const reload = () => load({ silent: true })
const products = computed(() => data.value?.products ?? [])
// Currencies are never added together: the screen creates BRL only.
const total = computed(() => products.value.filter((item) => item.currency === 'BRL').reduce((sum, item) => sum + item.estimated_value_cents, 0))
const money = (cents: number, currency = 'BRL') => formatMoney(cents, locale.value, currency)

const editor = useEditor<Product>()
const { editing } = editor
useFabAction(() => editor.open())
const viewing = ref<string | null>(null)

async function saved() {
  editor.close()
  await reload()
}
function edit() {
  const product = products.value.find((item) => item.id === viewing.value)
  viewing.value = null
  if (product) editor.open(product)
}
</script>

<template>
  <div>
    <FinancePageHead :title="t('finance.investments')" :text="t('investments.subtitle')" :action="t('investments.new')" :disabled="!online || status !== 'ready'" @create="editor.open()" />

    <UiSkeleton v-if="status === 'loading'" />
    <UiLoadError v-else-if="status === 'error' || !data" @retry="load()" />
    <UiState v-else-if="!products.length" :title="t('investments.emptyTitle')" :text="t('investments.emptyText')">
      <UiButton variant="primary" :disabled="!online" @press="editor.open()"><Plus aria-hidden="true" />{{ t('investments.new') }}</UiButton>
    </UiState>
    <template v-else>
      <UiCard glow class="total-card">
        <span class="t-eyebrow">{{ t('investments.estimatedTotal') }}</span>
        <div class="num total-value">{{ money(total) }}</div>
      </UiCard>
      <div class="card">
        <button v-for="item in products" :key="item.id" type="button" class="entity row-button" :class="item.archived_at && 'archived'" @click="viewing = item.id">
          <span class="ico"><TrendingUp aria-hidden="true" /></span>
          <span class="grow">
            <span class="name">{{ item.name }}<span v-if="item.archived_at" class="badge badge-neutral">{{ t('common.archivedBadge') }}</span></span>
            <span class="meta entry-meta">{{ t(`investments.types.${item.type}`) }} · {{ t('investments.yieldShort', { amount: money(item.total_yield_cents, item.currency) }) }}</span>
            <template v-if="item.goal_amount_cents">
              <span class="bar" role="progressbar" :aria-label="t('investments.goal')" :aria-valuenow="goalPercent(item.estimated_value_cents, item.goal_amount_cents)" aria-valuemin="0" aria-valuemax="100"><i :style="{ width: `${goalPercent(item.estimated_value_cents, item.goal_amount_cents)}%` }" /></span>
              <span class="meta entry-meta">{{ t('investments.goalProgress', { percent: goalPercent(item.estimated_value_cents, item.goal_amount_cents), amount: money(item.goal_amount_cents, item.currency) }) }}</span>
            </template>
          </span>
          <span class="val num">{{ money(item.estimated_value_cents, item.currency) }}</span>
          <ChevronRight class="chevron" aria-hidden="true" />
        </button>
      </div>
    </template>

    <FinanceProductForm v-if="editing" :key="editing.key" :record="editing.record" :today="today" @saved="saved" @close="editor.close()" />
    <FinanceProductModal v-if="viewing && data" :key="viewing" :product-id="viewing" :accounts="data.accounts" :today="today" @changed="reload" @edit="edit" @close="viewing = null" />
  </div>
</template>
