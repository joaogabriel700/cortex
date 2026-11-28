<script setup lang="ts">
import type { Failure } from '~/utils/failures'

/** Failure of a whole form. Field errors stay beside their fields. */
defineProps<{ failure: Failure | null }>()
defineEmits<{ reload: [] }>()
const { t } = useI18n()
</script>

<template>
  <div role="alert">
    <UiBanner
      v-if="failure"
      :tone="failure.kind === 'conflict' || failure.kind === 'offline' ? 'warning' : 'danger'"
      :icon="failure.kind === 'offline' ? 'offline' : 'triangle'"
      :title="failure.kind === 'conflict' ? t('errors.conflictTitle') : undefined"
    >
      {{ t(`errors.${failure.key}`) }}
      <template v-if="failure.kind === 'conflict' || failure.kind === 'gone' || failure.key === 'write_rejected'" #action>
        <UiButton size="sm" @press="$emit('reload')">{{ t('common.reload') }}</UiButton>
      </template>
    </UiBanner>
  </div>
</template>
