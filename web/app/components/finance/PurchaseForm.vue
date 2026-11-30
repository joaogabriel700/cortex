<script setup lang="ts">
// With a record it edits that purchase; the card list is where it can be moved to.
const props = defineProps<{ card: Card; categories: Category[]; today: string; record?: Purchase; cards?: Card[] }>()
const emit = defineEmits<{ saved: []; close: [] }>()

const { t, locale } = useI18n()
const { show } = useToast()
const api = useApi()
const online = useOnline()
const { busy, failure, message, run, check } = useSubmit()

// One id per form: sending again after a lost answer never buys twice.
const newId = uuidv7()
const open = ref(true)
const stored = props.record
const form = reactive({
  card: stored?.card_id ?? props.card.id,
  kind: (stored?.kind ?? 'purchase') as 'purchase' | 'refund',
  description: stored?.description ?? '',
  amount: stored ? centsToInput(stored.total_cents, locale.value) : '',
  amountIs: 'total' as 'total' | 'installment',
  date: stored?.purchased_on ?? props.today,
  installments: String(stored?.installment_count ?? 1),
  current: String(stored?.first_installment_number ?? 1),
  category: stored?.category_id ?? '',
})
const cardChoices = computed(() =>
  (props.cards ?? [])
    .filter((item) => item.currency === props.card.currency && (!item.archived_at || item.id === stored?.card_id))
    .map((item) => ({ value: item.id, label: item.name })),
)
// A linked purchase confirms a recurring entry: it cannot become a refund.
const linked = !!(stored?.recurrence_occurrence_id || stored?.plan_item_id)
// Paid invoices the change would touch, as the server told: saving again confirms.
const paid = ref<string[]>([])
watch(form, () => (paid.value = []))
const kinds = computed(() => (['purchase', 'refund'] as const).map((value) => ({ value, label: t(`cards.kinds.${value}`) })))
const amountKinds = computed(() => (['total', 'installment'] as const).map((value) => ({ value, label: t(`cards.amountIs.${value}`) })))
const categoryChoices = computed(() => [
  { value: '', label: t('statement.noCategory') },
  ...categoryOptions(props.categories, 'expense', (item) => categoryName(item, t), stored?.category_id ?? ''),
])
const parts = computed(() => Number(form.installments) || 1)
// A plan already running: the date decides the invoice of every installment, so today is not offered.
const old = computed(() => parts.value > 1 && Number(form.current) > 1)
watch(old, (value) => {
  if (value && form.date === props.today) form.date = ''
  else if (!value && !form.date) form.date = props.today
})

watch(open, (value) => {
  if (!value) emit('close')
})

const wholeIn = (text: string, min: number, max: number) => /^\d+$/.test(text.trim()) && Number(text) >= min && Number(text) <= max

function save() {
  const cents = parseCents(form.amount, locale.value)
  const count = wholeIn(form.installments, 1, 120)
  const valid = check({
    total_cents: cents === null ? 'money' : cents <= 0 && 'positive',
    purchased_on: !form.date && 'dateRequired',
    installment_count: !count && 'out_of_range',
    first_installment_number: count && parts.value > 1 && !wholeIn(form.current, 1, parts.value) && 'out_of_range',
  })
  if (!valid || cents === null) return

  const confirmed = paid.value.length > 0

  return run(async () => {
    const draft: PurchaseDraft = {
      card_id: form.card,
      kind: form.kind,
      category_id: form.category,
      description: form.description,
      purchased_on: form.date,
      amount_cents: cents,
      amount_is: parts.value > 1 ? form.amountIs : 'total',
      installments: parts.value,
      current: parts.value > 1 ? Number(form.current) : 1,
    }
    const query = confirmed ? { confirm_paid: 1 } : {}
    try {
      if (!stored) {
        await api.request('POST', '/card-purchases', { body: { id: newId, ...purchaseBody(draft) }, query })
      } else {
        await api.request('PUT', apiPath`/card-purchases/${stored.id}`, { body: purchaseEdit(draft, stored), version: stored.sync_version, query })
      }
    } catch (error) {
      // A paid invoice would change: the person sees which and saves again to confirm.
      const months = paidInvoiceMonths(error)
      if (!months) throw error
      paid.value = months
      return
    }
    show(t(stored ? 'cards.purchaseUpdated' : 'cards.purchaseSaved'))
    emit('saved')
  })
}
</script>

<template>
  <UiModal v-model:open="open" :title="record ? t('cards.editPurchase') : t('cards.newPurchase', { name: card.name })" :locked="busy">
    <form class="form" novalidate @submit.prevent="save">
      <FinanceFormFailure :failure="failure" />
      <UiSegmented v-if="!linked" v-model="form.kind" class="start" :label="t('statement.type')" :options="kinds" />
      <UiSelect v-if="record && cardChoices.length > 1" v-model="form.card" :label="t('cards.card')" :options="cardChoices" :error="message('card_id')" />
      <UiField v-model="form.description" :label="t('statement.description')" maxlength="200" :error="message('description')" />
      <div class="two">
        <UiField v-model="form.installments" :label="t('cards.installments')" inputmode="numeric" maxlength="3" :error="message('installment_count')" />
        <UiField v-if="parts > 1" v-model="form.current" :label="t('cards.currentInstallment')" :hint="t('cards.currentHint')" inputmode="numeric" maxlength="3" :error="message('first_installment_number')" />
      </div>
      <UiSegmented v-if="parts > 1" v-model="form.amountIs" class="start" :label="t('cards.amountIs.label')" :options="amountKinds" />
      <UiField v-model="form.amount" :label="t('statement.amount')" :hint="parts > 1 && form.amountIs === 'total' && Number(form.current) > 1 ? t('cards.remainingHint') : undefined" prefix="R$" inputmode="decimal" :placeholder="centsToInput(0, locale)" :error="message('total_cents')" />
      <div class="two">
        <UiField v-model="form.date" type="date" :label="t(old ? 'cards.originalDate' : 'cards.purchasedOn')" :hint="old ? t('cards.originalDateHint') : undefined" :error="message('purchased_on')" />
        <UiSelect v-model="form.category" :label="t('statement.category')" :options="categoryChoices" :error="message('category_id')" />
      </div>
      <p v-if="paid.length" class="muted" role="alert">{{ t('cards.paidWarning', { months: paid.map((item) => monthName(item, locale)).join(', ') }) }}</p>
      <div class="modal-foot">
        <UiButton variant="ghost" :disabled="busy" @press="open = false">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t(paid.length ? 'cards.saveAnyway' : 'common.save') }}</UiButton>
      </div>
    </form>
  </UiModal>
</template>
