<script setup lang="ts">
const props = defineProps<{ card: Card; categories: Category[]; today: string }>()
const emit = defineEmits<{ saved: []; close: [] }>()

const { t, locale } = useI18n()
const { show } = useToast()
const api = useApi()
const online = useOnline()
const { busy, failure, message, run, check } = useSubmit()

// One id per form: sending again after a lost answer never buys twice.
const newId = uuidv7()
const open = ref(true)
const form = reactive({
  kind: 'purchase' as 'purchase' | 'refund',
  description: '',
  amount: '',
  amountIs: 'total' as 'total' | 'installment',
  date: props.today,
  installments: '1',
  current: '1',
  category: '',
})
const kinds = computed(() => (['purchase', 'refund'] as const).map((value) => ({ value, label: t(`cards.kinds.${value}`) })))
const amountKinds = computed(() => (['total', 'installment'] as const).map((value) => ({ value, label: t(`cards.amountIs.${value}`) })))
const categoryChoices = computed(() => [
  { value: '', label: t('statement.noCategory') },
  ...categoryOptions(props.categories, 'expense', (item) => categoryName(item, t), ''),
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

  return run(async () => {
    const body = purchaseBody({
      card_id: props.card.id,
      kind: form.kind,
      category_id: form.category,
      description: form.description,
      purchased_on: form.date,
      amount_cents: cents,
      amount_is: parts.value > 1 ? form.amountIs : 'total',
      installments: parts.value,
      current: parts.value > 1 ? Number(form.current) : 1,
    })
    await api.request('POST', '/card-purchases', { body: { id: newId, ...body } })
    show(t('cards.purchaseSaved'))
    emit('saved')
  })
}
</script>

<template>
  <UiModal v-model:open="open" :title="t('cards.newPurchase', { name: card.name })" :locked="busy">
    <form class="form" novalidate @submit.prevent="save">
      <FinanceFormFailure :failure="failure" />
      <UiSegmented v-model="form.kind" class="start" :label="t('statement.type')" :options="kinds" />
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
      <div class="modal-foot">
        <UiButton variant="ghost" :disabled="busy" @press="open = false">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t('common.save') }}</UiButton>
      </div>
    </form>
  </UiModal>
</template>
