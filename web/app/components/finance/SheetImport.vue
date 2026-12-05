<script setup lang="ts">
// The person's own workbook (investments, contributions, things to buy): each sheet is taken as
// what its name suggests, and the person can change the kind and the columns before importing.
type Kind = 'products' | 'contributions' | 'wishes' | 'ignore'
type Row = { row_number: number; status: 'new' | 'duplicate' | 'error'; error: string | null; label: string; amount_cents: number | null; date?: string | null; direction?: string }
type Sheet = { name: string; kind: Kind; columns: string[]; mapping: Record<string, string | null>; missing: string[]; rows: Row[] }
type Counts = Record<'products' | 'contributions' | 'wishes', { imported: number; duplicate: number; error: number }>

const FIELDS: Record<Exclude<Kind, 'ignore'>, string[]> = {
  products: ['name', 'opening', 'date', 'goal'],
  contributions: ['date', 'product', 'amount', 'type'],
  wishes: ['name', 'price', 'link', 'priority'],
}

const emit = defineEmits<{ done: [] }>()
const { t, locale } = useI18n()
const api = useApi()
const online = useOnline()
const { show } = useToast()
const { busy, failure, run, reset } = useSubmit()

const file = shallowRef<{ file_name: string; content: string } | null>(null)
const sheets = ref<Sheet[]>([])
const stale = ref(false)
const tooLarge = ref(false)

async function pick(event: Event) {
  const chosen = (event.target as HTMLInputElement).files?.[0]
  reset()
  file.value = null
  sheets.value = []
  tooLarge.value = !!chosen && chosen.size > 1_400_000
  if (!chosen || tooLarge.value) return
  file.value = { file_name: chosen.name.slice(0, 255), content: toBase64(await chosen.arrayBuffer()) }
  await inspect(false)
}

const mapping = () =>
  Object.fromEntries(sheets.value.map((sheet) => [sheet.name, { kind: sheet.kind, columns: sheet.kind === 'ignore' ? {} : sheet.mapping }]))

function inspect(mapped = true) {
  if (!file.value) return
  return run(async () => {
    const body = { ...file.value!, mapping: mapped ? mapping() : null }
    sheets.value = (await api.request<{ data: { sheets: Sheet[] } }>('POST', '/imports/sheet/inspect', { body })).data.sheets
    stale.value = false
  })
}

function setKind(sheet: Sheet, kind: string) {
  sheet.kind = kind as Kind
  sheet.mapping = kind === 'ignore' ? {} : Object.fromEntries(FIELDS[kind as Exclude<Kind, 'ignore'>].map((f) => [f, sheet.mapping[f] ?? null]))
  stale.value = true
}

function setColumn(sheet: Sheet, field: string, column: string) {
  sheet.mapping[field] = column || null
  stale.value = true
}

const kinds = computed(() => (['products', 'contributions', 'wishes', 'ignore'] as const).map((value) => ({ value, label: t(`sheetImport.kinds.${value}`) })))
const columnOptions = (sheet: Sheet) => [{ value: '', label: t('imports.none') }, ...sheet.columns.filter(Boolean).map((name) => ({ value: name, label: name }))]
const fresh = computed(() => sheets.value.reduce((sum, sheet) => sum + (sheet.kind === 'ignore' ? 0 : sheet.rows.filter((row) => row.status === 'new').length), 0))
const money = (cents: number) => formatMoney(cents, locale.value, 'BRL')

function save() {
  return run(async () => {
    const counts = (await api.request<{ data: { counts: Counts } }>('POST', '/imports/sheet', { body: { ...file.value!, mapping: mapping() } })).data.counts
    show(t('sheetImport.done', { products: counts.products.imported, contributions: counts.contributions.imported, wishes: counts.wishes.imported }))
    file.value = null
    sheets.value = []
    emit('done')
  })
}
</script>

<template>
  <section>
    <h2 class="t-h3 section-title">{{ t('sheetImport.title') }}</h2>
    <p class="muted">{{ t('sheetImport.subtitle') }}</p>
    <form class="card form" novalidate @submit.prevent="inspect()">
      <FinanceFormFailure :failure="failure" />
      <label class="field"><span>{{ t('sheetImport.file') }}</span><input type="file" accept=".xlsx" :disabled="busy || !online" @change="pick"></label>
      <p v-if="tooLarge" class="neg" role="alert">{{ t('sheetImport.tooLarge') }}</p>
      <div v-for="sheet in sheets" :key="sheet.name" class="sheet">
        <UiSelect :model-value="sheet.kind" :label="sheet.name" :options="kinds" @update:model-value="setKind(sheet, $event)" />
        <div v-if="sheet.kind !== 'ignore'" class="two">
          <UiSelect
            v-for="field in FIELDS[sheet.kind]" :key="field" :model-value="sheet.mapping[field] ?? ''" :label="t(`sheetImport.fields.${field}`)"
            :options="columnOptions(sheet)" @update:model-value="setColumn(sheet, field, $event)"
          />
        </div>
        <p v-if="sheet.missing.length && !stale" class="neg">{{ t('sheetImport.missing', { fields: sheet.missing.map((f) => t(`sheetImport.fields.${f}`)).join(', ') }) }}</p>
        <ul v-if="sheet.kind !== 'ignore' && sheet.rows.length && !stale" class="entity-list" role="list">
          <li v-for="row in sheet.rows" :key="row.row_number" class="entity" :class="row.status !== 'new' && 'archived'">
            <div class="grow">
              <div class="name">
                {{ row.label || t('imports.line', { n: row.row_number }) }}
                <span class="badge" :class="row.status === 'new' ? 'badge-success' : row.status === 'error' ? 'badge-danger' : 'badge-neutral'">{{ t(`imports.status.${row.status}`) }}</span>
              </div>
              <div class="meta">
                {{ row.date ? formatDate(row.date, locale) : t('imports.line', { n: row.row_number }) }}
                <template v-if="row.direction"> · {{ t(`sheetImport.${row.direction}`) }}</template>
                <template v-if="row.error"> · {{ t(`sheetImport.errors.${row.error}`) }}</template>
              </div>
            </div>
            <div v-if="row.amount_cents !== null && row.amount_cents !== undefined" class="val num">{{ money(row.amount_cents) }}</div>
          </li>
        </ul>
      </div>
      <UiButton v-if="file && stale" type="submit" variant="secondary" :loading="busy" :disabled="!online">{{ t('imports.preview') }}</UiButton>
      <UiButton v-if="file && sheets.length && !stale" variant="primary" :loading="busy" :disabled="!online || !fresh" @press="save">
        {{ t('sheetImport.confirm', { n: fresh }) }}
      </UiButton>
    </form>
  </section>
</template>

<style scoped>
.sheet { display: grid; gap: var(--space-2, 8px); padding-block: var(--space-2, 8px); border-top: 1px solid var(--border, #8883); }
</style>
