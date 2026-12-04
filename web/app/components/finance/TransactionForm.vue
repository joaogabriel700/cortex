<script setup lang="ts">
import { Trash2 } from '@lucide/vue'

const props = defineProps<{ record: Transaction | null; accounts: Account[]; categories: Category[]; today: string }>()
const emit = defineEmits<{ saved: []; close: []; reload: []; delete: [] }>()

const { t, locale } = useI18n()
const { show } = useToast()
const queue = useOutbox()
const { busy, failure, message, run, check } = useSubmit()

const newId = uuidv7()
const open = ref(true)
const active = props.accounts.filter((item) => !item.archived_at)
const first = props.record?.account_id ?? active[0]?.id ?? ''
const form = reactive({
  // The statement never opens a card payment here.
  kind: (props.record?.kind ?? 'expense') as TxKind,
  amount: props.record ? centsToInput(props.record.amount_cents, locale.value) : '',
  date: props.record?.occurred_on ?? props.today,
  account: first,
  counter: props.record?.counter_account_id ?? active.find((item) => item.id !== first)?.id ?? '',
  category: props.record?.category_id ?? '',
  description: props.record?.description ?? '',
  notes: props.record?.notes ?? '',
})

const kinds = computed(() => TX_KINDS.map((value) => ({ value, label: t(`kinds.${value}`) })))

// Archived accounts only appear when the record already uses them.
function accountOptions(chosen: string | null | undefined) {
  return props.accounts
    .filter((item) => !item.archived_at || item.id === chosen)
    .map((item) => ({ value: item.id, label: item.archived_at ? t('accounts.archivedOption', { name: item.name }) : item.name }))
}
const origins = computed(() => accountOptions(props.record?.account_id))
const destinations = computed(() => accountOptions(props.record?.counter_account_id))
const categoryChoices = computed(() => [
  { value: '', label: t('statement.noCategory') },
  ...(form.kind === 'transfer'
    ? []
    : categoryOptions(props.categories, form.kind, (item) => categoryName(item, t), props.record?.category_id ?? '')),
])

watch(() => form.kind, () => (form.category = ''))
watch(open, (value) => {
  if (!value) emit('close')
})

function save() {
  const cents = parseCents(form.amount, locale.value)
  const transfer = form.kind === 'transfer'
  const valid = check({
    amount_cents: cents === null ? 'money' : cents <= 0 && 'positive',
    occurred_on: !form.date && 'dateRequired',
    account_id: !form.account && 'accountRequired',
    counter_account_id: transfer && (!form.counter ? 'accountRequired' : form.counter === form.account && 'sameAccount'),
  })
  if (!valid || cents === null) return

  return run(async () => {
    const body = transactionBody(
      {
        kind: form.kind,
        occurred_on: form.date,
        amount_cents: cents,
        description: form.description,
        notes: form.notes,
        account_id: form.account,
        counter_account_id: form.counter,
        category_id: form.category,
      },
      props.record ?? undefined,
    )
    const label = { title: body.description || t(`kinds.${body.kind}`), cents: body.amount_cents, date: body.occurred_on }
    const result = await queue.write(props.record
      ? { kind: 'tx_update', recordId: props.record.id, method: 'PUT', path: apiPath`/transactions/${props.record.id}`, body: { ...body }, version: props.record.sync_version, label }
      : { kind: 'tx_create', recordId: newId, method: 'POST', path: '/transactions', body: { id: newId, ...body }, label })
    show(t(result === 'queued' ? 'offline.kept' : props.record ? 'statement.saved' : 'statement.created'))
    // The server opens the planned item again when its record leaves the month of the plan.
    if (result === 'sent' && props.record?.plan_item_id && props.record.occurred_on.slice(0, 7) !== body.occurred_on.slice(0, 7)) {
      show(t('statement.planReopened'), { tone: 'info' })
    }
    emit('saved')
  })
}
</script>

<template>
  <UiModal v-model:open="open" :title="t(record ? 'statement.edit' : 'statement.new')" :locked="busy">
    <p v-if="!active.length && !record" class="muted">
      {{ t('statement.needAccount') }} <NuxtLink to="/financas/contas">{{ t('statement.goToAccounts') }}</NuxtLink>
    </p>
    <form v-else class="form" novalidate @submit.prevent="save">
      <FinanceFormFailure :failure="failure" @reload="emit('reload')" />
      <UiSegmented v-model="form.kind" class="start" :label="t('statement.type')" :options="kinds" />
      <UiField v-model="form.amount" :label="t('statement.amount')" prefix="R$" inputmode="decimal" :placeholder="centsToInput(0, locale)" :error="message('amount_cents')" />
      <div class="two">
        <UiField v-model="form.date" type="date" :label="t('statement.date')" :error="message('occurred_on')" />
        <UiSelect v-model="form.account" :label="t(form.kind === 'transfer' ? 'statement.origin' : 'statement.account')" :options="origins" :error="message('account_id')" />
      </div>
      <UiSelect v-if="form.kind === 'transfer'" v-model="form.counter" :label="t('statement.destination')" :options="destinations" :error="message('counter_account_id')" />
      <UiSelect v-else v-model="form.category" :label="t('statement.category')" :options="categoryChoices" :error="message('category_id')" />
      <UiField v-model="form.description" :label="t('statement.description')" :note="t('common.optional')" maxlength="200" :error="message('description')" />
      <UiTextarea v-model="form.notes" :label="t('statement.notes')" :note="t('common.optional')" maxlength="5000" :error="message('notes')" />
      <div class="modal-foot">
        <UiButton v-if="record" variant="danger" class="left" :disabled="busy" @press="emit('delete')">
          <Trash2 aria-hidden="true" />{{ t('common.delete') }}
        </UiButton>
        <UiButton variant="ghost" :disabled="busy" @press="open = false">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" variant="primary" :loading="busy">{{ t(record ? 'common.saveChanges' : 'common.save') }}</UiButton>
      </div>
    </form>
  </UiModal>
</template>
