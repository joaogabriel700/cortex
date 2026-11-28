<script setup lang="ts">
import { CircleAlert } from '@lucide/vue'

defineOptions({ inheritAttrs: false })

defineProps<{
  label: string
  hint?: string
  error?: string
  prefix?: string
  disabled?: boolean
}>()

const model = defineModel<string>({ default: '' })
const id = useId()
const control = useTemplateRef<HTMLInputElement>('control')

defineExpose({ focus: () => control.value?.focus() })
</script>

<template>
  <div class="field">
    <label :for="id">{{ label }}</label>
    <div class="input" :data-state="error ? 'error' : undefined" :aria-disabled="disabled || undefined">
      <span v-if="prefix" class="affix" aria-hidden="true">{{ prefix }}</span>
      <input
        :id="id"
        ref="control"
        v-model="model"
        v-bind="$attrs"
        :disabled="disabled"
        :aria-invalid="error ? 'true' : undefined"
        :aria-describedby="error ? `${id}-error` : hint ? `${id}-hint` : undefined"
      >
    </div>
    <span v-if="error" :id="`${id}-error`" class="err"><CircleAlert :size="14" aria-hidden="true" />{{ error }}</span>
    <span v-else-if="hint" :id="`${id}-hint`" class="hint">{{ hint }}</span>
  </div>
</template>
