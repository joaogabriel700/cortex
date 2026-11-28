<script setup lang="ts">
import { RotateCcw } from '@lucide/vue'

defineEmits<{ retry: [] }>()
const { t } = useI18n()
</script>

<template>
  <UiState error :title="t('states.errorTitle')" :text="t('states.errorText')">
    <UiButton @press="$emit('retry')"><RotateCcw aria-hidden="true" />{{ t('common.retry') }}</UiButton>
  </UiState>
</template>
