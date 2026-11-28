<script setup lang="ts">
import { CircleAlert } from '@lucide/vue'

defineOptions({ inheritAttrs: false })

defineProps<{
  label: string
  /** Shown after the label, in a softer tone. */
  note?: string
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
    <label :for="id">{{ label }}<span v-if="note" class="subtle"> {{ note }}</span></label>
    <div class="input" :data-state="error ? 'error' : undefined" :aria-disabled="disabled || undefined">
      <slot name="icon" />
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
      <slot name="suffix" />
    </div>
    <span v-if="hint" :id="`${id}-hint`" class="hint">{{ hint }}</span>
    <span v-if="error" :id="`${id}-error`" class="err"><CircleAlert :size="14" aria-hidden="true" />{{ error }}</span>
  </div>
</template>
