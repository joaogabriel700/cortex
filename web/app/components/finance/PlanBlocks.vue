<script setup lang="ts">
import { Link2, Pencil, Plus, Unlink } from '@lucide/vue'

type Kind = 'income' | 'expense' | 'investment_in'
interface Item {
  id: string
  plan_id: string
  kind: Kind
  description: string
  amount_cents: number
  category_id: string | null
  investment_product_id: string | null
  sort_order: number
  sync_version: number
  fulfilled: boolean
}
interface PlanData {
  plan: { id: string; opening_available_cents: number | null; note: string | null; sync_version: number } | null
  items: Item[]
  summary: {
    opening_available_cents: number | null
    opening_source: 'informed' | 'accounts' | 'previous_month'
    income_planned_cents: number
    expense_planned_cents: number
    investment_planned_cents: number
    investment_actual_cents: number
    card_carried_cents: number
    card_prepaid_cents: number
    card_overdue_open_cents: number
    planned_leftover_cents: number | null
    investments: { product_id: string | null; name: string | null; planned_cents: number; contributed_cents: number }[]
  }
}

const props = defineProps<{ month: string; categories: Category[] }>()
const emit = defineEmits<{ changed: [] }>()

const { t, locale } = useI18n()
const { show } = useToast()
const api = useApi()
const online = useOnline()
const { userId } = useSessionState()
const { busy, failure, message, run, check, reset } = useSubmit()

const { data, status, load } = useResource(async () => {
  const [plan, products] = await Promise.all([
    api.request<{ data: PlanData }>('GET', apiPath`/monthly-plans/${props.month}`),
    api.request<{ data: { id: string; name: string }[] }>('GET', '/investment-products', { query: { include_archived: false } }),
  ])
  return { ...plan.data, products: products.data }
})
const money = (cents: number) => formatMoney(cents, locale.value, 'BRL')

const groups = computed(() => [
  { key: 'items', title: t('plan.items'), list: (data.value?.items ?? []).filter((item) => item.kind !== 'investment_in') },
  { key: 'investments', title: t('plan.investments'), list: (data.value?.items ?? []).filter((item) => item.kind === 'investment_in') },
])

const lines = computed(() => {
  const s = data.value?.summary
  if (!s) return []
  return [
    { label: t(`plan.opening.${s.opening_source}`), cents: s.opening_available_cents },
    { label: t('plan.incomePlanned'), cents: s.income_planned_cents },
    { label: t('plan.expensePlanned'), cents: -s.expense_planned_cents },
    { label: t('plan.investmentPlanned'), cents: -s.investment_planned_cents },
    ...(s.card_carried_cents ? [{ label: t('plan.carried'), cents: -s.card_carried_cents }] : []),
    ...(s.card_prepaid_cents ? [{ label: t('plan.prepaid'), cents: s.card_prepaid_cents }] : []),
  ]
})

async function refresh() {
  await load({ silent: true })
  emit('changed')
}

// ---------------------------------------------------------------- plan row
const planId = () => uuidv5(`plan|${userId.value}|${props.month}-01|BRL`)

async function savePlan(opening: number | null) {
  const stored = data.value!.plan
  const id = stored?.id ?? (await planId())
  await api.request('PUT', apiPath`/monthly-plans/${props.month}`, {
    body: { id, opening_available_cents: opening, note: stored?.note ?? null },
    ...(stored ? { version: stored.sync_version } : { onlyNew: true }),
  })
  return id
}

// ---------------------------------------------------------------- opening balance
const openingForm = ref<string | null>(null)

function editOpening() {
  reset()
  const stored = data.value?.plan?.opening_available_cents
  openingForm.value = stored === null || stored === undefined ? '' : `${stored < 0 ? '-' : ''}${centsToInput(Math.abs(stored), locale.value)}`
}

function saveOpening() {
  const text = (openingForm.value ?? '').trim()
  const parsed = text ? parseCents(text.replace(/^-/, ''), locale.value) : null
  if (!check({ opening_available_cents: !!text && parsed === null && 'money' })) return

  return run(async () => {
    await savePlan(parsed === null ? null : text.startsWith('-') ? -parsed : parsed)
    openingForm.value = null
    await refresh()
  })
}

// ---------------------------------------------------------------- fulfilment
interface Candidate {
  record_type: 'transaction' | 'card_purchase'
  record_id: string
  date: string
  description: string
  amount_cents: number
  record_sync_version: number
}
const linking = shallowRef<Item | null>(null)
const candidates = shallowRef<Candidate[] | null>(null)
const linkOpen = computed({ get: () => linking.value !== null, set: (value) => !value && (linking.value = null) })

async function startLink(item: Item) {
  reset()
  candidates.value = null
  linking.value = item
  await run(async () => {
    const found = (await api.request<{ data: Candidate[] }>('GET', apiPath`/monthly-plan-items/${item.id}/candidates`, { fresh: true })).data
    if (linking.value?.id === item.id) candidates.value = found
  })
}

