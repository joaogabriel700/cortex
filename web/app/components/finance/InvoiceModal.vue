<script setup lang="ts">
import { ApiError } from '~/utils/api-client'
import { Trash2 } from '@lucide/vue'

const props = defineProps<{ invoiceId: string; card: Card; accounts: Account[]; today: string }>()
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
const options = computed(() =>
  props.accounts.filter((item) => !item.archived_at && item.currency === props.card.currency).map((item) => ({ value: item.id, label: item.name })),
)

function startPayment() {
  reset()
  paymentId = attempt()
  const preferred = options.value.find((item) => item.value === props.card.default_payment_account_id)
  form.amount = centsToInput(data.value!.remaining_cents, locale.value)
  form.account = preferred?.value ?? options.value[0]?.value ?? ''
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

/** The second press confirms: the whole purchase goes, in every invoice. */
async function remove(path: string, version: number, key: string) {
  if (removing.value !== key) {
    removing.value = key
    return
  }
  removing.value = null
  try {
    await api.request('DELETE', path, { version })
    show(t('cards.removed'), { tone: 'info' })
  } catch (error) {
    show(t(`errors.${describeFailure(error).key}`), { tone: 'danger' })
  }
  await load({ silent: true })
  emit('changed')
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

      <form v-if="paying" class="form" novalidate @submit.prevent="pay">
        <FinanceFormFailure :failure="failure" />
        <UiField v-model="form.amount" :label="t('statement.amount')" prefix="R$" inputmode="decimal" :error="message('amount_cents')" />
        <div class="two">
          <UiField v-model="form.date" type="date" :label="t('statement.date')" :error="message('occurred_on')" />
          <UiSelect v-model="form.account" :label="t('statement.account')" :options="options" :error="message('account_id')" />
        </div>
        <div class="modal-foot">
          <UiButton variant="ghost" :disabled="busy" @press="paying = false">{{ t('common.cancel') }}</UiButton>
          <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t('cards.confirmPayment') }}</UiButton>
        </div>
      </form>
      <UiButton v-else-if="data.remaining_cents > 0" variant="primary" :disabled="!online" @press="startPayment">{{ t('cards.pay') }}</UiButton>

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
</template>
