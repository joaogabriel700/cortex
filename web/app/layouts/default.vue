<script setup lang="ts">
import { Bell, Search } from '@lucide/vue'

const { t, locale } = useI18n()
const route = useRoute()
const session = useSession()
const { show } = useToast()
const online = useOnline()

const preferencesOpen = ref(false)
const preferencesMode = ref<'preferences' | 'more'>('preferences')
const profileOpen = ref(false)
const noticesOpen = ref(false)
const notices = useNotices()
notices.watchNotices()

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

const { staleSince, pending } = useOfflineState()
const queueOpen = ref(false)
const leaving = ref(false)
const rejected = computed(() => pending.value.filter((op) => op.state === 'rejected').length)
const savedAt = computed(() => (staleSince.value ? new Intl.DateTimeFormat(locale.value, { dateStyle: 'short', timeStyle: 'short' }).format(new Date(staleSince.value)) : ''))

async function logout() {
  preferencesOpen.value = false
  // Signing out would leave unsent changes behind: ask first.
  if (pending.value.length && !leaving.value) {
    leaving.value = true
    return
  }
  leaving.value = false
  try {
    const user = session.user.value?.id
    await session.logout()
    // Only after signing out really happened: if it fails, what was not sent stays.
    if (user) {
      await outbox.discardAll(user)
      pending.value = []
    }
  } catch (error) {
    show(t(`errors.${describeFailure(error).key}`), { tone: 'danger' })
  }
}

// Ctrl+K (or ⌘K) opens the command palette anywhere once signed in.
const paletteOpen = ref(false)
function onKey(event: KeyboardEvent) {
  if ((event.ctrlKey || event.metaKey) && !event.altKey && event.key.toLowerCase() === 'k' && session.status.value === 'in') {
    event.preventDefault()
    paletteOpen.value = true
  }
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))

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
        <div class="spacer" />
        <button v-if="session.status.value === 'in'" type="button" class="notice-bell" aria-haspopup="dialog" aria-keyshortcuts="Control+K" :aria-label="t('palette.open')" :title="t('palette.open')" @click="paletteOpen = true">
          <Search aria-hidden="true" />
        </button>
        <button v-if="session.status.value === 'in'" type="button" class="notice-bell" :aria-label="t('notices.open', { count: notices.unseen.value })" @click="noticesOpen = true">
          <Bell aria-hidden="true" />
          <span v-if="notices.unseen.value" class="notice-count" aria-hidden="true">{{ notices.unseen.value > 99 ? '99+' : notices.unseen.value }}</span>
        </button>
      </header>
      <div class="container" :class="hasRecords && route.path !== '/financas/extrato' && 'narrow'">
        <template v-if="session.status.value === 'in'">
          <FinanceSubnav v-if="inFinance" />
          <UiBanner v-if="!online || staleSince" tone="warning" icon="offline" class="offline-note" role="status">
            {{ staleSince ? t('offline.stale', { date: savedAt }) : t('offline.banner') }}
          </UiBanner>
          <button v-if="pending.length" type="button" class="chip pick outbox-chip" :class="{ neg: rejected > 0 }" @click="queueOpen = true">
            {{ t('offline.pendingCount', { count: pending.length }) }}<template v-if="rejected"> · {{ t('offline.rejectedCount', { count: rejected }) }}</template>
          </button>
          <slot />
        </template>
        <UiLoadError v-else-if="session.status.value === 'unavailable'" @retry="retrySession" />
      </div>
    </main>
    <AppBottomNav @more="openPreferences('more')" />
    <AppPreferencesModal v-model:open="preferencesOpen" :mode="preferencesMode" @profile="openProfile" @logout="logout" />
    <AppProfileModal v-if="profileOpen && session.status.value === 'in'" @close="profileOpen = false" />
    <UiModal v-if="queueOpen" v-model:open="queueOpen" :title="t('offline.title')">
      <OfflineList v-if="pending.length" :ops="pending" />
      <p v-else class="muted">{{ t('offline.empty') }}</p>
    </UiModal>
    <UiConfirm v-if="leaving" :title="t('offline.leaveTitle')" :confirm="t('offline.leave')" danger @confirm="logout" @cancel="leaving = false">
      <p>{{ t('offline.leaveText', { count: pending.length }) }}</p>
    </UiConfirm>
    <AppNoticesModal v-if="noticesOpen && session.status.value === 'in'" @close="noticesOpen = false" />
    <AppCommandPalette v-if="session.status.value === 'in'" v-model:open="paletteOpen" />
    <UiToaster />
  </div>
</template>
