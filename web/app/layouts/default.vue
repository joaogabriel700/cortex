<script setup lang="ts">
const { t } = useI18n()
const route = useRoute()
const session = useSession()
const { show } = useToast()
const online = useOnline()

const preferencesOpen = ref(false)
const preferencesMode = ref<'preferences' | 'more'>('preferences')
const profileOpen = ref(false)

function openProfile() {
  preferencesOpen.value = false
  profileOpen.value = true
}

const current = computed(() => [...MODULES, IDEAS].find((item) => isActive(item, route.path)))
const inFinance = computed(() => current.value?.key === 'finance')
// Only these screens read and write records.
const hasRecords = computed(() => inFinance.value || ['tasks', 'studies', 'goals', 'career', 'ideas'].includes(current.value?.key ?? ''))

function openPreferences(mode: 'preferences' | 'more') {
  preferencesMode.value = mode
  preferencesOpen.value = true
}

async function logout() {
  preferencesOpen.value = false
  try {
    await session.logout()
  } catch (error) {
    show(t(`errors.${describeFailure(error).key}`), { tone: 'danger' })
  }
}

async function retrySession() {
  await session.ensure()
  if (session.status.value === 'out') await navigateTo('/login', { replace: true })
}
</script>

<template>
  <div class="app">
    <a class="skip-link" href="#content">{{ t('common.skipToContent') }}</a>
    <AppSidebar @preferences="openPreferences('preferences')" @profile="openProfile" @logout="logout" />
    <main id="content" class="main" tabindex="-1">
      <header class="topbar">
        <img class="show-m" src="/icons/cortex-mark.svg" alt="" width="28" height="28">
        <div v-if="current">
          <span v-if="inFinance" class="t-eyebrow hide-m">{{ t('nav.module') }}</span>
          <div class="t-h3">{{ t(`nav.${current.key}`) }}</div>
        </div>
      </header>
      <div class="container" :class="hasRecords && route.path !== '/financas/extrato' && 'narrow'">
        <template v-if="session.status.value === 'in'">
          <FinanceSubnav v-if="inFinance" />
          <UiBanner v-if="hasRecords && !online" tone="warning" icon="offline" class="offline-note" role="status">
            {{ t('states.offline') }}
          </UiBanner>
          <slot />
        </template>
        <UiLoadError v-else-if="session.status.value === 'unavailable'" @retry="retrySession" />
      </div>
    </main>
    <AppBottomNav @more="openPreferences('more')" />
    <AppPreferencesModal v-model:open="preferencesOpen" :mode="preferencesMode" @profile="openProfile" @logout="logout" />
    <AppProfileModal v-if="profileOpen && session.status.value === 'in'" @close="profileOpen = false" />
    <UiToaster />
  </div>
</template>