function link(record: Candidate) {
  const item = linking.value
  if (!item) return

  return run(async () => {
    const { record_type, record_id, record_sync_version } = record
    await api.request('PUT', apiPath`/monthly-plan-items/${item.id}/fulfilment`, { body: { record_type, record_id, record_sync_version } })
    linking.value = null
    show(t('plan.linked'))
    await refresh()
  })
}

async function unlink(item: Item) {
  try {
    await api.request('DELETE', apiPath`/monthly-plan-items/${item.id}/fulfilment`)
    show(t('plan.unlinked'), { tone: 'info' })
  } catch (error) {
    show(t(`errors.${describeFailure(error).key}`), { tone: 'danger' })
  }
  await refresh()
}

// ---------------------------------------------------------------- items
const editing = shallowRef<Item | 'new' | null>(null)
const form = reactive({ kind: 'expense' as Kind, description: '', amount: '', category: '', product: '' })
// One id per form: sending again after a lost answer never adds twice.
let newId = ''

function openItem(item: Item | 'new', kind: Kind = 'expense') {
  reset()
  newId = uuidv7()
  const stored = item === 'new' ? null : item
  Object.assign(form, {
    kind: stored?.kind ?? kind,
    description: stored?.description ?? '',
    amount: stored ? centsToInput(stored.amount_cents, locale.value) : '',
    category: stored?.category_id ?? '',
    product: stored?.investment_product_id ?? '',
  })
  editing.value = item
}
watch(() => form.kind, () => {
  if (editing.value === 'new') form.category = ''
})

const modalOpen = computed({ get: () => editing.value !== null, set: (value) => !value && (editing.value = null) })
const kinds = computed(() => (['expense', 'income', 'investment_in'] as const).map((value) => ({ value, label: t(`plan.kinds.${value}`) })))
const categoryChoices = computed(() =>
  form.kind === 'investment_in' ? [] : [
    { value: '', label: t('statement.noCategory') },
    ...categoryOptions(props.categories, form.kind, (item) => categoryName(item, t), (editing.value !== 'new' && editing.value?.category_id) || ''),
  ],
)
const productChoices = computed(() => [{ value: '', label: t('plan.general') }, ...(data.value?.products ?? []).map((item) => ({ value: item.id, label: item.name }))])

function saveItem() {
  const stored = editing.value === 'new' ? null : editing.value
  const cents = parseCents(form.amount, locale.value)
  const valid = check({
    description: !form.description.trim() && 'required',
    amount_cents: cents === null ? 'money' : cents <= 0 && 'positive',
  })
  if (!valid || cents === null) return

  return run(async () => {
    const plan = stored?.plan_id ?? data.value!.plan?.id ?? (await savePlan(null))
    const body = {
      plan_id: plan, kind: form.kind, description: form.description.trim(), amount_cents: cents,
      category_id: form.kind === 'investment_in' ? null : form.category || null,
      investment_product_id: form.kind === 'investment_in' ? form.product || null : null,
      sort_order: stored?.sort_order ?? 0,
    }
    if (stored) await api.request('PUT', apiPath`/monthly-plan-items/${stored.id}`, { body, version: stored.sync_version })
    else await api.request('POST', '/monthly-plan-items', { body: { id: newId, ...body } })
    editing.value = null
    show(t('plan.saved'))
    await refresh()
  })
}

function removeItem() {
  const item = editing.value
  if (!item || item === 'new') return

  return run(async () => {
    await api.request('DELETE', apiPath`/monthly-plan-items/${item.id}`, { version: item.sync_version })
    editing.value = null
    await refresh()
  })
}
</script>

