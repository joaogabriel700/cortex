<script setup lang="ts">
const props = defineProps<{ month: string; categoryId: string; budgets: Budget[]; categories: Category[] }>()
const emit = defineEmits<{ saved: []; close: [] }>()

const { t, locale } = useI18n()
const { show } = useToast()
const api = useApi()
const online = useOnline()
const { userId } = useSessionState()
const { busy, failure, message, run, check } = useSubmit()

const open = ref(true)
const form = reactive({ category: props.categoryId, amount: '' })
const current = computed(() => props.budgets.find((item) => item.category_id === form.category) ?? null)
watch(current, (budget) => (form.amount = budget ? centsToInput(budget.amount_cents, locale.value) : ''), { immediate: true })

const choices = computed(() =>
  (['expense', 'income'] as const).map((kind) => ({
    label: t(`kindsPlural.${kind}`),
    options: categoryOptions(props.categories, kind, (item) => categoryName(item, t), ''),
  })),
)

watch(open, (value) => {
  if (!value) emit('close')
})

function save() {
  const cents = parseCents(form.amount, locale.value)
  const valid = check({
    category_id: !form.category && 'required',
    amount_cents: cents === null ? 'money' : cents < 0 && 'positive',
  })
  if (!valid || cents === null) return

  return run(async () => {
    const month = `${props.month}-01`
    const id = current.value?.id ?? (await budgetId(userId.value!, form.category, month, 'BRL'))
    await api.request('PUT', apiPath`/budgets/${id}`, {
      body: { category_id: form.category, month, currency: 'BRL', amount_cents: cents },
      ...(current.value ? { version: current.value.sync_version } : { onlyNew: true }),
    })
    show(t('planning.saved'))
    emit('saved')
  })
}

function remove() {
  const budget = current.value
  if (!budget) return

  return run(async () => {
    await api.request('DELETE', apiPath`/budgets/${budget.id}`, { version: budget.sync_version })
    show(t('planning.removed'), { tone: 'info' })
    emit('saved')
  })
}
</script>

<template>
  <UiModal v-model:open="open" :title="t('planning.budget')" :locked="busy">
    <form class="form" novalidate @submit.prevent="save">
      <FinanceFormFailure :failure="failure" @reload="emit('saved')" />
      <UiSelect v-model="form.category" :label="t('statement.category')" :placeholder="t('planning.choose')" :groups="choices" :error="message('category_id')" />
      <UiField v-model="form.amount" :label="t('planning.monthBudget')" prefix="R$" inputmode="decimal" :placeholder="centsToInput(0, locale)" :error="message('amount_cents')" />
      <div class="modal-foot">
        <UiButton v-if="current" variant="danger" class="left" :disabled="busy || !online" @press="remove">{{ t('common.delete') }}</UiButton>
        <UiButton variant="ghost" :disabled="busy" @press="open = false">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t('common.save') }}</UiButton>
      </div>
    </form>
  </UiModal>
</template>
