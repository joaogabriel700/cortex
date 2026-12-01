<script setup lang="ts">
const emit = defineEmits<{ done: [] }>()

const { t } = useI18n()
const { show } = useToast()
const api = useApi()
const online = useOnline()
const { busy, failure, message, run, check } = useSubmit()

const form = reactive({ current: '', password: '', confirmation: '' })

function save() {
  const valid = check({
    current_password: !form.current && 'required',
    password: [...form.password].length < 12 ? 'password_policy' : form.password === form.current && 'same_password',
    password_confirmation: form.password !== form.confirmation && 'password_mismatch',
  })
  if (!valid) return

  return run(async () => {
    await api.request('POST', '/account/password', {
      body: { current_password: form.current, password: form.password, password_confirmation: form.confirmation },
    })
    Object.assign(form, { current: '', password: '', confirmation: '' })
    show(t('profile.passwordChanged'))
    emit('done')
  })
}
</script>

<template>
  <form class="form" novalidate @submit.prevent="save">
    <FinanceFormFailure :failure="failure" />
    <UiField v-model="form.current" type="password" autocomplete="current-password" :label="t('profile.currentPassword')" :error="message('current_password')" />
    <UiField v-model="form.password" type="password" autocomplete="new-password" :label="t('profile.newPassword')" :hint="t('profile.passwordHint')" :error="message('password')" />
    <UiField v-model="form.confirmation" type="password" autocomplete="new-password" :label="t('profile.repeatPassword')" :error="message('password_confirmation')" />
    <UiButton type="submit" variant="primary" :loading="busy" :disabled="!online">{{ t('profile.changePassword') }}</UiButton>
  </form>
</template>
