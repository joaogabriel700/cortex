<script setup lang="ts">
const props = defineProps<{ occurrence: Occurrence; accounts: Account[]; today: string }>()
const emit = defineEmits<{ saved: []; close: []; reload: [] }>()

const { t, locale } = useI18n()
const { show } = useToast()
const api = useApi()
const online = useOnline()
const { busy, failure, message, run, check } = useSubmit()

// One id per form: sending again after a lost answer never pays twice.
const recordId = uuidv7()
const open = ref(true)
const form = reactive({
  amount: centsToInput(props.occurrence.amount_cents, locale.value),
  date: props.today,
  account: props.occurrence.account_id ?? '',
})
const options = computed(() =>
  props.accounts
    .filter((item) => !item.archived_at || item.id === props.occurrence.account_id)
    .map((item) => ({ value: item.id, label: item.name })),
)

// Paid invoices a card confirmation would change: confirming again accepts.
const paid = ref<string[]>([])
watch(form, () => (paid.value = []))

watch(open, (value) => {
  if (!value) emit('close')
})

function save() {
  const cents = parseCents(form.amount, locale.value)
  const valid = check({
    amount_cents: cents === null ? 'money' : cents <= 0 && 'positive',
    occurred_on: !form.date && 'dateRequired',
    account_id: !props.occurrence.card_id && !form.account && 'accountRequired',
  })
  if (!valid || cents === null) return

  const query = paid.value.length ? { confirm_paid: 1 } : {}

  return run(async () => {
    try {
      await api.request('POST', apiPath`/recurrence-occurrences/${props.occurrence.id}/confirm`, {
        query,
      // On a card there is no account: it becomes a purchase on the invoice of that date.
        body: { record_id: recordId, amount_cents: cents, occurred_on: form.date, ...(props.occurrence.card_id ? {} : { account_id: form.account }) },
      })
    } catch (error) {
      const months = paidInvoiceMonths(error)
      if (!months) throw error
      paid.value = months
      return
    }
    show(t('recurrences.confirmed'))
    emit('saved')
  })
}
</script>

<template>
  <UiModal v-model:open="open" :title="t(`recurrences.confirmTitle.${occurrence.kind}`)" :locked="busy">
    <form class="form" novalidate @submit.prevent="save">
      <FinanceFormFailure :failure="failure" @reload="emit('reload')" />
      <p><b>{{ occurrence.description || t(`kinds.${occurrence.kind}`) }}</b> · {{ formatDate(occurrence.due_on, locale) }}</p>
      <UiField v-model="form.amount" :label="t('statement.amount')" prefix="R$" inputmode="decimal" :error="message('amount_cents')" />
      <div class="two">
        <UiField v-model="form.date" type="date" :label="t('statement.date')" :error="message('occurred_on')" />
        <UiSelect v-if="!occurrence.card_id" v-model="form.account" :label="t(occurrence.kind === 'transfer' ? 'statement.origin' : 'statement.account')" :options="options" :error="message('account_id')" />
      </div>
      <p class="muted">{{ t(occurrence.card_id ? 'recurrences.undoCardHint' : 'recurrences.undoHint') }}</p>
      <p v-if="paid.length" class="neg" role="alert">{{ t('cards.paidWarning', { months: paid.map((item) => monthName(item, locale)).join(', ') }) }}</p>
      <div class="modal-foot">
        <UiButton variant="ghost" :disabled="busy" @press="open = false">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t(paid.length ? 'cards.saveAnyway' : 'recurrences.confirm') }}</UiButton>
      </div>
    </form>
  </UiModal>
</template>
