<script setup lang="ts">
const props = defineProps<{ record: Recurrence | null; accounts: Account[]; cards: Card[]; categories: Category[]; today: string }>()
const emit = defineEmits<{ saved: []; close: []; reload: [] }>()


const { t, locale } = useI18n()
const { show } = useToast()
const api = useApi()
const online = useOnline()
const { busy, failure, message, run, check } = useSubmit()

const newId = uuidv7()
const open = ref(true)
const active = props.accounts.filter((item) => !item.archived_at)
// "Paid with" holds an account id, or "card:<id>".
const first = props.record?.card_id ? `card:${props.record.card_id}` : (props.record?.account_id ?? active[0]?.id ?? '')
const form = reactive({
  kind: (props.record?.kind ?? 'expense') as TxKind,
  description: props.record?.description ?? '',
  amount: props.record ? centsToInput(props.record.amount_cents, locale.value) : '',
  frequency: (props.record?.frequency ?? 'monthly') as string,
  interval: String(props.record?.interval_count ?? 1),
  day: String(props.record?.day_of_month ?? Number(props.today.slice(8, 10))),
  start: props.record?.start_date ?? props.today,
  end: props.record?.end_date ?? '',
  account: first,
  counter: props.record?.counter_account_id ?? active.find((item) => item.id !== first)?.id ?? '',
  category: props.record?.category_id ?? '',
})

const kinds = computed(() => TX_KINDS.map((value) => ({ value, label: t(`kinds.${value}`) })))
const frequencies = computed(() => FREQUENCIES.map((value) => ({ value, label: t(`recurrences.frequency.${value}`) })))
function accountOptions(chosen: string | null | undefined) {
  return props.accounts
    .filter((item) => !item.archived_at || item.id === chosen)
    .map((item) => ({ value: item.id, label: item.name }))
}
const cardOptions = computed(() =>
  props.cards
    .filter((item) => !item.archived_at || item.id === props.record?.card_id)
    .map((item) => ({ value: `card:${item.id}`, label: t('recurrences.onCard', { name: item.name }) })),
)
const sources = computed(() => [...accountOptions(props.record?.account_id), ...(form.kind === 'expense' ? cardOptions.value : [])])
const categoryChoices = computed(() => [
  { value: '', label: t('statement.noCategory') },
  ...(form.kind === 'transfer'
    ? []
    : categoryOptions(props.categories, form.kind, (item) => categoryName(item, t), props.record?.category_id ?? '')),
])

watch(() => form.kind, (kind) => {
  form.category = ''
  if (kind !== 'expense' && form.account.startsWith('card:')) form.account = active[0]?.id ?? ''
})
watch(open, (value) => {
  if (!value) emit('close')
})

// Was this month already paid? Only asked when editing.
const paidThisMonth = ref(false)
onMounted(async () => {
  if (!props.record) return
  try {
    const found = await api.request<{ data: Occurrence[] }>('GET', '/recurrence-occurrences', {
      query: { ...monthRange(props.today.slice(0, 7)), status: 'confirmed', recurrence_id: props.record.id },
    })
    paidThisMonth.value = found.data.length > 0
  } catch {
    // Without the answer there is no warning; saving is not affected.
  }
})
const repeats = computed(() =>
  !!props.record &&
  mayRepeatPaidMonth(
    props.record,
    recurrenceBody({
      kind: form.kind, description: '', amount_cents: 1, frequency: form.frequency as Frequency, interval_count: 1,
      day: Number(form.day), start_date: form.start, end_date: '', account_id: '', counter_account_id: '', category_id: '',
    }),
    paidThisMonth.value,
  ),
)

/** The second press confirms. */
const removing = ref(false)
function remove() {
  if (!removing.value) {
    removing.value = true
    return
  }
  removing.value = false
  const record = props.record!

  return run(async () => {
    await api.request('DELETE', apiPath`/recurrences/${record.id}`, { version: record.sync_version })
    show(t('recurrences.deleted'), { tone: 'info' })
    emit('saved')
  })
}

const wholeIn = (text: string, min: number, max: number) => /^\d+$/.test(text.trim()) && Number(text) >= min && Number(text) <= max

