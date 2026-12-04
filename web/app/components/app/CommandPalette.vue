<script setup lang="ts">
const open = defineModel<boolean>('open', { required: true })

const { t } = useI18n()
const route = useRoute()
const fab = useFab()
const id = useId()
const query = ref('')
const active = ref(0)

const commands = computed<Command[]>(() => [
  { id: 'new-transaction', label: t('palette.newTransaction'), to: '/financas/extrato', create: true },
  { id: 'new-task', label: t('palette.newTask'), to: '/tarefas', create: true },
  { id: 'new-idea', label: t('palette.newIdea'), to: '/ideias', create: true },
  ...[...MODULES, IDEAS].filter((item) => item.to).map((item) => ({ id: `go-${item.to}`, label: t('palette.goTo', { name: t(`nav.${item.key}`) }), to: item.to! })),
  ...FINANCE_SECTIONS.slice(1).map((section) => ({ id: `go-${section.to}`, label: t('palette.goTo', { name: `${t('nav.finance')}: ${t(`finance.${section.key}`)}` }), to: section.to })),
])
const found = computed(() => matchCommands(commands.value, query.value))
watch(found, () => (active.value = 0))
watch(open, (value) => {
  if (value) query.value = ''
})

function move(step: number) {
  const count = found.value.length
  if (count) active.value = (active.value + step + count) % count
  document.getElementById(`${id}-${active.value}`)?.scrollIntoView({ block: 'nearest' })
}

async function run(command: Command | undefined) {
  if (!command) return
  open.value = false
  if (command.create && route.path === command.to && fab.value) return fab.value()
  if (command.create) askFab()
  await navigateTo(command.to)
}
</script>

<template>
  <UiModal v-model:open="open" :title="t('palette.title')">
    <input
      v-model="query"
      class="palette-input"
      role="combobox"
      aria-autocomplete="list"
      :aria-expanded="found.length > 0"
      :aria-controls="`${id}-list`"
      :aria-activedescendant="found.length ? `${id}-${active}` : undefined"
      :aria-label="t('palette.search')"
      :placeholder="t('palette.search')"
      autocomplete="off"
      @keydown.down.prevent="move(1)"
      @keydown.up.prevent="move(-1)"
      @keydown.enter.prevent="run(found[active])"
    >
    <ul :id="`${id}-list`" class="palette-list" role="listbox" :aria-label="t('palette.title')">
      <li
        v-for="(command, index) in found"
        :id="`${id}-${index}`"
        :key="command.id"
        role="option"
        :aria-selected="index === active"
        :class="index === active && 'active'"
        @pointermove="active = index"
        @click="run(command)"
      >
        {{ command.label }}
      </li>
    </ul>
    <p v-if="!found.length" class="muted" role="status">{{ t('palette.none') }}</p>
    <p class="muted palette-hint">{{ t('palette.hint') }}</p>
  </UiModal>
</template>

<style scoped>
.palette-input { width: 100%; }
.palette-list { list-style: none; margin: var(--space-3, 12px) 0 0; padding: 0; max-height: 50vh; overflow-y: auto; }
.palette-list li { padding: 8px 12px; border-radius: 8px; cursor: pointer; }
.palette-list li.active { background: var(--surface-2, rgba(127, 127, 127, 0.15)); outline: 1px solid var(--axon-400, currentColor); }
.palette-hint { font-size: 0.85em; margin-top: 8px; }
</style>
