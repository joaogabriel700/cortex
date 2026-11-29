<script setup lang="ts">
const props = defineProps<{ record: Goal | null; accounts: Account[]; products: Product[] }>()
const emit = defineEmits<{ saved: []; close: [] }>()

const { t, locale } = useI18n()
const { show } = useToast()
const api = useApi()
const online = useOnline()
const { busy, failure, message, run, check } = useSubmit()

const newId = uuidv7()
const open = ref(true)
const money = (cents: number | undefined) => (cents ? centsToInput(cents, locale.value) : '')
const current = props.record
const form = reactive({
  name: current?.name ?? '',
  price: money(current?.unit_price_cents),
  quantity: String(current?.quantity ?? 1),
  // '' means typed by hand; otherwise "account:<id>" or "product:<id>".
  source: current?.account_id ? `account:${current.account_id}` : current?.investment_product_id ? `product:${current.investment_product_id}` : '',
  saved: money(current?.saved_cents),
  priority: String(current?.priority ?? 2),
  link: current?.link ?? '',
  date: current?.target_date ?? '',
})
const sources = computed(() => [
  { value: '', label: t('goals.manual') },
  ...props.accounts.filter((item) => !item.archived_at && item.currency === 'BRL').map((item) => ({ value: `account:${item.id}`, label: t('goals.fromAccount', { name: item.name }) })),
  ...props.products.filter((item) => !item.archived_at && item.currency === 'BRL').map((item) => ({ value: `product:${item.id}`, label: t('goals.fromProduct', { name: item.name }) })),
])
const priorities = computed(() => [1, 2, 3].map((value) => ({ value: String(value), label: t(`goals.priorities.${value}`) })))

watch(open, (value) => {
  if (!value) emit('close')
})

function save(purchasedAt = current?.purchased_at ?? null) {
  const price = parseCents(form.price, locale.value)
  const saved = form.saved.trim() ? parseCents(form.saved, locale.value) : 0
  const valid = check({
    name: !form.name.trim() && 'nameRequired',
    unit_price_cents: (price === null || price <= 0) && 'money',
    quantity: !/^[1-9]\d{0,3}$/.test(form.quantity.trim()) && 'out_of_range',
    saved_cents: !form.source && (saved === null || saved < 0) && 'money',
    link: !!form.link.trim() && !/^https?:\/\/\S+$/i.test(form.link.trim()) && 'webLink',
  })
  if (!valid || price === null) return

  return run(async () => {
    const [kind, id] = form.source.split(':')
    const body = goalBody({
      name: form.name.trim(),
      unit_price_cents: price,
      quantity: Number(form.quantity),
      saved_cents: form.source ? (current?.saved_cents ?? 0) : saved!,
      currency: 'BRL',
      priority: Number(form.priority),
      link: form.link.trim() || null,
      target_date: form.date || null,
      purchased_at: purchasedAt,
      account_id: kind === 'account' ? id! : null,
      investment_product_id: kind === 'product' ? id! : null,
    })
    if (current) await api.request('PUT', apiPath`/goals/${current.id}`, { body, version: current.sync_version })
    else await api.request('POST', '/goals', { body: { id: newId, ...body } })
    show(t('goals.saved'))
    emit('saved')
  })
}

const removing = ref(false)
function remove() {
  if (!removing.value) {
    removing.value = true
    return
  }

  return run(async () => {
    await api.request('DELETE', apiPath`/goals/${current!.id}`, { version: current!.sync_version })
    show(t('cards.removed'), { tone: 'info' })
    emit('saved')
  })
}
</script>

<template>
  <UiModal v-model:open="open" :title="t(record ? 'goals.edit' : 'goals.new')" :locked="busy">
    <form class="form" novalidate @submit.prevent="save()">
      <FinanceFormFailure :failure="failure" />
      <UiField v-model="form.name" :label="t('goals.name')" maxlength="120" :error="message('name')" />
      <div class="two">
        <UiField v-model="form.price" :label="t('goals.price')" prefix="R$" inputmode="decimal" :error="message('unit_price_cents')" />
        <UiField v-model="form.quantity" :label="t('goals.quantity')" inputmode="numeric" maxlength="4" :error="message('quantity')" />
      </div>
      <UiSelect v-model="form.source" :label="t('goals.source')" :options="sources" :hint="form.source ? t('goals.linkedHint') : undefined" />
      <UiField v-if="!form.source" v-model="form.saved" :label="t('goals.alreadySaved')" prefix="R$" inputmode="decimal" :error="message('saved_cents')" />
      <div class="two">
        <UiSelect v-model="form.priority" :label="t('goals.priority')" :options="priorities" />
        <UiField v-model="form.date" type="date" :label="t('goals.date')" :note="t('common.optional')" />
      </div>
      <UiField v-model="form.link" :label="t('goals.link')" :note="t('common.optional')" type="url" maxlength="500" :error="message('link')" />
      <UiButton v-if="record" variant="secondary" :disabled="busy || !online" @press="save(record.purchased_at ? null : new Date().toISOString())">
        {{ t(record.purchased_at ? 'goals.reopen' : 'goals.markBought') }}
      </UiButton>
      <div class="modal-foot">
        <UiButton v-if="record" variant="danger" class="left" :disabled="busy || !online" @press="remove">{{ t(removing ? 'recurrences.deleteAgain' : 'common.delete') }}</UiButton>
        <UiButton variant="ghost" :disabled="busy" @press="open = false">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t('common.save') }}</UiButton>
      </div>
    </form>
  </UiModal>
</template>
