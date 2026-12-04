<script setup lang="ts">
import { ArrowDownLeft, ArrowLeftRight, ArrowUpRight, Check, ChevronLeft, ChevronRight, Pencil, Plus } from '@lucide/vue'

const { t, locale } = useI18n()
const api = useApi()
const online = useOnline()
const { user } = useSessionState()

useHead({ title: () => t('finance.recurrences') })

const today = computed(() => todayIn(user.value?.timezone))
// "Hoje" links to the month of a bill with ?mes=.
const asked = String(useRoute().query.mes ?? '')
const month = ref(/^\d{4}-(0[1-9]|1[0-2])$/.test(asked) ? asked : today.value.slice(0, 7))

const { data, status, load } = useResource(async () => {
  const [occurrences, recurrences, accounts, categories, cards] = await Promise.all([
    api.request<{ data: Occurrence[] }>('GET', '/recurrence-occurrences', { query: monthRange(month.value) }),
    api.request<{ data: Recurrence[] }>('GET', '/recurrences'),
    api.request<AccountList>('GET', '/accounts', { query: { include_archived: true, history_points: 0 } }),
    api.request<{ data: Category[] }>('GET', '/categories', { query: { include_archived: true } }),
    api.request<{ data: Card[] }>('GET', '/cards', { query: { include_archived: true } }),
  ])
  return { occurrences: occurrences.data, recurrences: recurrences.data, accounts: accounts.data, categories: categories.data, cards: cards.data }
})
const reload = () => load({ silent: true })
watch(month, () => load())

