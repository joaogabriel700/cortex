<script setup lang="ts">
import { LogOut, Settings } from '@lucide/vue'

defineEmits<{ preferences: []; profile: []; logout: [] }>()

const { t } = useI18n()
const route = useRoute()
const soon = useSoon()
const { user } = useSessionState()

const soonLabel = (key: NavItem['key']) => t('nav.soonLabel', { name: t(`nav.${key}`) })
const initials = computed(() =>
  (user.value?.name ?? '').split(/\s+/).filter(Boolean).slice(0, 2).map((part) => part[0]!.toUpperCase()).join(''),
)
</script>

<template>
  <aside class="sidebar">
    <div class="brand"><img src="/icons/cortex-mark.svg" alt="" width="30" height="30"><b>cortex</b></div>
    <nav class="nav" :aria-label="t('nav.main')">
      <!-- aria-label and title keep the name when the sidebar shows icons only. -->
      <template v-for="item in MODULES" :key="item.key">
        <NuxtLink v-if="item.to" :to="item.to" :style="{ '--mod': item.color }" :aria-current="isActive(item, route.path) ? 'page' : undefined" :aria-label="t(`nav.${item.key}`)" :title="t(`nav.${item.key}`)">
          <component :is="item.icon" aria-hidden="true" />
          <span class="lbl">{{ t(`nav.${item.key}`) }}</span>
          <span v-if="item.key !== 'today'" class="dot" aria-hidden="true" />
        </NuxtLink>
        <button v-else type="button" :style="{ '--mod': item.color }" :aria-label="soonLabel(item.key)" :title="soonLabel(item.key)" @click="soon(t(`nav.${item.key}`))">
          <component :is="item.icon" aria-hidden="true" />
          <span class="lbl">{{ t(`nav.${item.key}`) }}</span>
          <span class="soon">{{ t('nav.soon') }}</span>
        </button>
      </template>
      <div class="nav-label t-eyebrow">{{ t('nav.capture') }}</div>
      <button type="button" :aria-label="soonLabel(IDEAS.key)" :title="soonLabel(IDEAS.key)" @click="soon(t('nav.ideas'))">
        <component :is="IDEAS.icon" aria-hidden="true" />
        <span class="lbl">{{ t('nav.ideas') }}</span>
        <span class="soon">{{ t('nav.soon') }}</span>
      </button>
    </nav>
    <div class="sidebar-foot">
      <UiButton variant="ghost" :label="t('preferences.title')" :title="t('preferences.title')" @press="$emit('preferences')">
        <Settings aria-hidden="true" /><span class="lbl">{{ t('preferences.title') }}</span>
      </UiButton>
      <div v-if="user" class="user-row">
        <button type="button" class="user" aria-haspopup="dialog" :aria-label="t('profile.open', { name: user.name })" :title="t('profile.title')" @click="$emit('profile')">
          <span class="avatar" aria-hidden="true">{{ initials }}</span>
          <div><b>{{ user.name }}</b><small>{{ user.email }}</small></div>
        </button>
        <UiButton variant="ghost" size="sm" icon-only :label="t('auth.logoutAs', { name: user.name })" :title="t('auth.logout')" @press="$emit('logout')">
          <LogOut aria-hidden="true" />
        </UiButton>
      </div>
    </div>
  </aside>
</template>
