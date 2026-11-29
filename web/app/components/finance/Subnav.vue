<script setup lang="ts">
const { t } = useI18n()
const route = useRoute()
const nav = useTemplateRef<HTMLElement>('nav')

// On a phone the row scrolls: keep the open section in view.
onMounted(() => nav.value?.querySelector('[aria-current="page"]')?.scrollIntoView({ block: 'nearest', inline: 'nearest' }))

const sections = [
  { to: '/financas', key: 'month' },
  { to: '/financas/extrato', key: 'statement' },
  { to: '/financas/recorrentes', key: 'recurrences' },
  { to: '/financas/cartoes', key: 'cards' },
  { to: '/financas/investimentos', key: 'investments' },
  { to: '/financas/objetivos', key: 'goals' },
  { to: '/financas/importar', key: 'imports' },
  { to: '/financas/contas', key: 'accounts' },
  { to: '/financas/categorias', key: 'categories' },
]
</script>

<template>
  <nav ref="nav" class="subnav" :aria-label="t('finance.sections')">
    <NuxtLink v-for="section in sections" :key="section.to" :to="section.to" :aria-current="route.path === section.to ? 'page' : undefined">
      {{ t(`finance.${section.key}`) }}
    </NuxtLink>
  </nav>
</template>
