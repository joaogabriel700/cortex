<script setup lang="ts">
import { ArrowLeftRight, ChevronRight, CreditCard, TrendingUp, Funnel, Plus, X } from '@lucide/vue'

const { t, locale } = useI18n()
const api = useApi()
const { user } = useSessionState()
const { show } = useToast()

useHead({ title: () => t('finance.statement') })

const today = computed(() => todayIn(user.value?.timezone))
const blank = (): StatementFilters => ({ period: 'month', ...periodRange('month', today.value), account: '', category: '', kinds: [] })
const filters = reactive<StatementFilters>(blank())
const filtersOpen = ref(false)
const active = computed(() => countFilters(filters))

const inRange = (date: string) => !date || (date >= '1900-01-01' && date <= '2200-12-31')
const reversed = computed(() => !!filters.from && !!filters.to && filters.from > filters.to)
const statement = useStatement(filters, () => !reversed.value && inRange(filters.from) && inRange(filters.to))
const { cursor, loadingMore, moreFailed, never } = statement
const queue = useOutbox()
const waiting = computed(() => queue.pending.value.filter((op) => op.kind !== 'task_done'))
// A change waiting to be sent shows on its entry; a refused one does not.
const items = computed(() => {
  const changes = new Map(waiting.value.filter((op) => op.state === 'pending' && op.kind !== 'tx_create').map((op) => [op.recordId, op]))
  return statement.items.value.flatMap((item) => {
    const op = changes.get(item.id)
    return !op ? [item] : op.kind === 'tx_delete' ? [] : [{ ...item, ...(op.body as Partial<Transaction>) }]
  })
})

// Names, colors and options come from the complete lists, archived included.
const lookups = useResource(async () => {
  const [accounts, categories] = await Promise.all([
    api.request<AccountList>('GET', '/accounts', { query: { include_archived: true, history_points: 0 } }),
    api.request<{ data: Category[] }>('GET', '/categories', { query: { include_archived: true } }),
  ])
  return { accounts: accounts.data, categories: categories.data }
})
const accounts = computed(() => lookups.data.value?.accounts ?? [])
const categories = computed(() => lookups.data.value?.categories ?? [])
const accountById = computed(() => new Map(accounts.value.map((item) => [item.id, item])))
const categoryById = computed(() => new Map(categories.value.map((item) => [item.id, item])))

const status = computed(() => {
  const both = [statement.status.value, lookups.status.value]
  return both.includes('error') ? 'error' : both.includes('loading') ? 'loading' : 'ready'
})
function retry() {
  if (lookups.status.value !== 'ready') void lookups.load()
  void statement.load()
}
function refresh() {
  void lookups.load({ silent: true })
  return statement.load({ silent: true })
}

const period = computed({
  get: () => filters.period,
  set: (value: string) => {
    const chosen = value as Period
    // Custom dates start from the range that was on screen.
    const range = chosen === 'custom' ? { from: filters.from || periodRange('month', today.value).from, to: filters.to || today.value } : periodRange(chosen, today.value)
    Object.assign(filters, { period: chosen }, range)
  },
})
const clear = () => Object.assign(filters, blank())
function toggleKind(kind: TxKind) {
  filters.kinds = filters.kinds.includes(kind) ? filters.kinds.filter((item) => item !== kind) : [...filters.kinds, kind]
}

const periodOptions = computed(() => PERIODS.map((value) => ({ value, label: t(`periods.${value}`) })))
const accountOptions = computed(() => [
  { value: '', label: t('statement.allAccounts') },
  ...accounts.value.map((item) => ({ value: item.id, label: item.archived_at ? t('accounts.archivedOption', { name: item.name }) : item.name })),
])
const categoryGroups = computed(() =>
  (['expense', 'income'] as const).map((kind) => ({
    label: t(`kindsPlural.${kind}`),
    // Old records may use archived categories, so the filter offers all of them.
    options: categoryTree(categories.value, kind)
      .flatMap((node) => [node.category, ...node.children])
      .map((item) => ({ value: item.id, label: `${item.parent_id ? '   ↳ ' : ''}${categoryName(item, t)}` })),
  })),
)
const chosenHasChildren = computed(() => categories.value.some((item) => !!filters.category && item.parent_id === filters.category))

