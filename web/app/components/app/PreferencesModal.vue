<script setup lang="ts">
import { LogOut, UserRound } from '@lucide/vue'

defineProps<{ mode: 'preferences' | 'more' }>()
defineEmits<{ profile: []; logout: [] }>()
const open = defineModel<boolean>('open', { required: true })

const { t, locale, locales, setLocale } = useI18n()
const { preference, setPreference } = useMotion()

// Modules that do not fit in the bottom bar.
const others = [...LATER, IDEAS]
// Each language is written in itself.
const languages = computed(() =>
  locales.value.map((item) => ({ value: item.code, label: item.name ?? item.code, lang: item.code })),
)

const language = computed({
  get: () => locale.value,
  set: (value) => void setLocale(value),
})
</script>

<template>
  <UiModal v-model:open="open" :title="t('preferences.title')">
    <span class="t-eyebrow">{{ t('preferences.language') }}</span>
    <div class="pref-block"><UiSegmented v-model="language" :label="t('preferences.language')" :options="languages" /></div>

    <fieldset class="options">
      <legend class="t-eyebrow">{{ t('preferences.effects') }}</legend>
      <label v-for="option in MOTION_PREFERENCES" :key="option" class="opt">
        <input type="radio" name="motion" :value="option" :checked="preference === option" @change="setPreference(option)">
        <span><b>{{ t(`preferences.motion.${option}.name`) }}</b><small>{{ t(`preferences.motion.${option}.hint`) }}</small></span>
      </label>
    </fieldset>

    <!-- On a phone there is no sidebar: the other modules and sign out live here. -->
    <template v-if="mode === 'more'">
      <UiList class="more-nav">
        <UiListRow v-for="item in others" :key="item.key">
          <template #start><component :is="item.icon" :size="18" aria-hidden="true" /></template>
          {{ t(`nav.${item.key}`) }}
          <template #end>
            <NuxtLink v-if="item.to" :to="item.to" :aria-label="t(`nav.${item.key}`)" @click="open = false">{{ t('preferences.open') }}</NuxtLink>
            <span v-else class="badge badge-neutral">{{ t('nav.soon') }}</span>
          </template>
        </UiListRow>
      </UiList>
      <UiButton variant="ghost" size="lg" @press="$emit('profile')"><UserRound aria-hidden="true" />{{ t('profile.title') }}</UiButton>
      <UiButton variant="ghost" size="lg" @press="$emit('logout')"><LogOut aria-hidden="true" />{{ t('auth.logout') }}</UiButton>
    </template>
  </UiModal>
</template>