const occurrences = computed(() => data.value?.occurrences ?? [])
const recurrences = computed(() => data.value?.recurrences ?? [])
const totals = computed(() => monthTotals(occurrences.value))
const monthName = computed(() =>
  new Intl.DateTimeFormat(locale.value, { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(`${month.value}-15T12:00:00Z`)),
)
const accountName = (id: string | null) => data.value?.accounts.find((item) => item.id === id)?.name ?? ''

const ICONS = { income: ArrowDownLeft, expense: ArrowUpRight, transfer: ArrowLeftRight }
const money = (cents: number) => formatMoney(cents, locale.value, 'BRL')

function badge(item: Occurrence) {
  if (item.status === 'confirmed') return { key: 'paid', tone: 'success' }
  if (item.status === 'skipped') return { key: 'skipped', tone: 'neutral' }
  return item.due_on < today.value ? { key: 'late', tone: 'warning' } : { key: 'pending', tone: 'neutral' }
}

function rule(item: Recurrence) {
  const every = t(`recurrences.every.${item.frequency}`, { count: item.interval_count }, item.interval_count)
  const day = item.frequency === 'monthly' ? t('recurrences.onDay', { day: item.day_of_month }) : ''
  const ended = item.end_date ? t('recurrences.until', { date: formatDate(item.end_date, locale.value) }) : ''
  const source = item.card_id ? (data.value?.cards.find((card) => card.id === item.card_id)?.name ?? '') : accountName(item.account_id)
  return [every, day, ended, source].filter(Boolean).join(' · ')
}

const editor = useEditor<Recurrence>()
const { editing } = editor
useFabAction(() => editor.open())
const confirming = shallowRef<Occurrence | null>(null)

async function saved() {
  editor.close()
  confirming.value = null
  await reload()
}

const { show } = useToast()
const skipping = ref('')
async function setSkipped(item: Occurrence, skip: boolean) {
  if (skipping.value) return
  skipping.value = item.id
  try {
    await api.request('PUT', apiPath`/recurrence-occurrences/${item.id}`, {
      body: { due_on: item.due_on, amount_cents: item.amount_cents, skipped_at: skip ? new Date().toISOString() : null },
      version: item.sync_version,
    })
    show(t(skip ? 'recurrences.skippedDone' : 'recurrences.resumedDone'), { tone: 'info' })
  } catch (error) {
    show(t(`errors.${describeFailure(error).key}`), { tone: 'danger' })
  }
  skipping.value = ''
  await reload()
}

// Reschedule one date only; the recurrence keeps its day.
const moving = shallowRef<Occurrence | null>(null)
const movingOpen = computed({ get: () => !!moving.value, set: (value) => { if (!value) moving.value = null } })
const movedTo = ref('')
function askMove(item: Occurrence) {
  movedTo.value = item.due_on
  moving.value = item
}
async function move() {
  const item = moving.value
  if (!item || !movedTo.value || skipping.value) return
  skipping.value = item.id
  try {
    await api.request('PUT', apiPath`/recurrence-occurrences/${item.id}`, {
      body: { due_on: movedTo.value, amount_cents: item.amount_cents, skipped_at: null },
      version: item.sync_version,
    })
    moving.value = null
    show(t('recurrences.movedDone', { date: formatDate(movedTo.value, locale.value) }), { tone: 'info' })
  } catch (error) {
    show(t(`errors.${describeFailure(error).key}`), { tone: 'danger' })
  }
  skipping.value = ''
  await reload()
}

async function reopen() {
  const id = editing.value?.record?.id
  editor.close()
  confirming.value = null
  await reload()
  const fresh = recurrences.value.find((item) => item.id === id)
  if (fresh) editor.open(fresh)
}
</script>

<template>
  <div>
    <FinancePageHead :title="t('finance.recurrences')" :text="t('recurrences.subtitle')" :action="t('recurrences.new')" :disabled="!online || status !== 'ready'" @create="editor.open()" />

    <div class="toolbar">
      <UiButton variant="ghost" size="sm" icon-only :label="t('recurrences.previousMonth')" @press="month = shiftMonth(month, -1)"><ChevronLeft aria-hidden="true" /></UiButton>
      <b class="month-name" aria-live="polite">{{ monthName }}</b>
      <UiButton variant="ghost" size="sm" icon-only :label="t('recurrences.nextMonth')" @press="month = shiftMonth(month, 1)"><ChevronRight aria-hidden="true" /></UiButton>
    </div>

    <UiSkeleton v-if="status === 'loading'" />
    <UiLoadError v-else-if="status === 'error'" @retry="load()" />
    <UiState v-else-if="!recurrences.length" :title="t('recurrences.emptyTitle')" :text="t('recurrences.emptyText')">
      <UiButton variant="primary" :disabled="!online" @press="editor.open()"><Plus aria-hidden="true" />{{ t('recurrences.new') }}</UiButton>
    </UiState>
    <template v-else>
      <UiCard glow class="total-card">
        <div class="two">
          <div v-for="kind in (['expense', 'income'] as const)" :key="kind">
            <span class="t-eyebrow">{{ t(`recurrences.expected.${kind}`) }}</span>
            <div class="num total-value">{{ money(totals[kind].expected) }}</div>
            <small class="muted">{{ t(`recurrences.done.${kind}`, { amount: money(totals[kind].paid) }) }}</small>
          </div>
        </div>
      </UiCard>

      <h2 class="t-h3 section-title">{{ t('recurrences.ofMonth') }}</h2>
      <UiState v-if="!occurrences.length" :title="t('recurrences.noneTitle')" :text="t('recurrences.noneText')" />
      <ul v-else class="card entity-list" role="list">
        <li v-for="item in occurrences" :key="item.id" class="entity">
          <span class="ico"><component :is="ICONS[item.kind]" aria-hidden="true" /></span>
          <div class="grow">
            <div class="name">
              {{ item.description || t(`kinds.${item.kind}`) }}
              <span class="badge" :class="`badge-${badge(item).tone}`">{{ t(`recurrences.status.${badge(item).key}`) }}</span>
            </div>
            <div class="meta">
              {{ formatDate(item.due_on, locale) }}
              <template v-if="item.record"> · {{ t('recurrences.paidOn', { date: formatDate(item.record.paid_on, locale) }) }}</template>
            </div>
          </div>
          <div class="val num">{{ money(item.record?.amount_cents ?? item.amount_cents) }}</div>
          <div class="acts">
            <UiButton v-if="item.status === 'pending'" variant="ghost" size="sm" :disabled="!online || !!skipping" :label="t('recurrences.skipName', { name: item.description || t(`kinds.${item.kind}`) })" @press="setSkipped(item, true)">
              {{ t('recurrences.skip') }}
            </UiButton>
            <UiButton v-if="item.status === 'skipped'" variant="ghost" size="sm" :disabled="!online || !!skipping" @press="setSkipped(item, false)">
              {{ t('recurrences.resume') }}
            </UiButton>
            <UiButton v-if="item.status === 'pending'" variant="ghost" size="sm" :disabled="!online || !!skipping" :label="t('recurrences.moveName', { name: item.description || t(`kinds.${item.kind}`) })" @press="askMove(item)">
              {{ t('recurrences.move') }}
            </UiButton>
            <UiButton v-if="item.status === 'pending'" variant="secondary" size="sm" :disabled="!online" :label="t('recurrences.confirmName', { name: item.description || t(`kinds.${item.kind}`) })" @press="confirming = item">
              <Check aria-hidden="true" /><span class="hide-m">{{ t('recurrences.confirm') }}</span>
            </UiButton>
          </div>
        </li>
      </ul>

      <h2 class="t-h3 section-title">{{ t('recurrences.all') }}</h2>
      <ul class="card entity-list" role="list">
        <li v-for="item in recurrences" :key="item.id" class="entity" :class="item.end_date && item.end_date < today && 'archived'">
          <span class="ico"><component :is="ICONS[item.kind]" aria-hidden="true" /></span>
          <div class="grow">
            <div class="name">{{ item.description || t(`kinds.${item.kind}`) }}</div>
            <div class="meta">{{ rule(item) }}</div>
          </div>
          <div class="val num">{{ money(item.amount_cents) }}</div>
          <div class="acts">
            <UiButton variant="ghost" size="sm" icon-only :label="t('common.editName', { name: item.description || t(`kinds.${item.kind}`) })" @press="editor.open(item)">
              <Pencil aria-hidden="true" />
            </UiButton>
          </div>
        </li>
      </ul>
    </template>

    <FinanceRecurrenceForm
      v-if="editing && data"
      :key="editing.key"
      :record="editing.record"
      :accounts="data.accounts"
      :cards="data.cards"
      :categories="data.categories"
      :today="today"
      @saved="saved"
      @close="editor.close()"
      @reload="reopen"
    />
    <FinanceConfirmOccurrenceForm
      v-if="confirming && data"
      :key="confirming.id"
      :occurrence="confirming"
      :accounts="data.accounts"
      :today="today"
      @saved="saved"
      @close="confirming = null"
      @reload="reopen"
    />
    <UiModal v-if="moving" v-model:open="movingOpen" :title="t('recurrences.moveTitle')">
      <form class="form" novalidate @submit.prevent="move">
        <p class="muted">{{ moving.description || t(`kinds.${moving.kind}`) }} · {{ t('recurrences.moveHint') }}</p>
        <UiField v-model="movedTo" type="date" :label="t('recurrences.newDate')" />
        <div class="modal-foot">
          <UiButton variant="ghost" @press="moving = null">{{ t('common.cancel') }}</UiButton>
          <UiButton type="submit" variant="primary" :loading="!!skipping" :disabled="!online || !movedTo">{{ t('common.save') }}</UiButton>
        </div>
      </form>
    </UiModal>
  </div>
</template>
