<script setup lang="ts">
import { X } from '@lucide/vue'

defineProps<{ title: string }>()

const open = defineModel<boolean>('open', { required: true })
const dialog = useTemplateRef<HTMLDialogElement>('dialog')
const visible = ref(false)
const id = useId()
const { t } = useI18n()

function sync(value: boolean) {
  const element = dialog.value
  if (!element) return
  if (value && !element.open) {
    element.showModal()
    // Next frame, so the entrance transition runs.
    requestAnimationFrame(() => (visible.value = element.open))
  } else if (!value && element.open) {
    element.close()
  }
}

function onClose() {
  visible.value = false
  open.value = false
}

// Only a press that starts and ends outside the panel closes it.
let pressedOutside = false

function isOutside(event: MouseEvent) {
  const box = dialog.value?.getBoundingClientRect()
  if (!box || event.target !== dialog.value) return false

  return event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom
}

function onPointerDown(event: PointerEvent) {
  pressedOutside = isOutside(event)
}

function onClick(event: MouseEvent) {
  if (pressedOutside && isOutside(event)) dialog.value?.close()
}

watch(open, sync, { flush: 'post' })
onMounted(() => sync(open.value))
</script>

<template>
  <dialog
    ref="dialog"
    class="modal"
    :class="visible && 'open'"
    :aria-labelledby="id"
    @close="onClose"
    @pointerdown="onPointerDown"
    @click="onClick"
  >
    <div class="modal-head">
      <h2 :id="id" class="t-h2">{{ title }}</h2>
      <div class="spacer" />
      <UiButton variant="ghost" size="sm" icon-only :label="t('common.close')" @press="dialog?.close()">
        <X aria-hidden="true" />
      </UiButton>
    </div>
    <slot />
    <div v-if="$slots.footer" class="modal-foot"><slot name="footer" /></div>
  </dialog>
</template>
