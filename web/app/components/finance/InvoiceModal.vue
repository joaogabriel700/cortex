<script setup lang="ts">
import { ApiError } from '~/utils/api-client'
import { CalendarDays, FastForward, Pencil, Trash2 } from '@lucide/vue'

const props = defineProps<{ invoiceId: string; card: Card; cards: Card[]; categories: Category[]; accounts: Account[]; today: string }>()
const emit = defineEmits<{ changed: []; close: [] }>()

const { t, locale } = useI18n()
const { show } = useToast()
const api = useApi()
const online = useOnline()
const { busy, failure, message, run, check, reset } = useSubmit()

const open = ref(true)
// Always from the server: a saved copy may not show a payment, and the payment id would change.
const { data, status, load } = useResource(async () =>
  (await api.request<{ data: InvoiceDetail }>('GET', apiPath`/card-invoices/${props.invoiceId}`, { fresh: true })).data,
)
const money = (cents: number) => formatMoney(cents, locale.value, props.card.currency)

watch(open, (value) => {
  if (!value) emit('close')
})

// ---------------------------------------------------------------- pay
const paying = ref(false)
let paymentId = ''
const paymentStorage = () => window.sessionStorage
const attempt = () =>
  paymentAttempt(paymentStorage, props.invoiceId, data.value!.payments.map((item) => item.id), uuidv7)
const forget = () => forgetPayment(paymentStorage, props.invoiceId)
const form = reactive({ amount: '', date: props.today, account: '' })
// Paying more than the invoice asks waits for a second press; any change asks again.
const excess = ref(0)
watch(form, () => (excess.value = 0))
const options = computed(() =>
  props.accounts.filter((item) => !item.archived_at && item.currency === props.card.currency).map((item) => ({ value: item.id, label: item.name })),
)

function startPayment() {
  reset()
  paymentId = attempt()
  const preferred = options.value.find((item) => item.value === props.card.default_payment_account_id)
  form.amount = centsToInput(data.value!.remaining_cents, locale.value)
  form.account = preferred?.value ?? options.value[0]?.value ?? ''
  excess.value = 0
  paying.value = true
}

function pay() {
  const cents = parseCents(form.amount, locale.value)
  const valid = check({
    amount_cents: cents === null ? 'money' : cents <= 0 && 'positive',
    occurred_on: !form.date && 'dateRequired',
    account_id: !form.account && 'accountRequired',
  })
  if (!valid || cents === null) return
  const over = overpayment(cents, data.value!.remaining_cents)
  if (over > 0 && excess.value !== over) {
    excess.value = over
    return
  }

  return run(async () => {
    try {
      await api.request('POST', '/transactions', {
        body: {
          id: paymentId, kind: 'card_payment', occurred_on: form.date, amount_cents: cents, description: '', notes: null,
          account_id: form.account, counter_account_id: null, counter_amount_cents: null, category_id: null,
          card_invoice_id: props.invoiceId, investment_product_id: null, recurrence_occurrence_id: null, plan_item_id: null,
        },
      })
    } catch (error) {
      // An earlier attempt may have arrived: the invoice tells.
      await load({ silent: true })
      if (!data.value?.payments.some((item) => item.id === paymentId)) {
        // Refused and not on the invoice: that id was used by a deleted payment.
        if (status.value === 'ready' && error instanceof ApiError && error.code === 'write_rejected') {
          forget()
          paymentId = attempt()
        }
        throw error
      }
      forget()
      paying.value = false
      show(t('cards.alreadyPaid'), { tone: 'info' })
      emit('changed')
      return
    }
    forget()
    show(t('cards.paid'))
    paying.value = false
    await load({ silent: true })
    emit('changed')
  })
}

// ---------------------------------------------------------------- delete a purchase or a payment
const removing = ref<string | null>(null)
// A removal that touches paid invoices waits for one more answer.
const paidRemoval = shallowRef<{ path: string; version: number; months: string[] } | null>(null)

async function erase(path: string, version: number, confirmed = false) {
  try {
    await api.request('DELETE', path, { version, query: confirmed ? { confirm_paid: 1 } : {} })
    show(t('cards.removed'), { tone: 'info' })
  } catch (error) {
    const months = paidInvoiceMonths(error)
    if (months) {
      paidRemoval.value = { path, version, months }
      return
    }
    show(t(`errors.${describeFailure(error).key}`), { tone: 'danger' })
  }
  paidRemoval.value = null
  await load({ silent: true })
  emit('changed')
}

/** The second press confirms: the whole purchase goes, in every invoice. */
async function remove(path: string, version: number, key: string) {
  if (removing.value !== key) {
    removing.value = key
    return
  }
  removing.value = null
  await erase(path, version)
}

// ---------------------------------------------------------------- edit a purchase
const editing = shallowRef<Purchase | null>(null)

async function edit(purchaseId: string) {
  try {
    editing.value = (await api.request<{ data: Purchase }>('GET', apiPath`/card-purchases/${purchaseId}`, { fresh: true })).data
  } catch (error) {
    show(t(`errors.${describeFailure(error).key}`), { tone: 'danger' })
  }
}

