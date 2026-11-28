<script setup lang="ts">
const { t } = useI18n()
const route = useRoute()

const preferencesOpen = ref(false)
const preferencesMode = ref<'effects' | 'more'>('effects')

const current = computed(() => MODULES.find((item) => item.to === route.path))

function openPreferences(mode: 'effects' | 'more') {
  preferencesMode.value = mode
  preferencesOpen.value = true
}
</script>

<template>
  <div class="app">
    <a class="skip-link" href="#content">{{ t('common.skipToContent') }}</a>
    <AppSidebar @preferences="openPreferences('effects')" />
    <main id="content" class="main" tabindex="-1">
      <header class="topbar">
        <img class="show-m" src="/icons/cortex-mark.svg" alt="" width="28" height="28">
        <h1 v-if="current" class="t-h3">{{ t(`nav.${current.key}`) }}</h1>
      </header>
      <div class="container"><slot /></div>
    </main>
    <AppBottomNav @more="openPreferences('more')" />
    <AppPreferencesModal v-model:open="preferencesOpen" :mode="preferencesMode" />
    <UiToaster />
  </div>
</template>
