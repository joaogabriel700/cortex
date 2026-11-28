<script setup lang="ts">
const props = defineProps<{ nodes?: number; progress?: number }>()
const canvas = useTemplateRef<HTMLCanvasElement>('canvas')
let stop = () => {}

onMounted(() => {
  if (canvas.value) stop = startNeuralScene(canvas.value, { nodes: props.nodes, progress: props.progress })
})
onBeforeUnmount(() => stop())
</script>

<template>
  <canvas ref="canvas" aria-hidden="true" />
</template>
