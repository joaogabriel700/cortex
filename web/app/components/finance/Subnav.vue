<script setup lang="ts">
const { t } = useI18n()
const route = useRoute()
const nav = useTemplateRef<HTMLElement>('nav')

// On a phone the row scrolls: keep the open section in view.
onMounted(() => nav.value?.querySelector('[aria-current="page"]')?.scrollIntoView({ block: 'nearest', inline: 'nearest' }))

const sections = FINANCE_SECTIONS
</script>

<template>
  <nav ref="nav" class="subnav" :aria-label="t('finance.sections')">
    <NuxtLink v-for="section in sections" :key="section.to" :to="section.to" :aria-current="route.path === section.to ? 'page' : undefined">
      {{ t(`finance.${section.key}`) }}
    </NuxtLink>
  </nav>
</template>
