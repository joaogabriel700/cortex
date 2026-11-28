<script setup lang="ts">
import { CircleAlert, Clock, Info, ShieldCheck, TriangleAlert, WifiOff } from '@lucide/vue'

withDefaults(
  defineProps<{ tone?: 'danger' | 'warning' | 'info'; icon?: 'alert' | 'clock' | 'info' | 'shield' | 'triangle' | 'offline'; title?: string }>(),
  { tone: 'info', icon: 'info', title: undefined },
)
const icons = { alert: CircleAlert, clock: Clock, info: Info, shield: ShieldCheck, triangle: TriangleAlert, offline: WifiOff }
</script>

<template>
  <div class="banner" :class="tone">
    <component :is="icons[icon]" aria-hidden="true" />
    <div class="grow"><b v-if="title">{{ title }}</b><slot /></div>
    <slot name="action" />
  </div>
</template>
