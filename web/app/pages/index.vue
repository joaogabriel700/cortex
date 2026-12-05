<script setup lang="ts">
import { ArrowLeftRight, ArrowUpRight, CreditCard } from '@lucide/vue'

interface Bill {
  source: 'recurrence' | 'card_invoice'
  id: string
  due_on: string
  amount_cents: number
  currency: string
  kind: 'expense' | 'transfer' | 'investment_in' | 'card_invoice'
  title: string
  card_id: string | null
  days_until_due: number
}

interface Today {
  today: string
  currency: string
  blocks: {
    month_summary: { data: MonthView['totals'] }
    upcoming_bills: { data: { items: Bill[]; totals: { currency: string; cents: number }[] } }
    tasks_and_habits: { data: Pick<Day, 'routines' | 'tasks'> }
    interviews: { data: Interview[] }
    study_reviews: { data: { id: string; title: string; review_on: string }[] }
    focus_goal: { data: Goal | null }
  }
}

const { t, locale } = useI18n()
const api = useApi()
const { status: session } = useSessionState()

useHead({ title: () => t('nav.today') })

const { data, status, load } = useResource(async () => (await api.request<{ data: Today }>('GET', '/today')).data)

const actions = useTaskActions(() => load({ silent: true }))
const { busy } = actions
const dayTasks = computed(() => data.value?.blocks.tasks_and_habits.data)
const interviews = computed(() => data.value?.blocks.interviews.data ?? [])
const reviews = computed(() => data.value?.blocks.study_reviews.data ?? [])
const focus = computed(() => data.value?.blocks.focus_goal?.data ?? null)

const money = (cents: number, currency = data.value?.currency ?? 'BRL') => formatMoney(cents, locale.value, currency)
const summary = computed(() => data.value?.blocks.month_summary.data)
const bills = computed(() => data.value?.blocks.upcoming_bills.data)
const ICONS = { expense: ArrowUpRight, transfer: ArrowLeftRight, investment_in: ArrowUpRight, card_invoice: CreditCard }

const when = (days: number) =>
  days < 0 ? t('today.late', { days: -days }) : days === 0 ? t('today.dueToday') : t('today.inDays', { days })
// A card invoice is paid on the cards screen; a recurrence is confirmed on its own screen.
const target = (bill: Bill) =>
  bill.source === 'card_invoice' ? { path: '/financas/cartoes', query: { cartao: bill.card_id! } } : { path: '/financas/recorrentes', query: { mes: bill.due_on.slice(0, 7) } }
const billName = (bill: Bill) =>
  bill.source === 'card_invoice' ? t('today.invoice', { name: bill.title }) : bill.title || t(`kinds.${bill.kind}`)
</script>

