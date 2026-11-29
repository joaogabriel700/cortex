<script setup lang="ts">
import { Pencil, Trash2 } from '@lucide/vue'

const props = defineProps<{ productId: string; accounts: Account[]; today: string }>()
const emit = defineEmits<{ changed: []; close: []; edit: [] }>()

const { t, locale } = useI18n()
const { show } = useToast()
const api = useApi()
const online = useOnline()
const { userId } = useSessionState()
const { busy, failure, message, run, check, reset } = useSubmit()

const open = ref(true)
const { data, status, load } = useResource(async () =>
  (await api.request<{ data: ProductDetail }>('GET', apiPath`/investment-products/${props.productId}`)).data,
)
const money = (cents: number) => formatMoney(cents, locale.value, data.value?.currency ?? 'BRL')
watch(open, (value) => {
  if (!value) emit('close')
})

type Action = 'investment_in' | 'investment_out' | 'check' | 'rate'
const action = ref<Action | null>(null)
let movementId = ''
const form = reactive({ value: '', date: props.today, account: '' })
const accountOptions = computed(() => [
  { value: '', label: t('investments.outside') },
  ...props.accounts.filter((item) => !item.archived_at && item.currency === data.value?.currency).map((item) => ({ value: item.id, label: item.name })),
])

function start(next: Action) {
  reset()
  action.value = next
  movementId = uuidv7()
  Object.assign(form, { value: '', date: props.today, account: '' })
}

async function done() {
  action.value = null
  await load({ silent: true })
  emit('changed')
}

function save() {
  const kind = action.value!
  const rate = kind === 'rate' ? percentToRate(form.value, locale.value) : null
  const cents = kind === 'rate' ? null : parseCents(form.value, locale.value)
  const valid = check({
    value: kind === 'rate' ? rate === null && 'rate' : (cents === null || cents < (kind === 'check' ? 0 : 1)) && 'money',
    date: !form.date && 'dateRequired',
  })
  if (!valid) return

  return run(async () => {
    const product = props.productId
    if (kind === 'rate' || kind === 'check') {
      // One per product and date: saving the same date again changes it.
      const found = kind === 'rate'
        ? data.value!.rates.find((item) => item.effective_from === form.date)
        : data.value!.checks.find((item) => item.checked_on === form.date)
      const id = found?.id ?? (await uuidv5(`${kind}|${product}|${form.date}`))
      const body = kind === 'rate'
        ? { product_id: product, effective_from: form.date, annual_rate: rate }
        : { product_id: product, checked_on: form.date, balance_cents: cents, note: null }
      const path = kind === 'rate' ? apiPath`/investment-rates/${id}` : apiPath`/investment-balance-checks/${id}`
      await api.request('PUT', path, { body, ...(found ? { version: found.sync_version } : { onlyNew: true }) })
    } else {
      await api.request('POST', '/transactions', {
        body: {
          id: movementId, kind, occurred_on: form.date, amount_cents: cents, description: data.value!.name, notes: null,
          account_id: form.account || null, counter_account_id: null, counter_amount_cents: null, category_id: null,
          card_invoice_id: null, investment_product_id: product, recurrence_occurrence_id: null, plan_item_id: null,
        },
      })
    }
    show(t('investments.recorded'))
    await done()
  })
}

async function remove(path: string, version: number) {
  try {
    await api.request('DELETE', path, { version })
    show(t('cards.removed'), { tone: 'info' })
  } catch (error) {
    show(t(`errors.${describeFailure(error).key}`), { tone: 'danger' })
  }
  await done()
}

const yieldOf = (date: string) => data.value?.yields.find((item) => item.checked_on === date)?.yield_cents
</script>

