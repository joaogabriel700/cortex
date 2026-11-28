<script setup lang="ts">
import { CircleAlert, Lock } from '@lucide/vue'

defineOptions({ inheritAttrs: false })

interface Option {
  value: string
  label: string
  disabled?: boolean
}

defineProps<{
  label: string
  options?: readonly Option[]
  groups?: readonly { label: string; options: readonly Option[] }[]
  placeholder?: string
  hint?: string
  hintWarning?: boolean
  error?: string
  disabled?: boolean
  /** Fixed value, with the reason in the hint. */
  locked?: boolean
}>()

const model = defineModel<string>({ default: '' })
const id = useId()
const control = useTemplateRef<HTMLSelectElement>('control')

defineExpose({ focus: () => control.value?.focus() })
</script>

<template>
  <div class="field">
    <label :for="id">{{ label }}</label>
    <div class="input" :class="locked && 'locked'" :data-state="error ? 'error' : undefined" :aria-disabled="disabled || undefined">
      <select
        :id="id"
        ref="control"
        v-model="model"
        v-bind="$attrs"
        :disabled="disabled || locked"
        :aria-invalid="error ? 'true' : undefined"
        :aria-describedby="error ? `${id}-error` : hint ? `${id}-hint` : undefined"
      >
        <option v-if="placeholder" value="" disabled>{{ placeholder }}</option>
        <option v-for="option in options" :key="option.value" :value="option.value" :disabled="option.disabled">
          {{ option.label }}
        </option>
        <optgroup v-for="group in groups" :key="group.label" :label="group.label">
          <option v-for="option in group.options" :key="option.value" :value="option.value">{{ option.label }}</option>
        </optgroup>
      </select>
      <Lock v-if="locked" aria-hidden="true" />
    </div>
    <span v-if="hint" :id="`${id}-hint`" class="hint" :class="hintWarning && 'hint-warning'">{{ hint }}</span>
    <span v-if="error" :id="`${id}-error`" class="err"><CircleAlert :size="14" aria-hidden="true" />{{ error }}</span>
  </div>
</template>