<template>
  <div v-if="session === 'in'">
    <h1 class="t-h1">{{ t('nav.today') }}</h1>

    <UiSkeleton v-if="status === 'loading'" />
    <UiLoadError v-else-if="status === 'error' || !summary || !bills" @retry="load()" />
    <template v-else>
      <template v-if="dayTasks && data">
        <h2 class="t-h3 section-title">{{ t('today.tasks') }} · {{ t('tasks.progress', dayProgress(dayTasks)) }}</h2>
        <div class="card">
          <TasksItems compact :routines="dayTasks.routines" :tasks="dayTasks.tasks" :date="data.today" :today="data.today" :busy="busy"
            @mark="(task, done) => actions.mark(task, data!.today, done)" @reschedule="(task, to) => actions.change(task, { due_on: to })"
            @discard="actions.discard" />
          <p v-if="!dayTasks.routines.length && !dayTasks.tasks.length" class="muted">{{ t('tasks.emptyDay') }}</p>
          <NuxtLink to="/tarefas">{{ t('today.seeTasks') }}</NuxtLink>
        </div>
      </template>

      <h2 class="t-h3 section-title">{{ t('today.focusGoal') }}</h2>
      <div class="card">
        <template v-if="focus">
          <div class="name">{{ focus.name }}</div>
          <div class="bar" role="progressbar" :aria-label="focus.name" :aria-valuenow="focus.progress.percent" aria-valuemin="0" aria-valuemax="100"><i :style="{ width: `${focus.progress.percent}%` }" /></div>
          <p class="meta">
            <b>{{ focus.progress.percent }}%</b>
            <template v-for="part in focus.progress.parts" :key="part.type">
              · {{ part.type === 'money' ? t('goals.partMoney', { saved: money(part.done, focus.currency), target: money(part.total, focus.currency) }) : t(`goals.parts.${part.type}`, { done: part.done, total: part.total }) }}
            </template>
            <template v-if="!focus.progress.parts.length"> · {{ t('goals.nothingLinked') }}</template>
            <template v-if="focus.target_date"> · {{ t('goals.until', { date: formatDate(focus.target_date, locale) }) }}</template>
          </p>
        </template>
        <p v-else class="muted">{{ t('today.noFocusGoal') }}</p>
        <NuxtLink to="/objetivos">{{ t('today.seeGoals') }}</NuxtLink>
      </div>

      <h2 class="t-h3 section-title">{{ t('today.interviews') }}</h2>
      <div class="card">
        <p v-if="!interviews.length" class="muted">{{ t('today.noInterviews') }}</p>
        <NuxtLink v-for="item in interviews" :key="`${item.id}|${item.interview_on}|${item.interview_time}`" to="/carreira" class="entity bill">
          <span class="grow">
            <span class="name">{{ item.company }}<template v-if="item.role"> · {{ item.role }}</template></span>
            <span class="meta entry-meta">{{ formatDate(item.interview_on, locale) }}<template v-if="item.interview_time"> · {{ item.interview_time }}</template></span>
          </span>
        </NuxtLink>
      </div>

      <h2 class="t-h3 section-title">{{ t('today.reviews') }}</h2>
      <div class="card">
        <p v-if="!reviews.length" class="muted">{{ t('studies.nothingDueTitle') }}</p>
        <NuxtLink v-for="item in reviews.slice(0, 5)" :key="item.id" :to="{ path: '/estudos', query: { conceito: item.id } }" class="entity bill">
          <span class="grow"><span class="name">{{ item.title }}</span></span>
        </NuxtLink>
        <NuxtLink to="/estudos">{{ reviews.length > 5 ? t('today.allReviews', { count: reviews.length }) : t('today.seeStudies') }}</NuxtLink>
      </div>

      <h2 class="t-h3 section-title">{{ t('today.summary') }}</h2>
      <UiCard glow class="total-card">
        <div class="two">
          <div v-for="kind in (['expense', 'income'] as const)" :key="kind">
            <span class="t-eyebrow">{{ t(`kindsPlural.${kind}`) }}</span>
            <div class="num total-value"><UiCountUp :cents="summary[`${kind}_actual_cents`]" :currency="data?.currency" /></div>
            <small class="muted">{{ t('planning.ofPlanned', { amount: money(summary[`${kind}_planned_cents`]) }) }}</small>
          </div>
        </div>
        <NuxtLink to="/financas">{{ t('today.seeMonth') }}</NuxtLink>
      </UiCard>

      <h2 class="t-h3 section-title">{{ t('today.bills') }}</h2>
      <UiState v-if="!bills.items.length" :title="t('today.noBillsTitle')" :text="t('today.noBillsText')" />
      <template v-else>
        <p v-for="total in bills.totals" :key="total.currency" class="muted">{{ t('today.billsTotal', { amount: money(total.cents, total.currency) }) }}</p>
        <ul class="card entity-list" role="list">
          <li v-for="bill in bills.items" :key="bill.id">
            <NuxtLink :to="target(bill)" class="entity bill">
              <span class="ico"><component :is="ICONS[bill.kind]" aria-hidden="true" /></span>
              <span class="grow">
                <span class="name">{{ billName(bill) }}
                  <span v-if="bill.days_until_due < 0" class="badge badge-danger">{{ t('recurrences.status.late') }}</span>
                </span>
                <span class="meta entry-meta">{{ formatDate(bill.due_on, locale) }} · {{ when(bill.days_until_due) }}</span>
              </span>
              <span class="val num">{{ money(bill.amount_cents, bill.currency) }}</span>
            </NuxtLink>
          </li>
        </ul>
      </template>

    </template>
  </div>
</template>
