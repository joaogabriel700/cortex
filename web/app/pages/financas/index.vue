<script setup lang="ts">
import { ChevronLeft, ChevronRight, Copy, Pencil } from '@lucide/vue'

const { t, locale } = useI18n()
const api = useApi()
const online = useOnline()
const { user } = useSessionState()
const { show } = useToast()

useHead({ title: () => t('finance.month') })

const today = computed(() => todayIn(user.value?.timezone))
const month = ref(today.value.slice(0, 7))

const { data, status, load } = useResource(async () => {
  const [view, budgets, categories] = await Promise.all([
    api.request<{ data: MonthView }>('GET', apiPath`/finance/months/${month.value}`),
    api.request<{ data: Budget[] }>('GET', '/budgets', { query: { month: month.value } }),
    api.request<{ data: Category[] }>('GET', '/categories', { query: { include_archived: true } }),
  ])
  return { view: view.data, budgets: budgets.data, categories: categories.data }
})
// A new key reads the plan again after a budget changes the planned amounts.
const revision = ref(0)
const reload = async () => {
  await load({ silent: true })
  revision.value++
}
watch(month, () => load())

const money = (cents: number) => formatMoney(cents, locale.value, 'BRL')
const monthName = computed(() =>
  new Intl.DateTimeFormat(locale.value, { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(`${month.value}-15T12:00:00Z`)),
)

const groups = computed(() =>
  (['expense', 'income'] as const).map((kind) => ({
    kind,
    rows: (data.value?.view.categories ?? [])
      .filter((row) => row.kind === kind)
      .map((row) => {
        const category = data.value!.categories.find((item) => item.id === row.root_id)
        return { ...row, category, name: category ? categoryName(category, t) : t('statement.noCategory'), ...progress(row) }
      })
      .sort((a, b) => b.planned_cents - a.planned_cents || b.actual_cents - a.actual_cents),
  })),
)
const empty = computed(() => !data.value?.view.categories.length)

// '' opens the form to choose a category.
const editing = ref<string | null>(null)
useFabAction(() => (editing.value = ''))

async function saved() {
  editing.value = null
  await reload()
}

const copying = ref(false)
async function copyPrevious() {
  if (copying.value) return
  copying.value = true
  try {
    const result = await api.request<{ data: { created: number } }>('POST', '/budgets/copy', {
      body: { from_month: `${shiftMonth(month.value, -1)}-01`, to_month: `${month.value}-01`, currency: 'BRL' },
    })
    show(t('planning.copied', { count: result.data.created }), { tone: 'info' })
    await reload()
  } catch (error) {
    show(t(`errors.${describeFailure(error).key}`), { tone: 'danger' })
  }
  copying.value = false
}
</script>

<template>
  <div>
    <FinancePageHead :title="t('finance.month')" :text="t('planning.subtitle')" :action="t('planning.define')" :disabled="!online || status !== 'ready'" @create="editing = ''" />

    <div class="toolbar">
      <UiButton variant="ghost" size="sm" icon-only :label="t('recurrences.previousMonth')" @press="month = shiftMonth(month, -1)"><ChevronLeft aria-hidden="true" /></UiButton>
      <b class="month-name" aria-live="polite">{{ monthName }}</b>
      <UiButton variant="ghost" size="sm" icon-only :label="t('recurrences.nextMonth')" @press="month = shiftMonth(month, 1)"><ChevronRight aria-hidden="true" /></UiButton>
      <span class="spacer" />
      <UiButton variant="ghost" size="sm" :loading="copying" :disabled="!online || status !== 'ready'" @press="copyPrevious"><Copy aria-hidden="true" />{{ t('planning.copy') }}</UiButton>
    </div>

    <UiSkeleton v-if="status === 'loading'" />
    <UiLoadError v-else-if="status === 'error' || !data" @retry="load()" />
    <template v-else>
      <UiCard glow class="total-card">
        <div class="two">
          <div v-for="kind in (['expense', 'income'] as const)" :key="kind">
            <span class="t-eyebrow">{{ t(`kindsPlural.${kind}`) }}</span>
            <div class="num total-value"><UiCountUp :cents="data.view.totals[`${kind}_actual_cents`]" currency="BRL" /></div>
            <small class="muted">{{ t('planning.ofPlanned', { amount: money(data.view.totals[`${kind}_planned_cents`]) }) }}</small>
          </div>
        </div>
      </UiCard>

      <UiState v-if="empty" :title="t('planning.emptyTitle')" :text="t('planning.emptyText')" />
      <template v-for="group in groups" v-else :key="group.kind">
        <template v-if="group.rows.length">
          <h2 class="t-h3 section-title">{{ t('planning.byCategory', { kind: t(`kindsPlural.${group.kind}`) }) }}</h2>
          <ul class="card entity-list" role="list">
            <li v-for="row in group.rows" :key="row.root_id ?? 'none'" class="entity">
              <div class="grow">
                <div class="name">
                  {{ row.name }}
                  <span v-if="row.over && row.kind === 'expense'" class="badge badge-danger">{{ t('planning.over') }}</span>
                </div>
                <div class="bar" role="progressbar" :aria-label="row.name" :aria-valuenow="row.percent" aria-valuemin="0" aria-valuemax="100">
                  <i :class="row.over && row.kind === 'expense' && 'over'" :style="{ width: `${row.percent}%` }" />
                </div>
                <div class="meta">{{ t('planning.actualOfPlanned', { actual: money(row.actual_cents), planned: money(row.planned_cents) }) }}</div>
              </div>
              <div class="acts">
                <UiButton v-if="row.root_id" variant="ghost" size="sm" icon-only :disabled="!online" :label="t('planning.editName', { name: row.name })" @press="editing = row.root_id">
                  <Pencil aria-hidden="true" />
                </UiButton>
              </div>
            </li>
          </ul>
        </template>
      </template>
    </template>

    <FinancePlanBlocks v-if="data" :key="`${month}-${revision}`" :month="month" :categories="data.categories" @changed="load({ silent: true })" />

    <FinanceBudgetForm v-if="editing !== null && data" :key="editing" :month="month" :category-id="editing" :budgets="data.budgets" :categories="data.categories" @saved="saved" @close="editing = null" />
  </div>
</template>