function row(record: Transaction) {
  const category = record.category_id ? categoryById.value.get(record.category_id) : undefined
  const transfer = record.kind === 'transfer'
  const look = category ? categoryLook(category) : { icon: 'none', color: '#9AA3BF' }
  const account = (id: string | null) => (id ? (accountById.value.get(id)?.name ?? '') : '')
  // Made on other screens: here they are only listed and deleted.
  const invest = record.kind === 'investment_in' || record.kind === 'investment_out'
  const payment = record.kind === 'card_payment' || invest
  const categoryLabel = category ? categoryName(category, t) : t('statement.noCategory')
  const title = record.description || (transfer || payment ? t(`kinds.${record.kind}`) : categoryLabel)
  const sign = record.kind === 'income' || record.kind === 'investment_out' ? '+ ' : record.kind === 'expense' || payment ? '− ' : ''
  const currency = accountById.value.get(record.account_id ?? '')?.currency ?? 'BRL'
  const amount = formatMoney(record.amount_cents, locale.value, currency)

  return {
    record,
    title,
    amount,
    value: `${sign}${amount}`,
    meta: transfer ? `${account(record.account_id)} → ${account(record.counter_account_id)}` : payment ? account(record.account_id) : `${categoryLabel} · ${account(record.account_id)}`,
    icon: transfer ? ArrowLeftRight : invest ? TrendingUp : payment ? CreditCard : categoryIcon(look.icon),
    color: transfer || payment ? 'var(--info)' : look.color,
    label: t('statement.rowLabel', { kind: t(`kinds.${record.kind}`), title, amount, date: formatDate(record.occurred_on, locale.value) }),
  }
}

// Grouped by day, in the order the API sends: newest first.
const days = computed(() => {
  const groups: { date: string; rows: ReturnType<typeof row>[] }[] = []
  for (const record of items.value) {
    let group = groups.at(-1)
    if (group?.date !== record.occurred_on) groups.push((group = { date: record.occurred_on, rows: [] }))
    group.rows.push(row(record))
  }
  return groups
})

const isManual = (record: Transaction) => (TX_KINDS as readonly string[]).includes(record.kind)

const editor = useEditor<Transaction>()
const { editing } = editor
// Asked before the lists arrived (the command palette): opens when they do.
let asked = false
function create() {
  if (lookups.status.value === 'ready') editor.open()
  else asked = true
}
watch(() => lookups.status.value, (status) => {
  if (status === 'ready' && asked) {
    asked = false
    editor.open()
  }
})
useFabAction(create)

async function saved() {
  editor.close()
  await refresh()
}

async function reopen() {
  const id = editing.value?.record?.id
  editor.close()
  await lookups.load({ silent: true })
  try {
    if (id) editor.open((await api.request<{ data: Transaction }>('GET', apiPath`/transactions/${id}`)).data)
  } catch (error) {
    show(t(`errors.${describeFailure(error).key}`), { tone: 'danger' })
  }
  await statement.load({ silent: true })
}

const deleting = shallowRef<Transaction | null>(null)
const removing = ref(false)
function askDelete(record: Transaction) {
  editor.close()
  deleting.value = record
}

// Asks first and offers no undo: the API cannot recreate the same id.
async function confirmDelete() {
  const record = deleting.value
  if (!record || removing.value) return
  removing.value = true
  try {
    const result = await queue.write({
      kind: 'tx_delete', recordId: record.id, method: 'DELETE', path: apiPath`/transactions/${record.id}`,
      version: record.sync_version, label: { title: record.description || t(`kinds.${record.kind}`), cents: record.amount_cents, date: record.occurred_on },
    })
    show(t(result === 'queued' ? 'offline.kept' : 'statement.deleted'), { tone: 'info' })
  } catch (error) {
    show(t(`errors.${describeFailure(error).key}`), { tone: 'danger' })
  }
  removing.value = false
  deleting.value = null
  await refresh()
}
</script>

