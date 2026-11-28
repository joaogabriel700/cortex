<script setup lang="ts">
import { Menu, Plus } from '@lucide/vue'

defineEmits<{ more: [] }>()

const { t } = useI18n()
const soon = useSoon()
</script>

<template>
  <!-- Order of the approved prototype: Today, Finance, "+", Tasks, More. -->
  <nav class="bottomnav" :aria-label="t('nav.main')">
    <NuxtLink v-for="item in [TODAY, FINANCE]" :key="item.key" :to="item.to!" :style="{ '--mod': item.color }">
      <component :is="item.icon" aria-hidden="true" />{{ t(`nav.${item.key}`) }}
    </NuxtLink>
    <button type="button" class="fab" :aria-label="t('nav.soonLabel', { name: t('nav.new') })" @click="soon(t('nav.new'))">
      <Plus aria-hidden="true" />
    </button>
    <button type="button" :aria-label="t('nav.soonLabel', { name: t('nav.tasks') })" @click="soon(t('nav.tasks'))">
      <component :is="TASKS.icon" aria-hidden="true" />{{ t('nav.tasks') }}<small>{{ t('nav.soon') }}</small>
    </button>
    <button type="button" aria-haspopup="dialog" @click="$emit('more')">
      <Menu aria-hidden="true" />{{ t('nav.more') }}
    </button>
  </nav>
</template>
