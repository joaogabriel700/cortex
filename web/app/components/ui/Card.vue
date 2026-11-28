<script setup lang="ts">
withDefaults(defineProps<{ title?: string; glow?: boolean; as?: string }>(), { title: undefined, as: 'section' })

const id = useId()
</script>

<template>
  <component :is="as" class="card" :class="glow && 'card-glow'" :aria-labelledby="title ? id : undefined">
    <div v-if="title" class="card-head">
      <h2 :id="id" class="t-h3"><slot name="icon" />{{ title }}</h2>
      <div v-if="$slots.actions" class="act"><slot name="actions" /></div>
    </div>
    <slot />
  </component>
</template>