function save() {
  const cents = parseCents(form.amount, locale.value)
  const transfer = form.kind === 'transfer'
  const valid = check({
    amount_cents: cents === null ? 'money' : cents <= 0 && 'positive',
    interval_count: !wholeIn(form.interval, 1, 60) && 'out_of_range',
    day_of_month: form.frequency === 'monthly' && !wholeIn(form.day, 1, 31) && 'out_of_range',
    start_date: !form.start && 'dateRequired',
    end_date: !!form.end && form.end < form.start && 'out_of_range',
    account_id: !form.account && 'accountRequired',
    counter_account_id: transfer && (!form.counter ? 'accountRequired' : form.counter === form.account && 'sameAccount'),
  })
  if (!valid || cents === null) return

  return run(async () => {
    const body = recurrenceBody({
      kind: form.kind,
      description: form.description,
      amount_cents: cents,
      frequency: form.frequency as Frequency,
      interval_count: Number(form.interval),
      day: Number(form.day),
      start_date: form.start,
      end_date: form.end,
      account_id: form.account.startsWith('card:') ? '' : form.account,
      card_id: form.account.startsWith('card:') ? form.account.slice(5) : '',
      counter_account_id: form.counter,
      category_id: form.category,
    })
    if (props.record) {
      await api.request('PUT', apiPath`/recurrences/${props.record.id}`, { body, version: props.record.sync_version })
    } else {
      await api.request('POST', '/recurrences', { body: { id: newId, ...body } })
    }
    show(t(props.record ? 'recurrences.saved' : 'recurrences.created'))
    emit('saved')
  })
}
</script>

<template>
  <UiModal v-model:open="open" :title="t(record ? 'recurrences.edit' : 'recurrences.new')" :locked="busy">
    <p v-if="!active.length && !record" class="muted">
      {{ t('statement.needAccount') }} <NuxtLink to="/financas/contas">{{ t('statement.goToAccounts') }}</NuxtLink>
    </p>
    <form v-else class="form" novalidate @submit.prevent="save">
      <FinanceFormFailure :failure="failure" @reload="emit('reload')" />
      <p v-if="record" class="muted">{{ t('recurrences.editHint') }}</p>
      <UiSegmented v-if="!record" v-model="form.kind" class="start" :label="t('statement.type')" :options="kinds" />
      <UiField v-model="form.description" :label="t('statement.description')" maxlength="200" :error="message('description')" />
      <UiField v-model="form.amount" :label="t('statement.amount')" prefix="R$" inputmode="decimal" :placeholder="centsToInput(0, locale)" :error="message('amount_cents')" />
      <div class="two">
        <UiSelect v-model="form.frequency" :label="t('recurrences.repeats')" :options="frequencies" :error="message('frequency')" />
        <UiField v-model="form.interval" :label="t('recurrences.interval')" inputmode="numeric" :error="message('interval_count')" />
      </div>
      <UiField v-if="form.frequency === 'monthly'" v-model="form.day" :label="t('recurrences.day')" inputmode="numeric" :hint="t('recurrences.dayHint')" :error="message('day_of_month')" />
      <div class="two">
        <UiField v-model="form.start" type="date" :label="t('recurrences.start')" :hint="t('recurrences.startHint')" :error="message('start_date')" />
        <UiField v-model="form.end" type="date" :label="t('recurrences.end')" :note="t('common.optional')" :error="message('end_date')" />
      </div>
      <UiSelect v-model="form.account" :label="t(form.kind === 'transfer' ? 'statement.origin' : 'statement.account')" :options="sources" :error="message('account_id') ?? message('card_id')" />
      <UiSelect v-if="form.kind === 'transfer'" v-model="form.counter" :label="t('statement.destination')" :options="accountOptions(record?.counter_account_id)" :error="message('counter_account_id')" />
      <UiSelect v-else v-model="form.category" :label="t('statement.category')" :options="categoryChoices" :error="message('category_id')" />
      <UiBanner v-if="repeats" tone="warning" role="status">{{ t('recurrences.paidMonthWarning') }}</UiBanner>
      <div class="modal-foot">
        <UiButton v-if="record" variant="danger" class="left" :disabled="busy || !online" @press="remove">
          {{ t(removing ? 'recurrences.deleteAgain' : 'common.delete') }}
        </UiButton>
        <UiButton variant="ghost" :disabled="busy" @press="open = false">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t(record ? 'common.saveChanges' : 'common.save') }}</UiButton>
      </div>
    </form>
  </UiModal>
</template>
