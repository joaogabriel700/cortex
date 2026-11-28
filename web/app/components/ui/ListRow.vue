<template>
  <li class="row">
    <slot name="start" />
    <div class="grow">
      <div class="title"><slot /></div>
      <div v-if="$slots.meta" class="meta"><slot name="meta" /></div>
    </div>
    <div v-if="$slots.end" class="end"><slot name="end" /></div>
  </li>
</template>
