<script setup lang="ts">
const props = defineProps<{ mode: 'effects' | 'more' }>()
const open = defineModel<boolean>('open', { required: true })

const { t, locale, locales, setLocale } = useI18n()
const { preference, setPreference } = useMotion()

// Modules that do not fit in the bottom bar.
const others = [...LATER, IDEAS]
const title = computed(() => t(props.mode === 'more' ? 'nav.more' : 'preferences.effects'))
const languages = computed(() => locales.value.map((item) => ({ value: item.code, label: item.name ?? item.code })))

function onLanguage(value: string) {
  const match = locales.value.find((item) => item.code === value)
  if (match) setLocale(match.code)
}
</script>

<template>
  <UiModal v-model:open="open" :title="title">
    <UiList v-if="mode === 'more'" class="more-nav">
      <UiListRow v-for="item in others" :key="item.key">
        <template #start><component :is="item.icon" :size="18" aria-hidden="true" /></template>
        {{ t(`nav.${item.key}`) }}
        <template #end><span class="badge badge-neutral">{{ t('nav.soon') }}</span></template>
      </UiListRow>
    </UiList>

    <fieldset class="options">
      <legend class="t-eyebrow">{{ t('preferences.effects') }}</legend>
      <label v-for="option in MOTION_PREFERENCES" :key="option" class="opt">
        <input type="radio" name="motion" :value="option" :checked="preference === option" @change="setPreference(option)">
        <span><b>{{ t(`preferences.motion.${option}.name`) }}</b><small>{{ t(`preferences.motion.${option}.hint`) }}</small></span>
      </label>
    </fieldset>

    <UiSelect :model-value="locale" :label="t('preferences.language')" :options="languages" @update:model-value="onLanguage" />
  </UiModal>
</template>