async function edited() {
  editing.value = null
  await load({ silent: true })
  emit('changed')
}

// ---------------------------------------------------------------- anticipate installments
const anticipating = shallowRef<InvoiceDetail['items'][number] | null>(null)
const anticipation = reactive({ count: '' })
// A paid invoice would change: the second press confirms.
const paidAnticipation = ref(false)
watch(anticipation, () => (paidAnticipation.value = false))

function startAnticipation(item: InvoiceDetail['items'][number]) {
  reset()
  anticipation.count = ''
  paidAnticipation.value = false
  anticipating.value = item
}

function anticipate() {
  const item = anticipating.value
  const text = anticipation.count.trim()
  const valid = check({ count: !!text && !/^[1-9]\d{0,2}$/.test(text) && 'out_of_range' })
  if (!valid || !item) return

  return run(async () => {
    try {
      await api.request('POST', apiPath`/card-purchases/${item.purchase_id}/anticipate`, {
        body: { count: text ? Number(text) : null },
        version: item.purchase_sync_version,
        query: paidAnticipation.value ? { confirm_paid: 1 } : {},
      })
    } catch (error) {
      if (error instanceof ApiError && error.code === 'paid_invoice_change') paidAnticipation.value = true
      if (error instanceof ApiError && error.status === 412) await load({ silent: true })
      throw error
    }
    show(t('cards.anticipated'))
    anticipating.value = null
    await load({ silent: true })
    emit('changed')
  })
}

// ---------------------------------------------------------------- dates of this invoice
const dating = ref(false)
const dates = reactive({ closing: '', due: '' })

function startDates() {
  reset()
  dates.closing = data.value!.closing_date
  dates.due = data.value!.due_date
  dating.value = true
}

function saveDates() {
  const valid = check({
    closing_date: !dates.closing && 'dateRequired',
    due_date: !dates.due ? 'dateRequired' : dates.due < dates.closing && 'out_of_range',
  })
  if (!valid) return

  return run(async () => {
    try {
      await api.request('PUT', apiPath`/card-invoices/${props.invoiceId}`, {
        body: { closing_date: dates.closing, due_date: dates.due },
        version: data.value!.sync_version,
      })
    } catch (error) {
      // Changed elsewhere: show what is there now, so the next try starts from it.
      if (error instanceof ApiError && error.status === 412) await load({ silent: true })
      throw error
    }
    show(t('cards.datesSaved'))
    dating.value = false
    await load({ silent: true })
    emit('changed')
  })
}
</script>

