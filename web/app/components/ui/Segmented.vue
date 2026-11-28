<script setup lang="ts" generic="T extends string">
const props = defineProps<{
  label: string
  options: readonly { value: T; label: string; ariaLabel?: string; lang?: string }[]
}>()
const model = defineModel<T>({ required: true })
const root = useTemplateRef<HTMLDivElement>('root')

// Radio group keyboard pattern: arrows move and select, Tab enters on the selected one.
async function move(step: number) {
  const index = props.options.findIndex((option) => option.value === model.value)
  const next = (index + step + props.options.length) % props.options.length
  model.value = props.options[next]!.value
  await nextTick()
  root.value?.querySelectorAll('button')[next]?.focus()
}
</script>

<template>
  <div ref="root" class="seg" role="radiogroup" :aria-label="label">
    <button
      v-for="option in options"
      :key="option.value"
      type="button"
      role="radio"
      :aria-checked="model === option.value"
      :aria-label="option.ariaLabel"
      :lang="option.lang"
      :tabindex="model === option.value ? 0 : -1"
      @click="model = option.value"
      @keydown.left.prevent="move(-1)"
      @keydown.up.prevent="move(-1)"
      @keydown.right.prevent="move(1)"
      @keydown.down.prevent="move(1)"
    >
      {{ option.label }}
    </button>
  </div>
</template>
