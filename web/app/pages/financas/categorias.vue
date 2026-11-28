<script setup lang="ts">
import { Archive, ArchiveRestore, Pencil, Plus } from '@lucide/vue'

const { t } = useI18n()
const api = useApi()
const online = useOnline()

useHead({ title: () => t('finance.categories') })

const { data, status, load } = useResource(() =>
  api.request<{ data: Category[] }>('GET', '/categories', { query: { include_archived: true } }),
)
const reload = () => load({ silent: true })

const categories = computed(() => data.value?.data ?? [])
const kind = ref<CategoryKind>('expense')
const showArchived = ref(false)
const tree = computed(() => categoryTree(categories.value, kind.value))
const shown = computed(() => visibleTree(tree.value, showArchived.value))
const archivedCount = computed(() => categories.value.filter((item) => item.kind === kind.value && item.archived_at).length)
const tabs = computed(() => (['expense', 'income'] as const).map((value) => ({ value, label: t(`kindsPlural.${value}`) })))
const nameOf = (category: Category) => categoryName(category, t)

const editor = useEditor<Category>()
const { editing } = editor
useFabAction(() => editor.open())

async function saved(savedKind: CategoryKind) {
  editor.close()
  kind.value = savedKind
  await reload()
}

async function reopen() {
  const id = editing.value?.record?.id
  editor.close()
  await reload()
  const fresh = categories.value.find((item) => item.id === id)
  if (fresh) editor.open(fresh)
}

const archiving = shallowRef<Category | null>(null)
const archive = useArchive<Category>({ path: (id) => apiPath`/categories/${id}`, body: categoryBody, reload })
const archivingHasChildren = computed(() => categories.value.some((item) => item.parent_id === archiving.value?.id))

function askArchive(category: Category) {
  editor.close()
  archiving.value = category
}

async function confirmArchive() {
  const category = archiving.value
  if (!category) return
  await archive.archive(category, nameOf(category))
  archiving.value = null
}

const rows = (node: CategoryNode) => [
  { category: node.category, child: false },
  ...node.children.map((category) => ({ category, child: true })),
]
</script>

<template>
  <div>
    <FinancePageHead :title="t('finance.categories')" :text="t('categoriesPage.subtitle')" :action="t('categoriesPage.new')" :disabled="!online || status !== 'ready'" @create="editor.open()" />
    <div class="toolbar">
      <UiSegmented v-model="kind" :label="t('categoriesPage.type')" :options="tabs" />
      <span class="spacer" />
      <span v-if="status === 'ready'" class="toggle-label">
        <UiSwitch v-model="showArchived" :label="t('common.showArchived')" />
        <span aria-hidden="true" @click="showArchived = !showArchived">{{ t('common.showArchived') }} ({{ archivedCount }})</span>
      </span>
    </div>

    <UiSkeleton v-if="status === 'loading'" />
    <UiLoadError v-else-if="status === 'error'" @retry="load()" />
    <UiState v-else-if="!shown.length" :title="t('categoriesPage.emptyTitle')" :text="t('categoriesPage.emptyText')">
      <UiButton variant="primary" :disabled="!online" @press="editor.open()"><Plus aria-hidden="true" />{{ t('categoriesPage.new') }}</UiButton>
    </UiState>
    <div v-else class="card entity-list">
      <ul v-for="node in shown" :key="node.category.id" class="group" role="list">
        <li v-for="{ category, child } in rows(node)" :key="category.id" class="entity" :class="[child && 'child', category.archived_at && 'archived']">
          <span class="ico" :style="{ '--c': categoryLook(category).color }"><component :is="categoryIcon(categoryLook(category).icon)" aria-hidden="true" /></span>
          <div class="grow">
            <div class="name">
              {{ nameOf(category) }}
              <span v-if="category.system_key" class="badge badge-neutral">{{ t('categoriesPage.defaultBadge') }}</span>
              <span v-if="category.archived_at" class="badge badge-neutral">{{ t('common.archivedBadge') }}</span>
            </div>
          </div>
          <div class="acts">
            <UiButton v-if="category.archived_at" variant="ghost" size="sm" icon-only :disabled="!online" :label="t('common.unarchiveName', { name: nameOf(category) })" :title="t('common.unarchiveName', { name: nameOf(category) })" @press="archive.unarchive(category, nameOf(category))">
              <ArchiveRestore aria-hidden="true" />
            </UiButton>
            <template v-else>
              <span v-if="!child" class="hide-m">
                <UiButton variant="ghost" size="sm" icon-only :disabled="!online" :label="t('categoriesPage.addChild', { name: nameOf(category) })" :title="t('categoriesPage.addChild', { name: nameOf(category) })" @press="editor.open(null, category.id)">
                  <Plus aria-hidden="true" />
                </UiButton>
              </span>
              <UiButton variant="ghost" size="sm" icon-only :label="t('common.editName', { name: nameOf(category) })" :title="t('common.editName', { name: nameOf(category) })" @press="editor.open(category)">
                <Pencil aria-hidden="true" />
              </UiButton>
              <span class="hide-m">
                <UiButton variant="ghost" size="sm" icon-only :disabled="!online" :label="t('common.archiveName', { name: nameOf(category) })" :title="t('common.archiveName', { name: nameOf(category) })" @press="askArchive(category)">
                  <Archive aria-hidden="true" />
                </UiButton>
              </span>
            </template>
          </div>
        </li>
      </ul>
    </div>

    <FinanceCategoryForm
      v-if="editing"
      :key="editing.key"
      :record="editing.record"
      :parent-id="editing.parentId"
      :categories="categories"
      :kind="kind"
      @saved="saved"
      @close="editor.close()"
      @reload="reopen"
      @archive="askArchive(editing.record!)"
    />
    <UiConfirm v-if="archiving" :title="t('categoriesPage.archiveTitle')" :confirm="t('common.archive')" :busy="archive.busy.value" @confirm="confirmArchive" @cancel="archiving = null">
      <p><b>{{ nameOf(archiving) }}</b> {{ t('common.archiveText') }} <template v-if="archivingHasChildren">{{ t('categoriesPage.childrenStay') }}</template></p>
    </UiConfirm>
  </div>
</template>
