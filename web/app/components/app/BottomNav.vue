<script setup lang="ts">
import { Menu, Plus } from '@lucide/vue'

defineEmits<{ more: [] }>()

const { t } = useI18n()
const route = useRoute()
const soon = useSoon()
const create = useFab()
const online = useOnline()
</script>

<template>
  <!-- Order of the approved prototype: Today, Finance, "+", Tasks, More. -->
  <nav class="bottomnav" :aria-label="t('nav.main')">
    <NuxtLink v-for="item in [TODAY, FINANCE]" :key="item.key" :to="item.to!" :style="{ '--mod': item.color }" :aria-current="isActive(item, route.path) ? 'page' : undefined">
      <component :is="item.icon" aria-hidden="true" />{{ t(`nav.${item.key}`) }}
    </NuxtLink>
    <button v-if="create" type="button" class="fab" :disabled="!online" :aria-label="t('nav.new')" @click="create()">
      <Plus aria-hidden="true" />
    </button>
    <button v-else type="button" class="fab" :aria-label="t('nav.soonLabel', { name: t('nav.new') })" @click="soon(t('nav.new'))">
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
