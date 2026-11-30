<script setup lang="ts">
const props = defineProps<{ ops: Op[] }>()
const { t, locale } = useI18n()
const queue = useOutbox()

// Dropping a change is the only way to lose it, so the second press confirms.
const dropping = ref('')
function drop(op: Op) {
  if (dropping.value !== op.key) {
    dropping.value = op.key
    return
  }
  dropping.value = ''
  void queue.discard(op.key)
}

const amount = (op: Op) => (op.label.cents === undefined ? '' : formatMoney(op.label.cents, locale.value, 'BRL'))
const theirs = (op: Op) =>
  typeof op.current?.amount_cents === 'number'
    ? t('offline.theirs', { title: String(op.current.description || '—'), amount: formatMoney(op.current.amount_cents, locale.value, 'BRL') })
    : t('offline.gone')
const conflict = (op: Op) => op.error?.status === 412 || (op.error?.status === 409 && !!op.current)
const reason = (op: Op) => (conflict(op) ? t('offline.conflict') : t('offline.refused', { code: op.error?.code ?? '' }))
const rejected = computed(() => props.ops.filter((op) => op.state === 'rejected').length)
</script>

<template>
  <section class="card offline-list" :aria-label="t('offline.title')">
    <h2 class="t-eyebrow">{{ t('offline.title') }} · {{ ops.length }}<template v-if="rejected"> · {{ t('offline.rejectedCount', { count: rejected }) }}</template></h2>
    <ul class="entity-list" role="list">
      <li v-for="op in ops" :key="op.key" class="entity">
        <div class="grow">
          <div class="name">
            {{ t(`offline.kinds.${op.kind}`) }}: {{ op.label.title }}
            <span class="badge" :class="op.state === 'rejected' ? 'badge-danger' : 'badge-warning'">{{ t(op.state === 'rejected' ? 'offline.rejected' : 'offline.waiting') }}</span>
          </div>
          <div class="meta">{{ [op.label.date ? formatDate(op.label.date, locale) : '', amount(op)].filter(Boolean).join(' · ') }}</div>
          <p v-if="op.state === 'pending' && op.error" class="neg">{{ t('offline.serverFailed', { status: op.error.status }) }}</p>
          <p v-if="op.state === 'rejected'" class="neg">{{ reason(op) }} <template v-if="conflict(op)">{{ theirs(op) }}</template></p>
          <div class="row-wrap">
            <UiButton v-if="op.state === 'rejected' && !(op.kind === 'tx_create' && conflict(op)) && !(conflict(op) && !op.current)" variant="secondary" size="sm" @press="queue.retry(op.key)">
              {{ t(conflict(op) ? 'offline.applyMine' : 'offline.retry') }}
            </UiButton>
            <UiButton variant="ghost" size="sm" @press="drop(op)">{{ t(dropping === op.key ? (op.attempted && op.state === 'pending' ? 'offline.discardMaybeSent' : 'offline.discardAgain') : 'offline.discard') }}</UiButton>
          </div>
        </div>
      </li>
    </ul>
  </section>
</template>
