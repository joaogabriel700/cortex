<script setup lang="ts">
const props = defineProps<{ record: Product | null; today: string }>()
const emit = defineEmits<{ saved: []; close: [] }>()

const { t, locale } = useI18n()
const { show } = useToast()
const api = useApi()
const online = useOnline()
const { busy, failure, message, run, check } = useSubmit()

const newId = uuidv7()
const open = ref(true)
const money = (cents: number | null | undefined) => (cents ? centsToInput(cents, locale.value) : '')
const form = reactive({
  name: props.record?.name ?? '',
  type: (props.record?.type ?? 'fixed_income') as string,
  institution: props.record?.institution ?? '',
  opening: money(props.record?.opening_balance_cents),
  openingDate: props.record?.opening_date ?? props.today,
  goal: money(props.record?.goal_amount_cents),
  goalDate: props.record?.goal_target_date ?? '',
})
const types = computed(() => PRODUCT_TYPES.map((value) => ({ value, label: t(`investments.types.${value}`) })))

watch(open, (value) => {
  if (!value) emit('close')
})

function save(archivedAt = props.record?.archived_at ?? null) {
  const opening = form.opening.trim() ? parseCents(form.opening, locale.value) : 0
  const goal = form.goal.trim() ? parseCents(form.goal, locale.value) : null
  const valid = check({
    name: !form.name.trim() && 'nameRequired',
    opening_balance_cents: (opening === null || opening < 0) && 'money',
    opening_date: !!opening && !form.openingDate && 'dateRequired',
    goal_amount_cents: !!form.goal.trim() && (goal === null || goal <= 0) && 'money',
  })
  if (!valid || opening === null) return

  return run(async () => {
    const body: ProductFields = {
      name: form.name.trim(),
      type: form.type as ProductType,
      institution: form.institution.trim() || null,
      currency: props.record?.currency ?? 'BRL',
      opening_balance_cents: opening,
      opening_date: form.openingDate || null,
      goal_amount_cents: goal,
      goal_target_date: goal ? form.goalDate || null : null,
      archived_at: archivedAt,
    }
    if (props.record) {
      await api.request('PUT', apiPath`/investment-products/${props.record.id}`, { body, version: props.record.sync_version })
    } else {
      await api.request('POST', '/investment-products', { body: { id: newId, ...body } })
    }
    show(t('investments.saved'))
    emit('saved')
  })
}
</script>

<template>
  <UiModal v-model:open="open" :title="t(record ? 'investments.edit' : 'investments.new')" :locked="busy">
    <form class="form" novalidate @submit.prevent="save()">
      <FinanceFormFailure :failure="failure" />
      <UiField v-model="form.name" :label="t('accounts.name')" maxlength="80" :error="message('name')" />
      <div class="two">
        <UiSelect v-model="form.type" :label="t('accounts.type')" :options="types" :error="message('type')" />
        <UiField v-model="form.institution" :label="t('accounts.institution')" :note="t('common.optional')" maxlength="80" />
      </div>
      <div class="two">
        <UiField v-model="form.opening" :label="t('investments.openingBalance')" :hint="t('investments.openingHint')" prefix="R$" inputmode="decimal" :error="message('opening_balance_cents')" />
        <UiField v-model="form.openingDate" type="date" :label="t('investments.openingDate')" :error="message('opening_date')" />
      </div>
      <div class="two">
        <UiField v-model="form.goal" :label="t('investments.goal')" :note="t('common.optional')" prefix="R$" inputmode="decimal" :error="message('goal_amount_cents')" />
        <UiField v-model="form.goalDate" type="date" :label="t('investments.goalDate')" :note="t('common.optional')" />
      </div>
      <div class="modal-foot">
        <UiButton v-if="record" variant="ghost" class="left" :disabled="busy || !online" @press="save(record.archived_at ? null : new Date().toISOString())">
          {{ t(record.archived_at ? 'cards.unarchive' : 'common.archive') }}
        </UiButton>
        <UiButton variant="ghost" :disabled="busy" @press="open = false">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t('common.save') }}</UiButton>
      </div>
    </form>
  </UiModal>
</template>
