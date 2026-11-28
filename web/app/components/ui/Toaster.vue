<script setup lang="ts">
import { CircleCheck, CircleX, Info, TriangleAlert } from '@lucide/vue'

const { toasts, dismiss } = useToast()
const icons = { success: CircleCheck, warning: TriangleAlert, danger: CircleX, info: Info }

const regions = computed(() => [
  { role: 'status', live: 'polite' as const, items: toasts.value.filter((toast) => toast.tone !== 'danger') },
  { role: 'alert', live: 'assertive' as const, items: toasts.value.filter((toast) => toast.tone === 'danger') },
])

function act(toast: Toast) {
  toast.action?.run()
  dismiss(toast.id)
}
</script>

<template>
  <!-- Both live regions stay in the page, otherwise screen readers miss the first message. -->
  <div class="toasts">
    <div v-for="region in regions" :key="region.live" :role="region.role" :aria-live="region.live">
      <div v-for="toast in region.items" :key="toast.id" class="toast" :data-tone="toast.tone">
        <component :is="icons[toast.tone]" aria-hidden="true" />
        <span class="grow">{{ toast.message }}</span>
        <UiButton v-if="toast.action" variant="ghost" size="sm" @press="act(toast)">{{ toast.action.label }}</UiButton>
      </div>
    </div>
  </div>
</template>
