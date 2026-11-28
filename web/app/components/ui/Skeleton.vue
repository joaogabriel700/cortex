<script setup lang="ts">
const { t } = useI18n()
const widths = [62, 48, 55, 40, 58, 45]
</script>

<template>
  <div class="card" role="status" aria-busy="true">
    <span class="sr-only">{{ t('common.loading') }}</span>
    <div v-for="width in widths" :key="width" class="sk-row" aria-hidden="true">
      <div class="skel" style="width: 36px; height: 36px; flex: none" />
      <div style="flex: 1">
        <div class="skel" :style="{ width: `${width}%` }" />
        <div class="skel" :style="{ width: `${width / 2}%`, marginTop: '8px' }" />
      </div>
      <div class="skel" style="width: 76px" />
    </div>
  </div>
</template>