<template>
  <div>
    <FinancePageHead :title="t('finance.statement')" :text="t('statement.subtitle')" :action="t('statement.new')" :disabled="lookups.status.value !== 'ready'" @create="create" />

    <div class="filter-bar">
      <UiButton size="sm" class="filter-btn-m" aria-controls="filters" :aria-expanded="filtersOpen" @press="filtersOpen = !filtersOpen">
        <Funnel aria-hidden="true" />{{ active ? t('statement.filtersCount', { count: active }) : t('statement.filters') }}
      </UiButton>
      <span aria-live="polite">{{ t(`periods.${filters.period}`) }}<template v-if="active"> · {{ t('statement.activeFilters', { count: active }, active) }}</template></span>
      <UiButton v-if="active" variant="ghost" size="sm" @press="clear"><X aria-hidden="true" />{{ t('statement.clear') }}</UiButton>
    </div>

    <div id="filters" class="card filters-card" :class="filtersOpen && 'open'">
      <div class="filters">
        <UiSelect v-model="period" :label="t('statement.period')" :options="periodOptions" />
        <UiSelect v-model="filters.account" :label="t('statement.account')" :options="accountOptions" :hint="t('statement.accountHint')" />
        <UiSelect v-model="filters.category" :label="t('statement.category')" :options="[{ value: '', label: t('statement.allCategories') }]" :groups="categoryGroups" :hint="t(chosenHasChildren ? 'statement.withoutChildren' : 'statement.categoryHint')" :hint-warning="chosenHasChildren" />
        <div class="field">
          <span class="field-label" aria-hidden="true">{{ t('statement.type') }}</span>
          <div class="kinds" role="group" :aria-label="t('statement.type')">
            <button v-for="kind in TX_KINDS" :key="kind" type="button" class="chip pick" :aria-pressed="filters.kinds.includes(kind)" @click="toggleKind(kind)">{{ t(`kinds.${kind}`) }}</button>
          </div>
        </div>
        <div v-if="filters.period === 'custom'" class="custom">
          <UiField v-model="filters.from" type="date" :label="t('statement.from')" />
          <UiField v-model="filters.to" type="date" :label="t('statement.to')" :error="reversed ? t('statement.reversed') : undefined" />
        </div>
      </div>
    </div>

    <OfflineList v-if="waiting.length" :ops="waiting" class="statement-waiting" />

    <div class="statement-body">
      <UiSkeleton v-if="status === 'loading'" />
      <UiLoadError v-else-if="status === 'error'" @retry="retry" />
      <UiState v-else-if="!items.length && never" :title="t('statement.emptyTitle')" :text="t('statement.emptyText')">
        <UiButton variant="primary" @press="create"><Plus aria-hidden="true" />{{ t('statement.new') }}</UiButton>
      </UiState>
      <UiState v-else-if="!items.length" :title="t('statement.noMatchTitle')" :text="t('statement.noMatchText')">
        <UiButton v-if="active" @press="clear">{{ t('statement.clear') }}</UiButton>
        <UiButton v-else variant="primary" @press="create"><Plus aria-hidden="true" />{{ t('statement.new') }}</UiButton>
      </UiState>
      <div v-else class="card statement-card">
        <template v-for="day in days" :key="day.date">
          <h2 class="day-head t-eyebrow">{{ formatDayHeading(day.date, locale) }}</h2>
          <button v-for="item in day.rows" :key="item.record.id" type="button" class="entity" :aria-label="item.label" @click="isManual(item.record) ? editor.open(item.record) : askDelete(item.record)">
            <span class="ico" :style="{ '--c': item.color }"><component :is="item.icon" aria-hidden="true" /></span>
            <span class="grow">
              <span class="name entry-title">{{ item.title }}</span>
              <span class="meta entry-meta">{{ item.meta }}</span>
            </span>
            <span class="val num" :class="item.record.kind === 'income' && 'pos'">{{ item.value }}</span>
            <ChevronRight class="chevron" aria-hidden="true" />
          </button>
        </template>
        <div v-if="cursor" class="more">
          <p v-if="moreFailed" class="neg" role="alert">{{ t('statement.moreFailed') }}</p>
          <UiButton :loading="loadingMore" @press="statement.more()">{{ t('statement.loadMore') }}</UiButton>
        </div>
      </div>
    </div>

    <FinanceTransactionForm
      v-if="editing"
      :key="editing.key"
      :record="editing.record"
      :accounts="accounts"
      :categories="categories"
      :today="today"
      @saved="saved"
      @close="editor.close()"
      @reload="reopen"
      @delete="askDelete(editing.record!)"
    />
    <UiConfirm v-if="deleting" :title="t('statement.deleteTitle')" :confirm="t('common.delete')" danger :busy="removing" @confirm="confirmDelete" @cancel="deleting = null">
      <p><b>{{ row(deleting).title }}</b> · {{ row(deleting).amount }} · {{ formatDate(deleting.occurred_on, locale) }}.</p>
      <p>{{ t(deleting.kind === 'transfer' ? 'statement.deleteTransfer' : 'statement.deleteSingle') }}</p>
    </UiConfirm>
  </div>
</template>
