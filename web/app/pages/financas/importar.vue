<script setup lang="ts">
const { t, locale } = useI18n()
const api = useApi()
const online = useOnline()
const { show } = useToast()
const { busy, failure, run, reset } = useSubmit()

useHead({ title: () => t('finance.imports') })

const { data, status, load } = useResource(async () => {
  const [accounts, batches] = await Promise.all([
    api.request<AccountList>('GET', '/accounts', { query: { include_archived: false, history_points: 0 } }),
    api.request<{ data: Batch[] }>('GET', '/imports'),
  ])
  return { accounts: accounts.data, batches: batches.data }
})
const accountOptions = computed(() => (data.value?.accounts ?? []).map((item) => ({ value: item.id, label: item.name })))

const account = ref('')
watch(accountOptions, (list) => {
  if (!account.value) account.value = list[0]?.value ?? ''
})

const file = shallowRef<{ source_format: 'csv' | 'ofx'; file_name: string; content: string } | null>(null)
const columns = ref<string[]>([])
const mapping = ref<Mapping | null>(null)
const preview = shallowRef<PreviewRow[] | null>(null)
const choices = ref<Record<number, Choice>>({})
const tooLarge = ref(false)
// One id per preview: confirming again after a lost answer never imports twice.
let batchId = ''

// Anything that changes the result drops the preview.
const forget = () => (preview.value = null)
watch([account, mapping], forget, { deep: true })

async function pick(event: Event) {
  const chosen = (event.target as HTMLInputElement).files?.[0]
  reset()
  forget()
  file.value = null
  mapping.value = null
  columns.value = []
  tooLarge.value = !!chosen && chosen.size > 1_900_000
  if (!chosen || tooLarge.value) return
  const content = decodeStatement(await chosen.arrayBuffer())
  file.value = { source_format: /\.ofx$/i.test(chosen.name) || content.includes('<OFX>') ? 'ofx' : 'csv', file_name: chosen.name.slice(0, 255), content }
  await inspect()
}

const body = () => ({ ...file.value!, account_id: account.value, mapping: mapping.value })

function inspect() {
  if (!file.value || !account.value) return
  return run(async () => {
    const result = (await api.request<{ data: Inspection }>('POST', '/imports/inspect', { body: body() })).data
    columns.value = result.columns
    // First CSV call: only the suggested columns, to be confirmed.
    const suggestion = !mapping.value && result.mapping
    if (suggestion) mapping.value = result.mapping
    await nextTick()
    if (!suggestion) {
      preview.value = result.rows
      choices.value = defaultChoices(result.rows)
      batchId = uuidv7()
    }
  })
}

const totals = computed(() => choiceCounts(choices.value))

function confirm() {
  return run(async () => {
    const result = await api.request<{ data: Batch }>('POST', '/imports', { body: { id: batchId, ...body(), decisions: choices.value } })
    show(t('imports.done', { imported: result.data.counts.imported, matched: result.data.counts.matched }))
    preview.value = null
    file.value = null
    mapping.value = null
    await load({ silent: true })
  })
}

const undoing = ref('')
/** The second press confirms. */
async function undo(batch: Batch) {
  if (undoing.value !== batch.id) {
    undoing.value = batch.id
    return
  }
  undoing.value = ''
  try {
    const result = (await api.request<{ data: { removed: number; kept_edited: number } }>('DELETE', apiPath`/imports/${batch.id}`)).data
    show(result.kept_edited ? t('imports.undoneKept', { kept: result.kept_edited }) : t('imports.undone'), { tone: 'info' })
  } catch (error) {
    show(t(`errors.${describeFailure(error).key}`), { tone: 'danger' })
  }
  forget()
  await load({ silent: true })
}

const columnOptions = computed(() => columns.value.map((name) => ({ value: name, label: name })))
const optional = computed(() => [{ value: '', label: t('imports.none') }, ...columnOptions.value])
const field = (key: 'amount' | 'debit' | 'credit') =>
  computed({ get: () => mapping.value?.[key] ?? '', set: (value: string) => mapping.value && (mapping.value[key] = value || null) })
const amountColumn = field('amount')
const debitColumn = field('debit')
const creditColumn = field('credit')
const dateFormats = ['dd/mm/yyyy', 'yyyy-mm-dd', 'mm/dd/yyyy'].map((value) => ({ value, label: value }))
const separators = computed(() => [{ value: ',', label: '1.234,56' }, { value: '.', label: '1,234.56' }])
const money = (cents: number) => formatMoney(cents, locale.value, 'BRL')
</script>

