<script setup lang="ts">
import { Archive } from '@lucide/vue'

const props = defineProps<{ record: AccountWithBalance | null; sortOrder: number; today: string }>()
const emit = defineEmits<{ saved: []; close: []; reload: []; archive: [] }>()

const { t, locale } = useI18n()
const { show } = useToast()
const api = useApi()
const online = useOnline()
const { busy, failure, message, run, check } = useSubmit()

// One id per form: sending again after a lost answer never creates a second account.
const newId = uuidv7()
const open = ref(true)
const form = reactive({
  name: props.record?.name ?? '',
  type: (props.record?.type ?? 'checking') as string,
  institution: props.record?.institution ?? '',
  balance: props.record ? centsToInput(props.record.opening_balance_cents, locale.value) : '',
  date: props.record?.opening_date ?? props.today,
  include: props.record?.include_in_total ?? true,
})
const types = computed(() => ACCOUNT_TYPES.map((value) => ({ value, label: t(`accounts.types.${value}`) })))

watch(open, (value) => {
  if (!value) emit('close')
})

function save() {
  const cents = form.balance.trim() === '' ? 0 : parseCents(form.balance, locale.value)
  const valid = check({
    name: !form.name.trim() && 'nameRequired',
    opening_balance_cents: cents === null && 'money',
    opening_date: !form.date && 'dateRequired',
  })
  if (!valid || cents === null) return

  return run(async () => {
    const body: AccountFields = {
      name: form.name.trim(),
      type: form.type as AccountType,
      institution: form.institution.trim() || null,
      currency: props.record?.currency ?? 'BRL',
      opening_balance_cents: cents,
      opening_date: form.date,
      include_in_total: form.include,
      sort_order: props.record?.sort_order ?? props.sortOrder,
      archived_at: props.record?.archived_at ?? null,
    }
    if (props.record) {
      await api.request('PUT', apiPath`/accounts/${props.record.id}`, { body, version: props.record.sync_version })
    } else {
      await api.request('POST', '/accounts', { body: { id: newId, ...body } })
    }
    show(t(props.record ? 'accounts.saved' : 'accounts.created'))
    emit('saved')
  })
}
</script>

<template>
  <UiModal v-model:open="open" :title="t(record ? 'accounts.edit' : 'accounts.new')" :locked="busy">
    <form class="form" novalidate @submit.prevent="save">
      <FinanceFormFailure :failure="failure" @reload="emit('reload')" />
      <UiField v-model="form.name" :label="t('accounts.name')" :placeholder="t('accounts.namePlaceholder')" maxlength="80" :error="message('name')" />
      <div class="two">
        <UiSelect v-model="form.type" :label="t('accounts.type')" :options="types" :error="message('type')" />
        <UiField v-model="form.institution" :label="t('accounts.institution')" :note="t('common.optional')" maxlength="80" :error="message('institution')" />
      </div>
      <div class="two">
        <UiField v-model="form.balance" :label="t('accounts.openingBalance')" prefix="R$" inputmode="decimal" :placeholder="centsToInput(0, locale)" :hint="t('accounts.openingBalanceHint')" :error="message('opening_balance_cents')" />
        <UiField v-model="form.date" type="date" :label="t('accounts.openingDate')" :hint="t('accounts.openingDateHint')" :error="message('opening_date')" />
      </div>
      <UiSelect model-value="BRL" :label="t('accounts.currency')" :options="[{ value: 'BRL', label: t('accounts.brl') }]" locked :hint="t('accounts.currencyHint')" :error="message('currency')" />
      <div class="line-switch">
        <span><b>{{ t('accounts.include') }}</b><small>{{ t('accounts.includeHint') }}</small></span>
        <UiSwitch v-model="form.include" :label="t('accounts.include')" />
      </div>
      <div class="modal-foot">
        <UiButton v-if="record && !record.archived_at" variant="ghost" class="left" :disabled="busy || !online" @press="emit('archive')">
          <Archive aria-hidden="true" />{{ t('common.archive') }}
        </UiButton>
        <UiButton variant="ghost" :disabled="busy" @press="open = false">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t(record ? 'common.save' : 'accounts.create') }}</UiButton>
      </div>
    </form>
  </UiModal>
</template>
