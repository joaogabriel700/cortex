<script setup lang="ts">
import { Eye, EyeOff, Lock, Mail } from '@lucide/vue'

definePageMeta({ layout: false })

const { t, locale, setLocale } = useI18n()
const session = useSession()
const online = useOnline()

useHead({ title: () => t('auth.title') })

type Notice = 'invalid' | 'rate' | 'closed' | 'network' | 'unknown'

const email = ref('')
const password = ref('')
const reveal = ref(false)
const sending = ref(false)
const notice = ref<Notice | null>(session.closed.value ? 'closed' : null)
const errors = reactive({ email: false, password: false })
const emailField = useTemplateRef<{ focus: () => void }>('emailField')
const passwordField = useTemplateRef<{ focus: () => void }>('passwordField')
// Only where the hero column is visible.
const wide = window.matchMedia('(min-width: 901px)')
const showScene = ref(wide.matches)
const onWidth = () => (showScene.value = wide.matches)

// Time left of "too many attempts", from Retry-After.
const waiting = ref(0)
const waitedFrom = ref(0)
let timer: ReturnType<typeof setInterval> | undefined
const clock = (seconds: number) => `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`

function block(seconds: number) {
  clearInterval(timer)
  const until = Date.now() + seconds * 1000
  waiting.value = waitedFrom.value = seconds
  timer = setInterval(() => {
    waiting.value = Math.max(0, Math.ceil((until - Date.now()) / 1000))
    if (waiting.value) return
    clearInterval(timer)
    notice.value = null
  }, 500)
}

onMounted(() => wide.addEventListener('change', onWidth))
onBeforeUnmount(() => {
  clearInterval(timer)
  wide.removeEventListener('change', onWidth)
})

const banner = computed(() => {
  if (!online.value) return { tone: 'warning', icon: 'offline', key: 'offline' } as const
  if (notice.value === 'invalid') return { tone: 'danger', icon: 'alert', key: 'invalid' } as const
  if (notice.value === 'rate') return { tone: 'warning', icon: 'clock', key: 'rate' } as const
  if (notice.value === 'closed') return { tone: 'info', icon: 'info', key: 'closed' } as const
  if (notice.value === 'network') return { tone: 'warning', icon: 'offline', key: 'network' } as const
  if (notice.value === 'unknown') return { tone: 'danger', icon: 'triangle', key: 'unknown' } as const
  return null
})

const languages = computed(() => [
  { value: 'pt-BR' as const, label: 'PT', ariaLabel: 'Português (Brasil)', lang: 'pt-BR' },
  { value: 'en' as const, label: 'EN', ariaLabel: 'English', lang: 'en' },
])
const language = computed({
  get: () => locale.value,
  set: (value) => void setLocale(value),
})

async function submit() {
  if (sending.value || waiting.value || !online.value) return
  notice.value = null
  errors.email = !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim())
  errors.password = !password.value
  if (errors.email) return emailField.value?.focus()
  if (errors.password) return passwordField.value?.focus()

  sending.value = true
  try {
    await session.login(email.value.trim(), password.value)
    password.value = ''
    await navigateTo('/', { replace: true })
  } catch (error) {
    const code = error instanceof ApiError ? error.code : ''
    const status = error instanceof ApiError ? error.status : -1
    if (code === 'invalid_credentials') {
      // The same message for a wrong e-mail and a wrong password.
      notice.value = 'invalid'
      password.value = ''
      await nextTick()
      passwordField.value?.focus()
    } else if (status === 429) {
      notice.value = 'rate'
      block(error instanceof ApiError && error.retryAfter ? error.retryAfter : 60)
    } else if (code === 'account_deletion_due') {
      notice.value = 'closed'
    } else if (code === 'validation_failed') {
      errors.email = true
      emailField.value?.focus()
    } else {
      notice.value = status === 0 ? 'network' : 'unknown'
    }
  } finally {
    sending.value = false
  }
}
</script>

<template>
  <main class="login">
    <section class="login-hero" aria-hidden="true">
      <div class="brand"><img src="/icons/cortex-mark.svg" alt="" width="30" height="30"><b>cortex</b></div>
      <AppNeuralScene v-if="showScene" :nodes="110" :progress="0.7" />
      <div v-else />
      <div>
        <h2>
          <i18n-t keypath="auth.heroTitle" tag="span">
            <template #highlight><span class="t-grad">{{ t('auth.heroHighlight') }}</span></template>
          </i18n-t>
        </h2>
        <p class="muted">{{ t('auth.heroText') }}</p>
      </div>
    </section>
    <section class="login-main">
      <div class="login-top">
        <UiSegmented v-model="language" class="lang" label="Idioma / Language" :options="languages" />
      </div>
      <div class="login-card">
        <img src="/icons/cortex-mark.svg" width="52" height="52" alt="Cortex">
        <h1>{{ t('auth.title') }}</h1>
        <p class="muted login-sub">{{ t('auth.subtitle') }}</p>
        <div role="alert" class="login-alert">
          <UiBanner v-if="banner" :tone="banner.tone" :icon="banner.icon" :title="t(`auth.notice.${banner.key}.title`)">
            {{ t(`auth.notice.${banner.key}.text`, { time: clock(waitedFrom) }) }}
          </UiBanner>
        </div>
        <form class="form" novalidate @submit.prevent="submit">
          <UiField ref="emailField" v-model="email" type="email" autocomplete="username" maxlength="254" :label="t('auth.email')" :error="errors.email ? t('auth.emailError') : undefined" @input="errors.email = false">
            <template #icon><Mail aria-hidden="true" /></template>
          </UiField>
          <UiField ref="passwordField" v-model="password" :type="reveal ? 'text' : 'password'" autocomplete="current-password" maxlength="200" :label="t('auth.password')" :error="errors.password ? t('auth.passwordError') : undefined" @input="errors.password = false">
            <template #icon><Lock aria-hidden="true" /></template>
            <template #suffix>
              <button type="button" class="eye" :aria-pressed="reveal" :aria-label="t('auth.showPassword')" @click="reveal = !reveal">
                <component :is="reveal ? EyeOff : Eye" aria-hidden="true" />
              </button>
            </template>
          </UiField>
          <UiButton type="submit" variant="primary" size="lg" :loading="sending" :disabled="!online || waiting > 0">
            {{ waiting ? t('auth.wait', { time: clock(waiting) }) : t('auth.submit') }}
          </UiButton>
        </form>
      </div>
    </section>
  </main>
</template>
