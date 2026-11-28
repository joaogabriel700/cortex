<script setup lang="ts">
// Layout only: the content comes in a later task, from the approved prototype.
const { t } = useI18n()

useHead({ title: () => t('nav.finance') })
</script>

<template>
  <h1 class="sr-only">{{ t('nav.finance') }}</h1>
</template>
