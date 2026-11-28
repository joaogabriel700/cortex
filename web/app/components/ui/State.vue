<script setup lang="ts">
import { CloudOff } from '@lucide/vue'

defineProps<{ title: string; text: string; error?: boolean }>()
</script>

<template>
  <div class="card state" :role="error ? 'alert' : undefined">
    <div v-if="error" class="big"><CloudOff aria-hidden="true" /></div>
    <AppNeuralScene v-else :nodes="50" :progress="0.12" />
    <h2>{{ title }}</h2>
    <p>{{ text }}</p>
    <div class="row-btns"><slot /></div>
  </div>
</template>
