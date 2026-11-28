<script setup lang="ts">
// Layout only: the content comes in a later task, from the approved prototype.
const { t } = useI18n()

useHead({ title: () => t('nav.today') })
</script>

<template>
  <h1 class="sr-only">{{ t('nav.today') }}</h1>
</template>
