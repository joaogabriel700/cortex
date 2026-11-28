<script setup lang="ts">
import { Sparkles } from '@lucide/vue'

defineEmits<{ preferences: [] }>()

const { t } = useI18n()
const soon = useSoon()

const soonLabel = (key: NavItem['key']) => t('nav.soonLabel', { name: t(`nav.${key}`) })
</script>

<template>
  <aside class="sidebar">
    <div class="brand"><img src="/icons/cortex-mark.svg" alt="" width="30" height="30"><b>cortex</b></div>
    <nav class="nav" :aria-label="t('nav.main')">
      <!-- aria-label and title keep the name when the sidebar shows icons only. -->
      <template v-for="item in MODULES" :key="item.key">
        <NuxtLink v-if="item.to" :to="item.to" :style="{ '--mod': item.color }" :aria-label="t(`nav.${item.key}`)" :title="t(`nav.${item.key}`)">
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
      <UiButton variant="ghost" :label="t('preferences.effects')" :title="t('preferences.effects')" @press="$emit('preferences')">
        <Sparkles aria-hidden="true" /><span class="lbl">{{ t('preferences.effects') }}</span>
      </UiButton>
    </div>
  </aside>
</template>