<template>
  <div>
    <h1 class="t-h1">{{ t('finance.imports') }}</h1>
    <p class="muted">{{ t('imports.subtitle') }}</p>

    <UiSkeleton v-if="status === 'loading'" />
    <UiLoadError v-else-if="status === 'error' || !data" @retry="load()" />
    <UiState v-else-if="!accountOptions.length" :title="t('accounts.emptyTitle')" :text="t('statement.needAccount')">
      <NuxtLink to="/financas/contas">{{ t('statement.goToAccounts') }}</NuxtLink>
    </UiState>
    <template v-else>
      <form class="card form" novalidate @submit.prevent="inspect">
        <FinanceFormFailure :failure="failure" />
        <UiSelect v-model="account" :label="t('statement.account')" :options="accountOptions" />
        <label class="field"><span>{{ t('imports.file') }}</span><input type="file" accept=".csv,.ofx,.txt" :disabled="busy || !online" @change="pick"></label>
        <p v-if="tooLarge" class="neg" role="alert">{{ t('imports.tooLarge') }}</p>
        <template v-if="file && mapping">
          <b>{{ t('imports.columns') }}</b>
          <div class="two">
            <UiSelect v-model="mapping.date" :label="t('statement.date')" :options="columnOptions" />
            <UiSelect v-model="mapping.description" :label="t('statement.description')" :options="columnOptions" />
          </div>
          <UiSelect v-model="amountColumn" :label="t('imports.amountColumn')" :options="optional" />
          <div v-if="!amountColumn" class="two">
            <UiSelect v-model="debitColumn" :label="t('imports.debitColumn')" :options="optional" />
            <UiSelect v-model="creditColumn" :label="t('imports.creditColumn')" :options="optional" />
          </div>
          <div class="two">
            <UiSelect v-model="mapping.date_format" :label="t('imports.dateFormat')" :options="dateFormats" />
            <UiSelect v-model="mapping.decimal_separator" :label="t('imports.numberFormat')" :options="separators" />
          </div>
        </template>
        <UiButton v-if="file && !preview" type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t('imports.preview') }}</UiButton>
      </form>

      <template v-if="preview">
        <h2 class="t-h3 section-title">{{ t('imports.previewTitle') }}</h2>
        <p class="muted">{{ t('imports.signHint') }}</p>
        <ul class="card entity-list" role="list">
          <li v-for="row in preview" :key="row.row_number" class="entity import-row" :class="(row.status === 'duplicate' || row.status === 'error') && 'archived'">
            <div class="grow">
              <div class="name">
                {{ row.description || t('imports.line', { n: row.row_number }) }}
                <span class="badge" :class="row.status === 'new' ? 'badge-success' : row.status === 'error' ? 'badge-danger' : row.status === 'possible_match' || row.status === 'probable_duplicate' ? 'badge-warning' : 'badge-neutral'">{{ t(`imports.status.${row.status}`) }}</span>
              </div>
              <div class="meta">
                {{ row.occurred_on ? formatDate(row.occurred_on, locale) : t('imports.line', { n: row.row_number }) }}
                <template v-if="row.status === 'probable_duplicate'"> · {{ t('imports.probableHint') }}</template>
                <template v-if="row.error"> · {{ t(`imports.errors.${row.error}`) }}</template>
                <template v-if="row.match"> · {{ t('imports.looksLike', { name: row.match.description || '—', date: formatDate(row.match.occurred_on, locale) }) }}</template>
                <template v-if="row.before_opening"> · {{ t('imports.beforeOpening') }}</template>
              </div>
            </div>
            <div v-if="row.amount_cents !== null" class="val num" :class="row.amount_cents > 0 && 'pos'">{{ money(row.amount_cents) }}</div>
            <select v-if="choices[row.row_number]" v-model="choices[row.row_number]" class="choice" :aria-label="t('imports.choiceFor', { n: row.row_number })">
              <option v-if="row.match" value="match">{{ t('imports.choice.match') }}</option>
              <option value="import">{{ t('imports.choice.import') }}</option>
              <option value="skip">{{ t('imports.choice.skip') }}</option>
            </select>
          </li>
        </ul>
        <UiButton variant="primary" :loading="busy" :disabled="!online || (!totals.imported && !totals.matched)" @press="confirm">
          {{ t('imports.confirm', { imported: totals.imported, matched: totals.matched }) }}
        </UiButton>
      </template>

      <template v-if="data.batches.length">
        <h2 class="t-h3 section-title">{{ t('imports.history') }}</h2>
        <ul class="card entity-list" role="list">
          <li v-for="batch in data.batches" :key="batch.id" class="entity">
            <div class="grow">
              <div class="name">{{ batch.file_name }}</div>
              <div class="meta">{{ formatDate(batch.created_at.slice(0, 10), locale) }} · {{ t('imports.counts', batch.counts) }}</div>
            </div>
            <UiButton variant="ghost" size="sm" :disabled="!online" @press="undo(batch)">{{ t(undoing === batch.id ? 'imports.undoAgain' : 'common.undo') }}</UiButton>
          </li>
        </ul>
      </template>
    </template>
  </div>
</template>
