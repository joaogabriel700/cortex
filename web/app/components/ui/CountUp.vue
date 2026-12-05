<script setup lang="ts">
// A money total that counts to its value. Only with full motion on a capable device; the
// exact value is always what screen readers get.
const props = defineProps<{ cents: number; currency?: string }>()
const { locale } = useI18n()
const shown = ref(props.cents)
let frame = 0

function run(from: number, to: number) {
  cancelAnimationFrame(frame)
  const root = document.documentElement
  if (from === to || root.dataset.motion !== 'full' || root.dataset.lite === 'true') return void (shown.value = to)
  const start = performance.now()
  const step = (now: number) => {
    shown.value = countAt(from, to, now - start, 700)
    if (shown.value !== to) frame = requestAnimationFrame(step)
  }
  frame = requestAnimationFrame(step)
}

onMounted(() => run(0, props.cents))
watch(() => props.cents, (to, from) => run(from, to))
onBeforeUnmount(() => cancelAnimationFrame(frame))
const exact = computed(() => formatMoney(props.cents, locale.value, props.currency))
</script>

<template>
  <span :aria-label="exact"><span aria-hidden="true">{{ formatMoney(shown, locale, currency) }}</span></span>
</template>
