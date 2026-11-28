<script setup lang="ts">
import { Archive } from '@lucide/vue'

const props = defineProps<{
  record: Category | null
  categories: Category[]
  /** Tab that was open, used by a new root category. */
  kind: CategoryKind
  parentId?: string
}>()
const emit = defineEmits<{ saved: [kind: CategoryKind]; close: []; reload: []; archive: [] }>()

const { t } = useI18n()
const { show } = useToast()
const api = useApi()
const online = useOnline()
const { busy, failure, message, run, check } = useSubmit()

const newId = uuidv7()
const open = ref(true)
const parent = props.categories.find((item) => item.id === props.parentId)
const look = props.record ? categoryLook(props.record) : { icon: 'tag', color: parent ? categoryLook(parent).color : '#5CC8FF' }
const form = reactive({
  name: props.record?.name ?? '',
  kind: props.record?.kind ?? parent?.kind ?? props.kind,
  parent: props.record?.parent_id ?? props.parentId ?? '',
  color: look.color,
  icon: look.icon,
})
// Until the person picks them, a default category keeps null icon and color.
const picked = reactive({ color: false, icon: false })

const isDefault = !!props.record?.system_key
const hasChildren = !!props.record && props.categories.some((item) => item.parent_id === props.record!.id)
const kindFixed = !!props.record || !!parent

const defaultName = computed(() => (isDefault ? t(`categories.${props.record!.system_key}`) : ''))
const parents = computed(() => {
  const roots = props.categories.filter(
    (item) =>
      !item.parent_id && item.kind === form.kind && item.id !== props.record?.id &&
      (!item.archived_at || item.id === props.record?.parent_id),
  )
  return [
    { value: '', label: t('categoriesPage.noParent') },
    ...(hasChildren ? [] : roots.map((item) => ({ value: item.id, label: categoryName(item, t) }))),
  ]
})
const kinds = computed(() => (['expense', 'income'] as const).map((value) => ({ value, label: t(`kinds.${value}`) })))

watch(() => form.kind, () => (form.parent = ''))
watch(open, (value) => {
  if (!value) emit('close')
})

function pick(field: 'color' | 'icon', value: string) {
  form[field] = value
  picked[field] = true
}

// Arrows move inside the color and icon radio groups.
function arrows(event: KeyboardEvent) {
  const step = ['ArrowRight', 'ArrowDown'].includes(event.key) ? 1 : ['ArrowLeft', 'ArrowUp'].includes(event.key) ? -1 : 0
  if (!step) return
  event.preventDefault()
  const buttons = [...(event.currentTarget as HTMLElement).querySelectorAll('button')]
  const next = buttons[(buttons.indexOf(event.target as HTMLButtonElement) + step + buttons.length) % buttons.length]
  next?.focus()
  next?.click()
}

const checkedColor = computed(() => CATEGORY_COLORS.find(([value]) => value === form.color)?.[0] ?? CATEGORY_COLORS[0][0])
const checkedIcon = computed(() => CATEGORY_ICONS.find((value) => value === form.icon) ?? CATEGORY_ICONS[0])

function save() {
  if (!check({ name: !form.name.trim() && !isDefault && 'nameRequired' })) return

  return run(async () => {
    const siblings = props.categories.filter((item) => item.kind === form.kind)
    const body: CategoryFields = {
      parent_id: form.parent || null,
      kind: form.kind,
      name: form.name.trim() || null,
      icon: picked.icon ? form.icon : props.record ? props.record.icon : form.icon,
      color: picked.color ? form.color : props.record ? props.record.color : form.color,
      sort_order: props.record?.sort_order ?? nextSortOrder(siblings),
      archived_at: props.record?.archived_at ?? null,
    }
    if (props.record) {
      await api.request('PUT', apiPath`/categories/${props.record.id}`, { body, version: props.record.sync_version })
    } else {
      await api.request('POST', '/categories', { body: { id: newId, ...body } })
    }
    show(t(props.record ? 'categoriesPage.saved' : 'categoriesPage.created'))
    emit('saved', form.kind)
  })
}

const title = computed(() => t(`categoriesPage.${props.record ? 'edit' : parent ? 'newChild' : 'new'}`))
</script>

<template>
  <UiModal v-model:open="open" :title="title" :locked="busy">
    <form class="form" novalidate @submit.prevent="save">
      <FinanceFormFailure :failure="failure" @reload="emit('reload')" />
      <UiBanner v-if="isDefault" icon="shield" :title="t('categoriesPage.defaultTitle')">{{ t('categoriesPage.defaultText') }}</UiBanner>
      <UiField v-model="form.name" :label="t('categoriesPage.name')" :placeholder="defaultName || t('categoriesPage.namePlaceholder')" maxlength="80" :hint="isDefault ? t('categoriesPage.defaultNameHint') : undefined" :error="message('name')" />
      <div v-if="!kindFixed" class="field">
        <span class="field-label" aria-hidden="true">{{ t('categoriesPage.type') }}</span>
        <UiSegmented v-model="form.kind" class="start" :label="t('categoriesPage.type')" :options="kinds" />
        <span class="hint">{{ t('categoriesPage.typeFixedAfter') }}</span>
      </div>
      <UiSelect v-else :model-value="form.kind" :label="t('categoriesPage.type')" :options="kinds" locked :hint="t(parent && !record ? 'categoriesPage.typeFromParent' : 'categoriesPage.typeImmutable')" :error="message('kind')" />
      <UiSelect v-model="form.parent" :label="t('categoriesPage.parent')" :options="parents" :locked="hasChildren" :hint="hasChildren ? t('categoriesPage.hasChildren') : undefined" :error="message('parent_id')" />
      <div class="field">
        <span class="field-label" aria-hidden="true">{{ t('categoriesPage.color') }}</span>
        <div class="swatches" role="radiogroup" :aria-label="t('categoriesPage.color')" @keydown="arrows">
          <button v-for="[value, key] in CATEGORY_COLORS" :key="value" type="button" role="radio" :aria-checked="form.color === value" :aria-label="t(`categoriesPage.colors.${key}`)" :title="t(`categoriesPage.colors.${key}`)" :tabindex="checkedColor === value ? 0 : -1" :style="{ '--c': value }" @click="pick('color', value)" />
        </div>
      </div>
      <div class="field">
        <span class="field-label" aria-hidden="true">{{ t('categoriesPage.icon') }}</span>
        <div class="icons-pick" role="radiogroup" :aria-label="t('categoriesPage.icon')" @keydown="arrows">
          <button v-for="value in CATEGORY_ICONS" :key="value" type="button" role="radio" :aria-checked="form.icon === value" :aria-label="t(`categoriesPage.icons.${value}`)" :title="t(`categoriesPage.icons.${value}`)" :tabindex="checkedIcon === value ? 0 : -1" @click="pick('icon', value)">
            <component :is="categoryIcon(value)" aria-hidden="true" />
          </button>
        </div>
      </div>
      <div class="modal-foot">
        <UiButton v-if="record && !record.archived_at" variant="ghost" class="left" :disabled="busy || !online" @press="emit('archive')">
          <Archive aria-hidden="true" />{{ t('common.archive') }}
        </UiButton>
        <UiButton variant="ghost" :disabled="busy" @press="open = false">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t(record ? 'common.save' : 'categoriesPage.create') }}</UiButton>
      </div>
    </form>
  </UiModal>
</template>
