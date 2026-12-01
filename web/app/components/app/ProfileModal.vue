<script setup lang="ts">
const emit = defineEmits<{ close: [] }>()

const { t } = useI18n()
const { show } = useToast()
const online = useOnline()
const session = useSession()
const { busy, failure, message, run, check } = useSubmit()

const open = ref(true)
const name = ref(session.user.value?.name ?? '')

watch(open, (value) => {
  if (!value) emit('close')
})

function save() {
  if (!check({ name: !name.value.trim() && 'nameRequired' })) return

  return run(async () => {
    await session.rename(name.value.trim())
    show(t('profile.saved'))
    open.value = false
  })
}
</script>

<template>
  <UiModal v-model:open="open" :title="t('profile.title')" :locked="busy">
    <form class="form" novalidate @submit.prevent="save">
      <FinanceFormFailure :failure="failure" />
      <UiField v-model="name" :label="t('profile.name')" maxlength="120" autocomplete="name" :error="message('name')" />
      <UiField :model-value="session.user.value?.email ?? ''" :label="t('auth.email')" :hint="t('profile.emailHint')" type="email" readonly />
      <div class="modal-foot">
        <UiButton variant="ghost" :disabled="busy" @press="open = false">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t('common.save') }}</UiButton>
      </div>
    </form>
    <details class="profile-section">
      <summary>{{ t('profile.changePassword') }}</summary>
      <AppPasswordForm @done="open = false" />
    </details>
    <details class="profile-section">
      <summary>{{ t('profile.exportTitle') }}</summary>
      <AppExportData />
    </details>
  </UiModal>
</template>
