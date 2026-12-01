<script setup lang="ts">
import { NOTICE_PATHS, NOTICE_TYPES, type NoticeType } from '~/utils/notices'

const emit = defineEmits<{ close: [] }>()
const { t, locale } = useI18n()
const online = useOnline()
const notices = useNotices()
const { busy, failure, run } = useSubmit()

const open = ref(true)
watch(open, (value) => !value && emit('close'))

const blocked = ref(false)
const permission = ref(notices.supported() ? Notification.permission : 'denied')
const alertsOn = computed(() => notices.alerts.value && permission.value === 'granted')

async function toggleAlerts() {
  blocked.value = !(await notices.setAlerts(!alertsOn.value))
  if (notices.supported()) permission.value = Notification.permission
}

function toggle(type: NoticeType) {
  const current = notices.center.value?.preferences
  if (!current || busy.value || !online.value) return
  return run(() => notices.save({ ...current, [type]: !current[type] }))
}

onMounted(async () => {
  await notices.load()
  notices.markSeen()
})
</script>

<template>
  <UiModal v-model:open="open" :title="t('notices.title')">
    <p v-if="!notices.center.value" class="muted">{{ t('notices.unavailable') }}</p>
    <template v-else>
      <p v-if="!notices.center.value.items.length" class="muted">{{ t('notices.empty') }}</p>
      <ul v-else class="notice-list">
        <li v-for="item in notices.center.value.items" :key="item.key">
          <NuxtLink :to="NOTICE_PATHS[item.type]" class="entity" @click="open = false">
            <span class="grow">
              <span class="name">{{ item.title || t(`kinds.${item.kind}`) }}</span>
              <span class="meta entry-meta">{{ t(`notices.types.${item.type}`) }} · {{ formatDate(item.date, locale) }}<template v-if="item.late"> · {{ t('notices.late') }}</template></span>
            </span>
          </NuxtLink>
        </li>
      </ul>
      <details class="profile-section">
        <summary>{{ t('notices.preferences') }}</summary>
        <div class="form">
          <FinanceFormFailure :failure="failure" />
          <div v-for="type in NOTICE_TYPES" :key="type" class="notice-pref">
            <span>{{ t(`notices.types.${type}`) }}</span>
            <UiSwitch :model-value="notices.center.value.preferences[type]" :label="t(`notices.types.${type}`)" @update:model-value="toggle(type)" />
          </div>
          <div class="notice-pref">
            <span>{{ t('notices.browser') }}</span>
            <UiSwitch :model-value="alertsOn" :label="t('notices.browser')" @update:model-value="toggleAlerts" />
          </div>
          <p class="muted">{{ t('notices.browserHint') }}</p>
          <UiBanner v-if="blocked" tone="warning" role="status">{{ t('notices.blocked') }}</UiBanner>
        </div>
      </details>
    </template>
  </UiModal>
</template>