<template>
  <UiModal v-model:open="open" :title="t('cards.invoiceOf', { name: card.name })" :locked="busy">
    <UiSkeleton v-if="status === 'loading'" />
    <UiLoadError v-else-if="status === 'error' || !data" @retry="load()" />
    <template v-else>
      <p>
        <span class="badge" :class="`badge-${INVOICE_TONE[data.status]}`">{{ t(`cards.status.${data.status}`) }}</span>
        {{ t('cards.dates', { closing: formatDate(data.closing_date, locale), due: formatDate(data.due_date, locale) }) }}
      </p>
      <div class="two">
        <div><span class="t-eyebrow">{{ t('cards.invoiceTotal') }}</span><div class="t-h2 num">{{ money(data.items_cents) }}</div></div>
        <div><span class="t-eyebrow">{{ t('cards.toPay') }}</span><div class="t-h2 num">{{ money(data.remaining_cents) }}</div></div>
      </div>
      <p v-if="data.previous_balance_cents !== 0" class="muted">{{ t('cards.previous', { amount: money(data.previous_balance_cents) }) }}</p>

      <form v-if="dating" class="form" novalidate @submit.prevent="saveDates">
        <FinanceFormFailure :failure="failure" />
        <p class="muted">{{ t('cards.datesHint') }}</p>
        <div class="two">
          <UiField v-model="dates.closing" type="date" :label="t('cards.closingDate')" :error="message('closing_date')" />
          <UiField v-model="dates.due" type="date" :label="t('cards.dueDate')" :error="message('due_date')" />
        </div>
        <div class="modal-foot">
          <UiButton variant="ghost" :disabled="busy" @press="dating = false">{{ t('common.cancel') }}</UiButton>
          <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t('common.save') }}</UiButton>
        </div>
      </form>
      <UiButton v-else-if="!paying" variant="ghost" size="sm" :disabled="!online" @press="startDates"><CalendarDays aria-hidden="true" />{{ t('cards.adjustDates') }}</UiButton>

      <form v-if="paying" class="form" novalidate @submit.prevent="pay">
        <FinanceFormFailure :failure="failure" />
        <UiField v-model="form.amount" :label="t('statement.amount')" prefix="R$" inputmode="decimal" :error="message('amount_cents')" />
        <div class="two">
          <UiField v-model="form.date" type="date" :label="t('statement.date')" :error="message('occurred_on')" />
          <UiSelect v-model="form.account" :label="t('statement.account')" :options="options" :error="message('account_id')" />
        </div>
        <p v-if="excess" class="neg" role="alert">{{ t('cards.overpayWarning', { excess: money(excess), due: money(Math.max(0, data.remaining_cents)) }) }}</p>
        <div class="modal-foot">
          <UiButton variant="ghost" :disabled="busy" @press="paying = false">{{ t('common.cancel') }}</UiButton>
          <UiButton type="submit" :variant="excess ? 'danger' : 'primary'" :loading="busy" :disabled="!online">{{ t(excess ? 'cards.payAnyway' : 'cards.confirmPayment') }}</UiButton>
        </div>
      </form>
      <UiButton v-else-if="!dating && data.remaining_cents > 0" variant="primary" :disabled="!online" @press="startPayment">{{ t('cards.pay') }}</UiButton>

      <form v-if="anticipating" class="form" novalidate @submit.prevent="anticipate">
        <FinanceFormFailure :failure="failure" />
        <b>{{ t('cards.anticipateOf', { name: anticipating.description || t(`cards.kinds.${anticipating.kind}`) }) }}</b>
        <p class="muted">{{ t('cards.anticipateHint') }}</p>
        <UiField v-model="anticipation.count" inputmode="numeric" :label="t('cards.anticipateCount')" :error="message('count')" />
        <UiBanner v-if="paidAnticipation" tone="warning" role="alert">{{ t('cards.anticipatePaid') }}</UiBanner>
        <div class="modal-foot">
          <UiButton variant="ghost" :disabled="busy" @press="anticipating = null">{{ t('common.cancel') }}</UiButton>
          <UiButton type="submit" :variant="paidAnticipation ? 'danger' : 'primary'" :loading="busy" :disabled="!online">{{ t('cards.anticipate') }}</UiButton>
        </div>
      </form>

      <ul class="entity-list" role="list">
        <li v-for="item in data.items" :key="`${item.purchase_id}-${item.number}`" class="entity">
          <div class="grow">
            <div class="name">{{ item.description || t(`cards.kinds.${item.kind}`) }}</div>
            <div class="meta">
              {{ formatDate(item.purchased_on, locale) }}
              <template v-if="item.installment_count > 1"> · {{ item.number }}/{{ item.installment_count }}</template>
              <template v-if="item.recurring"> · {{ t('cards.recurring') }}</template>
            </div>
          </div>
          <div class="val num">{{ item.kind === 'refund' ? '− ' : '' }}{{ money(item.amount_cents) }}</div>
          <div class="acts">
            <UiButton v-if="item.kind === 'purchase' && item.number < item.installment_count" variant="ghost" size="sm" icon-only :disabled="!online" :label="t('cards.anticipate')" @press="startAnticipation(item)">
              <FastForward aria-hidden="true" />
            </UiButton>
            <UiButton variant="ghost" size="sm" icon-only :disabled="!online" :label="t('cards.editPurchase')" @press="edit(item.purchase_id)">
              <Pencil aria-hidden="true" />
            </UiButton>
            <UiButton variant="ghost" size="sm" :icon-only="removing !== item.purchase_id" :disabled="!online" :label="t(removing === item.purchase_id ? 'cards.removePurchaseConfirm' : 'cards.removePurchase')" @press="remove(apiPath`/card-purchases/${item.purchase_id}`, item.purchase_sync_version, item.purchase_id)">
              <Trash2 aria-hidden="true" /><span v-if="removing === item.purchase_id">{{ t(item.installment_count > 1 ? 'cards.removeAll' : 'common.delete') }}</span>
            </UiButton>
          </div>
        </li>
        <li v-for="payment in data.payments" :key="payment.id" class="entity">
          <div class="grow">
            <div class="name">{{ t('kinds.card_payment') }}</div>
            <div class="meta">{{ formatDate(payment.occurred_on, locale) }}</div>
          </div>
          <div class="val num pos">{{ money(payment.amount_cents) }}</div>
          <div class="acts">
            <UiButton variant="ghost" size="sm" :icon-only="removing !== payment.id" :disabled="!online" :label="t('cards.removePayment')" @press="remove(apiPath`/transactions/${payment.id}`, payment.sync_version, payment.id)">
              <Trash2 aria-hidden="true" /><span v-if="removing === payment.id">{{ t('common.delete') }}</span>
            </UiButton>
          </div>
        </li>
      </ul>
    </template>
  </UiModal>
  <FinancePurchaseForm v-if="editing" :key="`${editing.id}-${editing.sync_version}`" :record="editing" :card="card" :cards="cards" :categories="categories" :today="today" @saved="edited" @close="editing = null" />
  <UiConfirm v-if="paidRemoval" :title="t('cards.paidRemoveTitle')" :confirm="t('cards.removeAnyway')" danger @confirm="erase(paidRemoval.path, paidRemoval.version, true)" @cancel="paidRemoval = null">
    {{ t('cards.paidRemoveText', { months: paidRemoval.months.map((item) => monthName(item, locale)).join(', ') }) }}
  </UiConfirm>
</template>
