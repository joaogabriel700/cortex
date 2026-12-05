<script setup lang="ts">
interface Result { final_cents: number; contributed_cents: number; interest_cents: number; months_to_target: number | null; points: { month: number; balance_cents: number; contributed_cents: number }[] }
interface Projection { saved_cents: number; target_cents: number; real_monthly_cents: number | null; monthly_cents: number; source: 'account' | 'investment' | 'manual'; months_to_target: number | null; reach_month: string | null }

const { t, locale } = useI18n()
const api = useApi()
const online = useOnline()
const { busy, failure, message, run, check } = useSubmit()
useHead({ title: () => t('finance.simulator') })

const form = reactive({ initial: '', monthly: '', rate: '', months: '120', goal: '' })
const result = shallowRef<Result | null>(null)
const projection = shallowRef<Projection | null>(null)
const money = (cents: number) => formatMoney(cents, locale.value)
const { data: goals } = useResource(async () => (await api.request<{ data: Goal[] }>('GET', '/goals')).data.filter((goal) => !goal.purchased_at && goal.target_cents !== null))
const goalOptions = computed(() => [{ value: '', label: t('simulator.free') }, ...(goals.value ?? []).map((goal) => ({ value: goal.id, label: goal.name }))])

/** "10,5" (% a year) to basis points, without float: whole and two decimals. */
function basisPoints(text: string): number | null {
  const found = /^(\d{1,3})(?:[.,](\d{1,2}))?$/.exec(text.trim() || '0')
  return found ? Number(found[1]) * 100 + Number((found[2] ?? '').padEnd(2, '0')) : null
}
const years = (months: number) => t('simulator.duration', { years: Math.floor(months / 12), months: months % 12 })

function simulate() {
  const initial = form.initial.trim() ? parseCents(form.initial, locale.value) : 0
  const monthly = form.monthly.trim() ? parseCents(form.monthly, locale.value) : 0
  const rate = basisPoints(form.rate)
  const valid = check({
    initial_cents: (initial === null || initial < 0) && 'money',
    monthly_cents: (monthly === null || monthly < 0) && 'money',
    annual_rate_bp: (rate === null || rate > 10000) && 'out_of_range',
    months: !/^\d{1,3}$/.test(form.months.trim()) || Number(form.months) < 1 || Number(form.months) > 600 ? 'out_of_range' : false,
  })
  if (!valid) return

  return run(async () => {
    const goal = (goals.value ?? []).find((item) => item.id === form.goal)
    if (goal) {
      projection.value = (await api.request<{ data: Projection }>('GET', apiPath`/goals/${goal.id}/projection`, {
        query: { annual_rate_bp: rate!, ...(form.monthly.trim() ? { monthly_cents: monthly! } : {}) },
        fresh: true,
      })).data
    } else projection.value = null
    result.value = (await api.request<{ data: Result }>('POST', '/simulations/compound', {
      body: { initial_cents: goal ? goal.current_cents : initial!, monthly_cents: projection.value?.monthly_cents ?? monthly!, annual_rate_bp: rate!, months: Number(form.months), target_cents: goal?.target_cents ?? null },
    })).data
  })
}
</script>

<template>
  <div>
    <h1 class="t-h1">{{ t('finance.simulator') }}</h1>
    <p class="muted">{{ t('simulator.subtitle') }}</p>
    <form class="card form" novalidate @submit.prevent="simulate">
      <FinanceFormFailure :failure="failure" />
      <UiSelect v-model="form.goal" :label="t('simulator.goal')" :options="goalOptions" />
      <div class="two">
        <UiField v-if="!form.goal" v-model="form.initial" :label="t('simulator.initial')" inputmode="decimal" :error="message('initial_cents')" />
        <UiField v-model="form.monthly" :label="t('simulator.monthly')" inputmode="decimal" :hint="form.goal ? t('simulator.monthlyHint') : undefined" :error="message('monthly_cents')" />
      </div>
      <div class="two">
        <UiField v-model="form.rate" :label="t('simulator.rate')" inputmode="decimal" :error="message('annual_rate_bp')" />
        <UiField v-model="form.months" :label="t('simulator.months')" inputmode="numeric" maxlength="3" :error="message('months')" />
      </div>
      <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t('simulator.run') }}</UiButton>
    </form>

    <div v-if="result" class="card section-title" role="status">
      <p v-if="projection">
        {{ t('simulator.pace', { saved: money(projection.saved_cents), target: money(projection.target_cents), monthly: money(projection.monthly_cents) }) }}
        <template v-if="projection.source !== 'manual' && projection.real_monthly_cents !== null"> {{ t('simulator.realPace', { amount: money(projection.real_monthly_cents) }) }}</template>
      </p>
      <p v-if="result.months_to_target !== null" class="t-h3">{{ t('simulator.reachIn', { time: years(result.months_to_target) }) }}</p>
      <p v-else-if="projection || form.goal" class="neg">{{ t('simulator.notReached') }}</p>
      <div class="two">
        <div><span class="t-eyebrow">{{ t('simulator.final') }}</span><div class="num total-value"><UiCountUp :cents="result.final_cents" currency="BRL" /></div></div>
        <div><span class="t-eyebrow">{{ t('simulator.interest') }}</span><div class="num total-value">{{ money(result.interest_cents) }}</div></div>
      </div>
      <p class="muted">{{ t('simulator.contributed', { amount: money(result.contributed_cents) }) }}</p>
      <ul class="entity-list" role="list">
        <li v-for="point in result.points" :key="point.month" class="entity">
          <span class="grow">{{ years(point.month) }}</span>
          <div class="bar grow" aria-hidden="true"><i :style="{ width: `${Math.min(100, Math.round((point.balance_cents * 100) / Math.max(1, result.final_cents)))}%` }" /></div>
          <span class="val num">{{ money(point.balance_cents) }}</span>
        </li>
      </ul>
    </div>
  </div>
</template>
