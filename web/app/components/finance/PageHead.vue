<script setup lang="ts">
import { Plus } from '@lucide/vue'

defineProps<{ title: string; text: string; action: string; disabled?: boolean }>()
defineEmits<{ create: [] }>()
</script>

<template>
  <div class="page-head">
    <div class="grow">
      <h1 class="t-h1">{{ title }}</h1>
      <p class="muted">{{ text }}</p>
    </div>
    <div class="actions">
      <UiButton variant="primary" :disabled="disabled" @press="$emit('create')"><Plus aria-hidden="true" />{{ action }}</UiButton>
    </div>
  </div>
</template>
