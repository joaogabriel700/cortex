<script setup lang="ts">
const props = defineProps<{ record: Course | null }>()
const emit = defineEmits<{ saved: []; close: [] }>()

const { t, locale } = useI18n()
const { show } = useToast()
const api = useApi()
const online = useOnline()
const { busy, failure, message, run, check } = useSubmit()

const newId = uuidv7()
const open = ref(true)
const current = props.record
const form = reactive({
  name: current?.name ?? '',
  area: current?.area ?? '',
  platform: current?.platform ?? '',
  link: current?.link ?? '',
  price: current?.price_cents != null ? centsToInput(current.price_cents, locale.value) : '',
  priority: String(current?.priority ?? 2),
  stage: (current?.stage ?? 'wishlist') as string,
})
const stages = computed(() => STAGES.map((value) => ({ value, label: t(`studies.stages.${value}`) })))
const priorities = computed(() => [1, 2, 3].map((value) => ({ value: String(value), label: t(`goals.priorities.${value}`) })))

watch(open, (value) => {
  if (!value) emit('close')
})

function save() {
  const price = form.price.trim() ? parseCents(form.price, locale.value) : null
  const valid = check({
    name: !form.name.trim() && 'nameRequired',
    price_cents: !!form.price.trim() && (price === null || price < 0) && 'money',
    link: !!form.link.trim() && !isWebLink(form.link.trim()) && 'webLink',
  })
  if (!valid) return

  return run(async () => {
    const body: CourseFields = {
      name: form.name.trim(), area: form.area.trim() || null, platform: form.platform.trim() || null,
      link: form.link.trim() || null, price_cents: price, currency: current?.currency ?? 'BRL',
      priority: Number(form.priority), stage: form.stage as Stage,
    }
    if (current) await api.request('PUT', apiPath`/courses/${current.id}`, { body, version: current.sync_version })
    else await api.request('POST', '/courses', { body: { id: newId, ...body } })
    show(t('tasks.saved'))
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
    await api.request('DELETE', apiPath`/courses/${current!.id}`, { version: current!.sync_version })
    show(t('cards.removed'), { tone: 'info' })
    emit('saved')
  })
}
</script>

<template>
  <UiModal v-model:open="open" :title="t(record ? 'studies.editCourse' : 'studies.newCourse')" :locked="busy">
    <form class="form" novalidate @submit.prevent="save">
      <FinanceFormFailure :failure="failure" />
      <UiField v-model="form.name" :label="t('accounts.name')" maxlength="160" :error="message('name')" />
      <div class="two">
        <UiField v-model="form.area" :label="t('tasks.area')" :note="t('common.optional')" maxlength="40" />
        <UiField v-model="form.platform" :label="t('studies.platform')" :note="t('common.optional')" maxlength="80" />
      </div>
      <UiField v-model="form.link" :label="t('goals.link')" :note="t('common.optional')" type="url" maxlength="500" :error="message('link')" />
      <UiField v-model="form.price" :label="t('goals.price')" :note="t('common.optional')" prefix="R$" inputmode="decimal" :error="message('price_cents')" />
      <div class="two">
        <UiSelect v-model="form.stage" :label="t('studies.stage')" :options="stages" />
        <UiSelect v-model="form.priority" :label="t('goals.priority')" :options="priorities" />
      </div>
      <div class="modal-foot">
        <UiButton v-if="record" variant="danger" class="left" :disabled="busy || !online" @press="remove">{{ t(removing ? 'recurrences.deleteAgain' : 'common.delete') }}</UiButton>
        <UiButton variant="ghost" :disabled="busy" @press="open = false">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t('common.save') }}</UiButton>
      </div>
    </form>
  </UiModal>
</template>
