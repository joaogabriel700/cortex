<script setup lang="ts">
import { ChevronRight, CreditCard, Pencil, Plus, ShoppingBag } from '@lucide/vue'

const { t, locale } = useI18n()
const api = useApi()
const online = useOnline()
const route = useRoute()
const { user } = useSessionState()

useHead({ title: () => t('finance.cards') })

const today = computed(() => todayIn(user.value?.timezone))

const { data, status, load } = useResource(async () => {
  const [cards, accounts, categories] = await Promise.all([
    api.request<{ data: CardSummary[] }>('GET', '/cards', { query: { include_archived: true } }),
    api.request<AccountList>('GET', '/accounts', { query: { include_archived: true, history_points: 0 } }),
    api.request<{ data: Category[] }>('GET', '/categories', { query: { include_archived: true } }),
  ])
  return { cards: cards.data, accounts: accounts.data, categories: categories.data }
})
const cards = computed(() => data.value?.cards ?? [])

// ---------------------------------------------------------------- invoices of one card
const chosen = ref<string | null>(null)
const invoices = shallowRef<Invoice[]>([])
const invoicesFailed = ref(false)
const chosenCard = computed(() => cards.value.find((item) => item.id === chosen.value) ?? null)

async function loadInvoices() {
  const id = chosen.value
  if (!id) return
  invoicesFailed.value = false
  try {
    const list = (await api.request<{ data: Invoice[] }>('GET', apiPath`/cards/${id}/invoices`)).data
    if (chosen.value === id) invoices.value = visibleInvoices(list)
  } catch {
    invoicesFailed.value = true
  }
}
watch(chosen, () => {
  invoices.value = []
  void loadInvoices()
})
// The first card opens by itself; "Hoje" links to one with ?cartao=.
watch(cards, (list) => {
  // Also after the chosen card was deleted.
  if (!list.some((item) => item.id === chosen.value)) chosen.value = list.find((item) => item.id === route.query.cartao)?.id ?? list[0]?.id ?? null
})

const editor = useEditor<CardSummary>()
const { editing } = editor
useFabAction(() => editor.open())
const buying = shallowRef<CardSummary | null>(null)
const viewing = ref<string | null>(null)

async function refresh() {
  await Promise.all([load({ silent: true }), loadInvoices()])
}

async function saved() {
  editor.close()
  buying.value = null
  await refresh()
}

async function reopen() {
  const id = editing.value?.record?.id
  editor.close()
  await refresh()
  const fresh = cards.value.find((item) => item.id === id)
  if (fresh) editor.open(fresh)
}

const money = (cents: number, currency = 'BRL') => formatMoney(cents, locale.value, currency)
const month = (reference: string) => monthName(reference, locale.value)
</script>

<template>
  <div>
    <FinancePageHead :title="t('finance.cards')" :text="t('cards.subtitle')" :action="t('cards.new')" :disabled="!online || status !== 'ready'" @create="editor.open()" />

    <UiSkeleton v-if="status === 'loading'" />
    <UiLoadError v-else-if="status === 'error'" @retry="load()" />
    <UiState v-else-if="!cards.length" :title="t('cards.emptyTitle')" :text="t('cards.emptyText')">
      <UiButton variant="primary" :disabled="!online" @press="editor.open()"><Plus aria-hidden="true" />{{ t('cards.new') }}</UiButton>
    </UiState>
    <template v-else>
      <ul class="card entity-list" role="list">
        <li v-for="card in cards" :key="card.id" class="entity" :class="[card.archived_at && 'archived', chosen === card.id && 'chosen']">
          <span class="ico"><CreditCard aria-hidden="true" /></span>
          <button type="button" class="grow plain" :aria-pressed="chosen === card.id" @click="chosen = card.id">
            <span class="name">
              {{ card.name }}<template v-if="card.last_four"> •••• {{ card.last_four }}</template>
              <span v-if="card.overdue.length" class="badge badge-danger">{{ t('cards.status.overdue') }}</span>
              <span v-if="card.archived_at" class="badge badge-neutral">{{ t('common.archivedBadge') }}</span>
            </span>
            <span class="meta">
              <template v-if="card.open_invoice">{{ t('cards.openInvoice', { amount: money(card.open_invoice.items_cents, card.currency), days: card.days_to_closing }) }}</template>
              <template v-else>{{ t('cards.days', { closing: card.closing_day, due: card.due_day }) }}</template>
              <template v-if="card.available_limit_cents !== null"> · {{ t('cards.available', { amount: money(card.available_limit_cents, card.currency) }) }}</template>
            </span>
          </button>
          <div class="acts">
            <UiButton v-if="!card.archived_at" variant="secondary" size="sm" :disabled="!online" :label="t('cards.newPurchase', { name: card.name })" @press="buying = card">
              <ShoppingBag aria-hidden="true" /><span class="hide-m">{{ t('cards.purchase') }}</span>
            </UiButton>
            <UiButton variant="ghost" size="sm" icon-only :label="t('common.editName', { name: card.name })" @press="editor.open(card)">
              <Pencil aria-hidden="true" />
            </UiButton>
          </div>
        </li>
      </ul>

      <template v-if="chosenCard">
        <h2 class="t-h3 section-title">{{ t('cards.invoicesOf', { name: chosenCard.name }) }}</h2>
        <UiLoadError v-if="invoicesFailed" @retry="loadInvoices" />
        <UiState v-else-if="!invoices.length" :title="t('cards.noInvoiceTitle')" :text="t('cards.noInvoiceText')" />
        <div v-else class="card">
          <button v-for="invoice in invoices" :key="invoice.id" type="button" class="entity row-button" @click="viewing = invoice.id">
            <span class="grow">
              <span class="name"><span class="month-text">{{ month(invoice.reference_month) }}</span>
                <span class="badge" :class="`badge-${INVOICE_TONE[invoice.status]}`">{{ t(`cards.status.${invoice.status}`) }}</span>
              </span>
              <span class="meta entry-meta">{{ t('cards.dueOn', { date: formatDate(invoice.due_date, locale) }) }}</span>
            </span>
            <span class="val num">{{ money(invoice.items_cents, chosenCard.currency) }}</span>
            <ChevronRight class="chevron" aria-hidden="true" />
          </button>
        </div>
      </template>
    </template>

    <FinanceCardForm v-if="editing && data" :key="editing.key" :record="editing.record" :accounts="data.accounts" @saved="saved" @close="editor.close()" @reload="reopen" />
    <FinancePurchaseForm v-if="buying && data" :key="buying.id" :card="buying" :categories="data.categories" :today="today" @saved="saved" @close="buying = null" />
    <FinanceInvoiceModal v-if="viewing && chosenCard && data" :key="viewing" :invoice-id="viewing" :card="chosenCard" :cards="cards" :categories="data.categories" :accounts="data.accounts" :today="today" @changed="refresh" @close="viewing = null" />
  </div>
</template>
