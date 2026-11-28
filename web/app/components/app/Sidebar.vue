<script setup lang="ts">
import { LogOut, Settings } from '@lucide/vue'

defineEmits<{ preferences: []; logout: [] }>()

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
      <button v-if="user" type="button" class="user" :aria-label="t('auth.logoutAs', { name: user.name })" :title="t('auth.logout')" @click="$emit('logout')">
        <span class="avatar" aria-hidden="true">{{ initials }}</span>
        <div><b>{{ user.name }}</b><small>{{ t('auth.logout') }}</small></div>
        <LogOut class="lbl" :size="16" aria-hidden="true" />
      </button>
    </div>
  </aside>
</template>
