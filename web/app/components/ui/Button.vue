<script setup lang="ts">
const props = withDefaults(
  defineProps<{
    variant?: 'primary' | 'secondary' | 'ghost' | 'danger'
    size?: 'sm' | 'md' | 'lg'
    type?: 'button' | 'submit' | 'reset'
    loading?: boolean
    disabled?: boolean
    iconOnly?: boolean
    /** Accessible name. Required in practice for icon-only buttons. */
    label?: string
  }>(),
  { variant: 'secondary', size: 'md', type: 'button', label: undefined },
)

const emit = defineEmits<{ press: [event: MouseEvent] }>()

// aria-disabled keeps the button focusable; the click (and a form submit) is blocked here.
function onClick(event: MouseEvent) {
  if (props.disabled || props.loading) {
    event.preventDefault()
    return
  }
  emit('press', event)
}
</script>

<template>
  <button
    :type="type"
    class="btn"
    :class="[`btn-${variant}`, size !== 'md' && `btn-${size}`, iconOnly && 'btn-icon']"
    :aria-label="label"
    :aria-disabled="disabled || loading || undefined"
    :aria-busy="loading || undefined"
    :data-loading="loading || undefined"
    @click="onClick"
  >
    <slot />
  </button>
</template>
