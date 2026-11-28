<script setup lang="ts">
import { CircleAlert } from '@lucide/vue'

defineOptions({ inheritAttrs: false })
defineProps<{ label: string; note?: string; error?: string }>()

const model = defineModel<string>({ default: '' })
const id = useId()
</script>

<template>
  <div class="field">
    <label :for="id">{{ label }}<span v-if="note" class="subtle"> {{ note }}</span></label>
    <div class="input textarea" :data-state="error ? 'error' : undefined">
      <textarea :id="id" v-model="model" v-bind="$attrs" :aria-invalid="error ? 'true' : undefined" :aria-describedby="error ? `${id}-error` : undefined" />
    </div>
    <span v-if="error" :id="`${id}-error`" class="err"><CircleAlert :size="14" aria-hidden="true" />{{ error }}</span>
  </div>
</template>