<template>
  <UiSkeleton v-if="status === 'loading'" />
  <UiLoadError v-else-if="status === 'error' || !data" @retry="load()" />
  <template v-else>
    <template v-for="group in groups" :key="group.key">
      <h2 class="t-h3 section-title">{{ group.title }}</h2>
      <div class="card">
        <template v-if="group.key === 'investments'">
          <p class="muted">{{ t('plan.investmentsHint') }}</p>
          <p><b>{{ t('planning.actualOfPlanned', { actual: money(data.summary.investment_actual_cents), planned: money(data.summary.investment_planned_cents) }) }}</b></p>
          <ul v-if="data.summary.investments.length" class="entity-list" role="list">
            <li v-for="row in data.summary.investments" :key="row.product_id ?? 'general'" class="entity">
              <div class="grow">
                <div class="name">{{ row.name ?? t('plan.general') }}</div>
                <div class="meta">{{ t('planning.actualOfPlanned', { actual: money(row.contributed_cents), planned: money(row.planned_cents) }) }}</div>
              </div>
            </li>
          </ul>
        </template>
        <ul v-if="group.list.length" class="entity-list" role="list">
          <li v-for="item in group.list" :key="item.id" class="entity">
            <div class="grow">
              <div class="name">{{ item.description }}</div>
              <div class="meta">{{ t(`plan.kinds.${item.kind}`) }}<template v-if="item.fulfilled"> · {{ t('plan.fulfilled') }}</template></div>
            </div>
            <div class="val num">{{ money(item.amount_cents) }}</div>
            <div class="acts">
              <UiButton v-if="item.fulfilled" variant="ghost" size="sm" icon-only :disabled="!online" :label="t('plan.unlinkItem', { name: item.description })" @press="unlink(item)"><Unlink aria-hidden="true" /></UiButton>
              <UiButton v-else variant="ghost" size="sm" icon-only :disabled="!online" :label="t('plan.linkItem', { name: item.description })" @press="startLink(item)"><Link2 aria-hidden="true" /></UiButton>
              <UiButton variant="ghost" size="sm" icon-only :disabled="!online" :label="t('plan.editItem', { name: item.description })" @press="openItem(item)"><Pencil aria-hidden="true" /></UiButton>
            </div>
          </li>
        </ul>
        <p v-else class="muted">{{ t('plan.noItems') }}</p>
        <UiButton variant="ghost" size="sm" :disabled="!online" @press="openItem('new', group.key === 'investments' ? 'investment_in' : 'expense')">
          <Plus aria-hidden="true" />{{ t(group.key === 'investments' ? 'plan.addInvestment' : 'plan.addItem') }}
        </UiButton>
      </div>
    </template>

    <h2 class="t-h3 section-title">{{ t('plan.leftover') }}</h2>
    <div class="card">
      <div v-for="line in lines" :key="line.label" class="plan-line">
        <span>{{ line.label }}</span><span class="num">{{ line.cents === null ? '—' : money(line.cents) }}</span>
      </div>
      <div class="plan-line total">
        <b>{{ t('plan.leftover') }}</b>
        <b class="num" :class="(data.summary.planned_leftover_cents ?? 0) < 0 && 'neg'">{{ data.summary.planned_leftover_cents === null ? '—' : money(data.summary.planned_leftover_cents) }}</b>
      </div>
      <p v-if="data.summary.card_overdue_open_cents" class="neg" role="alert">{{ t('plan.overdue', { amount: money(data.summary.card_overdue_open_cents) }) }}</p>
      <form v-if="openingForm !== null" class="form" novalidate @submit.prevent="saveOpening">
        <FinanceFormFailure :failure="failure" @reload="refresh" />
        <UiField v-model="openingForm" :label="t('plan.openingLabel')" :hint="t('plan.openingHint')" prefix="R$" inputmode="text" :error="message('opening_available_cents')" />
        <div class="modal-foot">
          <UiButton variant="ghost" :disabled="busy" @press="openingForm = null">{{ t('common.cancel') }}</UiButton>
          <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t('common.save') }}</UiButton>
        </div>
      </form>
      <UiButton v-else variant="ghost" size="sm" :disabled="!online" @press="editOpening"><Pencil aria-hidden="true" />{{ t('plan.informOpening') }}</UiButton>
    </div>

    <UiModal v-if="linking" v-model:open="linkOpen" :title="t('plan.linkItem', { name: linking.description })" :locked="busy">
      <FinanceFormFailure :failure="failure" />
      <p class="muted">{{ t('plan.linkHint') }}</p>
      <UiSkeleton v-if="!candidates && busy" />
      <p v-else-if="candidates && !candidates.length" class="muted">{{ t('plan.noCandidates') }}</p>
      <ul v-else-if="candidates" class="entity-list" role="list">
        <li v-for="record in candidates" :key="record.record_id" class="entity">
          <div class="grow">
            <div class="name">{{ record.description || t('statement.description') }}</div>
            <div class="meta">{{ formatDate(record.date, locale) }}<template v-if="record.record_type === 'card_purchase'"> · {{ t('plan.onCard') }}</template></div>
          </div>
          <div class="val num">{{ money(record.amount_cents) }}</div>
          <UiButton variant="ghost" size="sm" :disabled="busy || !online" @press="link(record)">{{ t('plan.link') }}</UiButton>
        </li>
      </ul>
    </UiModal>

    <UiModal v-if="editing !== null" v-model:open="modalOpen" :title="t(editing === 'new' ? 'plan.addItem' : 'plan.itemTitle')" :locked="busy">
      <form class="form" novalidate @submit.prevent="saveItem">
        <FinanceFormFailure :failure="failure" @reload="editing = null; refresh()" />
        <UiSelect v-if="editing === 'new'" v-model="form.kind" :label="t('plan.kind')" :options="kinds" />
        <UiField v-model="form.description" :label="t('statement.description')" :error="message('description')" />
        <UiField v-model="form.amount" :label="t('statement.amount')" prefix="R$" inputmode="decimal" :error="message('amount_cents')" />
        <UiSelect v-if="form.kind === 'investment_in'" v-model="form.product" :label="t('plan.product')" :options="productChoices" />
        <UiSelect v-else v-model="form.category" :label="t('statement.category')" :options="categoryChoices" />
        <div class="modal-foot">
          <UiButton v-if="editing !== 'new'" variant="danger" class="left" :disabled="busy || !online" @press="removeItem">{{ t('common.delete') }}</UiButton>
          <UiButton variant="ghost" :disabled="busy" @press="editing = null">{{ t('common.cancel') }}</UiButton>
          <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t('common.save') }}</UiButton>
        </div>
      </form>
    </UiModal>
  </template>
</template>
