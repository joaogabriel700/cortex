<script setup lang="ts">
const props = defineProps<{ title: string; confirm: string; danger?: boolean; busy?: boolean }>()
const emit = defineEmits<{ confirm: []; cancel: [] }>()
const { t } = useI18n()
const open = ref(true)

watch(open, (value) => {
  if (!value && !props.busy) emit('cancel')
})
</script>

<template>
  <UiModal v-model:open="open" :title="title" alert :locked="busy">
    <div class="muted"><slot /></div>
    <template #footer>
      <UiButton variant="ghost" autofocus :disabled="busy" @press="open = false">{{ t('common.cancel') }}</UiButton>
      <UiButton :variant="danger ? 'danger' : 'primary'" :loading="busy" @press="emit('confirm')">{{ confirm }}</UiButton>
    </template>
  </UiModal>
</template>
