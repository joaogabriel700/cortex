<script setup lang="ts">
import { X } from '@lucide/vue'

const props = defineProps<{
  title: string
  /** Confirmation: no close button, Cancel holds the initial focus. */
  alert?: boolean
  /** While saving, the dialog cannot be dismissed. */
  locked?: boolean
}>()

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
    if (!element.querySelector('[autofocus]')) {
      element.querySelector<HTMLElement>('input:not([type="radio"]), select')?.focus()
    }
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

function dismiss() {
  if (!props.locked) dialog.value?.close()
}

function onCancel(event: Event) {
  if (props.locked) event.preventDefault()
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
  if (pressedOutside && isOutside(event)) dismiss()
}

watch(open, sync, { flush: 'post' })
onMounted(() => sync(open.value))
// Closing while still in the page lets the browser return the focus.
onBeforeUnmount(() => dialog.value?.close())
</script>

<template>
  <dialog
    ref="dialog"
    class="modal"
    :class="[visible && 'open', alert && 'modal-alert']"
    :role="alert ? 'alertdialog' : undefined"
    :aria-labelledby="id"
    @close="onClose"
    @cancel="onCancel"
    @pointerdown="onPointerDown"
    @click="onClick"
  >
    <div class="modal-head">
      <h2 :id="id" class="t-h2">{{ title }}</h2>
      <div class="spacer" />
      <UiButton v-if="!alert" variant="ghost" size="sm" icon-only :label="t('common.close')" @press="dismiss">
        <X aria-hidden="true" />
      </UiButton>
    </div>
    <slot />
    <div v-if="$slots.footer" class="modal-foot"><slot name="footer" /></div>
  </dialog>
</template>
