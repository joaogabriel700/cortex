<script setup lang="ts">
import { Archive, ArchiveRestore, Trash2 } from '@lucide/vue'

const props = defineProps<{ record: Card | null; accounts: Account[] }>()
const emit = defineEmits<{ saved: []; close: []; reload: [] }>()

const { t, locale } = useI18n()
const { show } = useToast()
const api = useApi()
const online = useOnline()
const { busy, failure, message, run, check } = useSubmit()

const newId = uuidv7()
const open = ref(true)
const form = reactive({
  name: props.record?.name ?? '',
  institution: props.record?.institution ?? '',
  last: props.record?.last_four ?? '',
  closing: String(props.record?.closing_day ?? ''),
  due: String(props.record?.due_day ?? ''),
  limit: props.record?.credit_limit_cents != null ? centsToInput(props.record.credit_limit_cents, locale.value) : '',
  account: props.record?.default_payment_account_id ?? '',
})
const options = computed(() => [
  { value: '', label: t('cards.noAccount') },
  ...props.accounts
    .filter((item) => !item.archived_at || item.id === props.record?.default_payment_account_id)
    .map((item) => ({ value: item.id, label: item.name })),
])

// The second press confirms. The server only deletes a card that was never used.
const deleting = ref(false)

function destroy() {
  if (!deleting.value) {
    deleting.value = true
    return
  }
  deleting.value = false

  return run(async () => {
    await api.request('DELETE', apiPath`/cards/${props.record!.id}`, { version: props.record!.sync_version })
    show(t('cards.deleted'), { tone: 'info' })
    emit('saved')
  })
}

watch(open, (value) => {
  if (!value) emit('close')
})

const isDay = (text: string) => /^\d{1,2}$/.test(text.trim()) && Number(text) >= 1 && Number(text) <= 31

function save(archivedAt = props.record?.archived_at ?? null) {
  const limit = form.limit.trim() === '' ? null : parseCents(form.limit, locale.value)
  const valid = check({
    name: !form.name.trim() && 'nameRequired',
    last_four: !!form.last && !/^\d{4}$/.test(form.last) && 'lastFour',
    closing_day: !isDay(form.closing) && 'out_of_range',
    due_day: !isDay(form.due) && 'out_of_range',
    credit_limit_cents: !!form.limit.trim() && (limit === null || limit < 0) && 'money',
  })
  if (!valid) return

  return run(async () => {
    const body: CardFields = {
      name: form.name.trim(),
      institution: form.institution.trim() || null,
      last_four: form.last || null,
      currency: props.record?.currency ?? 'BRL',
      closing_day: Number(form.closing),
      due_day: Number(form.due),
      credit_limit_cents: limit,
      default_payment_account_id: form.account || null,
      archived_at: archivedAt,
    }
    if (props.record) {
      await api.request('PUT', apiPath`/cards/${props.record.id}`, { body, version: props.record.sync_version })
    } else {
      await api.request('POST', '/cards', { body: { id: newId, ...body } })
    }
    show(t(props.record ? 'cards.saved' : 'cards.created'))
    emit('saved')
  })
}
</script>

<template>
  <UiModal v-model:open="open" :title="t(record ? 'cards.edit' : 'cards.new')" :locked="busy">
    <form class="form" novalidate @submit.prevent="save()">
      <FinanceFormFailure :failure="failure" @reload="emit('reload')" />
      <UiField v-model="form.name" :label="t('accounts.name')" maxlength="80" :error="message('name')" />
      <div class="two">
        <UiField v-model="form.institution" :label="t('accounts.institution')" :note="t('common.optional')" maxlength="80" :error="message('institution')" />
        <UiField v-model="form.last" :label="t('cards.lastFour')" :note="t('common.optional')" :hint="t('cards.lastFourHint')" inputmode="numeric" maxlength="4" autocomplete="off" :error="message('last_four')" />
      </div>
      <div class="two">
        <UiField v-model="form.closing" :label="t('cards.closingDay')" inputmode="numeric" maxlength="2" :error="message('closing_day')" />
        <UiField v-model="form.due" :label="t('cards.dueDay')" inputmode="numeric" maxlength="2" :error="message('due_day')" />
      </div>
      <p v-if="record" class="muted">{{ t('cards.daysHint') }}</p>
      <UiField v-model="form.limit" :label="t('cards.limit')" :note="t('common.optional')" prefix="R$" inputmode="decimal" :error="message('credit_limit_cents')" />
      <UiSelect v-model="form.account" :label="t('cards.paymentAccount')" :options="options" :error="message('default_payment_account_id')" />
      <UiButton v-if="record" variant="ghost" size="sm" :disabled="busy || !online" @press="destroy">
        <Trash2 aria-hidden="true" />{{ t(deleting ? 'cards.deleteConfirm' : 'cards.delete') }}
      </UiButton>
      <div class="modal-foot">
        <UiButton v-if="record" variant="ghost" class="left" :disabled="busy || !online" @press="save(record.archived_at ? null : new Date().toISOString())">
          <component :is="record.archived_at ? ArchiveRestore : Archive" aria-hidden="true" />{{ t(record.archived_at ? 'cards.unarchive' : 'common.archive') }}
        </UiButton>
        <UiButton variant="ghost" :disabled="busy" @press="open = false">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t(record ? 'common.save' : 'cards.create') }}</UiButton>
      </div>
    </form>
  </UiModal>
</template>