<template>
  <UiModal v-model:open="open" :title="data?.name ?? t('finance.investments')" :locked="busy">
    <UiSkeleton v-if="status === 'loading'" />
    <UiLoadError v-else-if="status === 'error' || !data" @retry="load()" />
    <template v-else>
      <div class="two">
        <div><span class="t-eyebrow">{{ t('investments.estimated') }}</span><div class="t-h2 num">{{ money(data.estimated_value_cents) }}</div></div>
        <div><span class="t-eyebrow">{{ t('investments.yield') }}</span><div class="t-h2 num">{{ money(data.total_yield_cents) }}</div></div>
      </div>
      <p class="muted">
        {{ data.last_check_on ? t('investments.checkedOn', { date: formatDate(data.last_check_on, locale) }) : t('investments.neverChecked') }}
        <template v-if="data.current_annual_rate"> · {{ t('investments.rateNow', { rate: formatRate(data.current_annual_rate, locale) }) }}</template>
        <template v-else> · {{ t('investments.noRate') }}</template>
      </p>
      <p class="muted">{{ t('investments.flows', { in: money(data.contributed_cents), out: money(data.redeemed_cents) }) }}</p>

      <form v-if="action" class="form" novalidate @submit.prevent="save">
        <FinanceFormFailure :failure="failure" />
        <b>{{ t(`investments.actions.${action}`) }}</b>
        <div class="two">
          <UiField v-model="form.value" :label="t(action === 'rate' ? 'investments.annualRate' : action === 'check' ? 'investments.bankBalance' : 'statement.amount')" :prefix="action === 'rate' ? '%' : 'R$'" inputmode="decimal" :error="message('value')" />
          <UiField v-model="form.date" type="date" :label="t(action === 'rate' ? 'investments.validFrom' : 'statement.date')" :error="message('date')" />
        </div>
        <UiSelect v-if="action === 'investment_in' || action === 'investment_out'" v-model="form.account" :label="t(action === 'investment_in' ? 'investments.fromAccount' : 'investments.toAccount')" :options="accountOptions" />
        <div class="modal-foot">
          <UiButton variant="ghost" :disabled="busy" @press="action = null">{{ t('common.cancel') }}</UiButton>
          <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t('common.save') }}</UiButton>
        </div>
      </form>
      <div v-else class="row-wrap">
        <UiButton v-for="key in (['investment_in', 'investment_out', 'check', 'rate'] as const)" :key="key" size="sm" :disabled="!online" @press="start(key)">{{ t(`investments.actions.${key}`) }}</UiButton>
        <UiButton variant="ghost" size="sm" @press="emit('edit')"><Pencil aria-hidden="true" />{{ t('investments.edit') }}</UiButton>
      </div>

      <ul class="entity-list" role="list">
        <li v-for="item in data.checks" :key="item.id" class="entity">
          <div class="grow">
            <div class="name">{{ t('investments.checkItem', { date: formatDate(item.checked_on, locale) }) }}</div>
            <div v-if="yieldOf(item.checked_on) !== undefined" class="meta">{{ t('investments.periodYield', { amount: money(yieldOf(item.checked_on)!) }) }}</div>
          </div>
          <div class="val num">{{ money(item.balance_cents) }}</div>
          <UiButton variant="ghost" size="sm" icon-only :disabled="!online" :label="t('common.delete')" @press="remove(apiPath`/investment-balance-checks/${item.id}`, item.sync_version)"><Trash2 aria-hidden="true" /></UiButton>
        </li>
        <li v-for="item in data.rates" :key="item.id" class="entity">
          <div class="grow"><div class="name">{{ t('investments.rateFrom', { date: formatDate(item.effective_from, locale) }) }}</div></div>
          <div class="val num">{{ formatRate(item.annual_rate, locale) }}</div>
          <UiButton variant="ghost" size="sm" icon-only :disabled="!online" :label="t('common.delete')" @press="remove(apiPath`/investment-rates/${item.id}`, item.sync_version)"><Trash2 aria-hidden="true" /></UiButton>
        </li>
      </ul>
      <NuxtLink to="/financas/extrato">{{ t('investments.undoHint') }}</NuxtLink>
    </template>
  </UiModal>
</template>
