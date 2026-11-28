<script setup lang="ts">
import { Archive, ArchiveRestore, Pencil, Plus } from '@lucide/vue'

const { t, locale } = useI18n()
const api = useApi()
const online = useOnline()
const { user } = useSessionState()

useHead({ title: () => t('finance.accounts') })

const { data, status, load } = useResource(() =>
  api.request<AccountList>('GET', '/accounts', { query: { include_archived: true, history_points: 0 } }),
)
const reload = () => load({ silent: true })

const accounts = computed(() => data.value?.data ?? [])
const showArchived = ref(false)
const archivedCount = computed(() => accounts.value.filter((item) => item.archived_at).length)
const list = computed(() => accounts.value.filter((item) => showArchived.value || !item.archived_at))
// The total comes from the API: accounts in the total, archived ones included.
const totals = computed(() => (data.value?.meta.totals.length ? data.value.meta.totals : [{ currency: 'BRL', cents: 0 }]))
const today = computed(() => todayIn(user.value?.timezone))

const editor = useEditor<AccountWithBalance>()
const { editing } = editor
useFabAction(() => editor.open())

async function saved() {
  editor.close()
  await reload()
}

// "Reload" after a conflict: fetch again and reopen the form with the current record.
async function reopen() {
  const id = editing.value?.record?.id
  editor.close()
  await reload()
  const fresh = accounts.value.find((item) => item.id === id)
  if (fresh) editor.open(fresh)
}

const archiving = shallowRef<AccountWithBalance | null>(null)
const archive = useArchive<AccountWithBalance>({ path: (id) => apiPath`/accounts/${id}`, body: accountBody, reload })

function askArchive(account: AccountWithBalance) {
  editor.close()
  archiving.value = account
}

async function confirmArchive() {
  const account = archiving.value
  if (!account) return
  await archive.archive(account, account.name)
  archiving.value = null
}

const meta = (account: Account) =>
  [t(`accounts.types.${account.type}`), account.institution].filter(Boolean).join(' · ')
</script>

<template>
  <div>
    <FinancePageHead :title="t('finance.accounts')" :text="t('accounts.subtitle')" :action="t('accounts.new')" :disabled="!online || status !== 'ready'" @create="editor.open()" />

    <UiSkeleton v-if="status === 'loading'" />
    <UiLoadError v-else-if="status === 'error'" @retry="load()" />
    <UiState v-else-if="!accounts.length" :title="t('accounts.emptyTitle')" :text="t('accounts.emptyText')">
      <UiButton variant="primary" :disabled="!online" @press="editor.open()"><Plus aria-hidden="true" />{{ t('accounts.createFirst') }}</UiButton>
    </UiState>
    <template v-else>
      <UiCard glow class="total-card">
        <span class="t-eyebrow">{{ t('accounts.total') }}</span>
        <div v-for="total in totals" :key="total.currency" class="num total-value" data-testid="total">
          {{ formatMoney(total.cents, locale, total.currency) }}
        </div>
      </UiCard>
      <div class="toolbar">
        <span class="spacer" />
        <span class="toggle-label">
          <UiSwitch v-model="showArchived" :label="t('common.showArchived')" />
          <span aria-hidden="true" @click="showArchived = !showArchived">{{ t('common.showArchived') }} ({{ archivedCount }})</span>
        </span>
      </div>
      <UiState v-if="!list.length" :title="t('accounts.noActiveTitle')" :text="t('accounts.noActiveText')" />
      <ul v-else class="card entity-list" role="list">
        <li v-for="account in list" :key="account.id" class="entity" :class="account.archived_at && 'archived'">
          <span class="ico" :style="{ '--c': ACCOUNT_LOOK[account.type].color }"><component :is="ACCOUNT_LOOK[account.type].icon" aria-hidden="true" /></span>
          <div class="grow">
            <div class="name">
              {{ account.name }}
              <span v-if="account.archived_at" class="badge badge-neutral">{{ t('common.archivedBadge') }}</span>
              <span v-if="!account.include_in_total" class="badge badge-neutral">{{ t('accounts.outOfTotal') }}</span>
            </div>
            <div class="meta">{{ meta(account) }}</div>
          </div>
          <div class="val num" :class="account.balance_cents < 0 && 'neg'">{{ formatMoney(account.balance_cents, locale, account.currency) }}</div>
          <div class="acts">
            <UiButton v-if="account.archived_at" variant="ghost" size="sm" icon-only :disabled="!online" :label="t('common.unarchiveName', { name: account.name })" :title="t('common.unarchiveName', { name: account.name })" @press="archive.unarchive(account, account.name)">
              <ArchiveRestore aria-hidden="true" />
            </UiButton>
            <template v-else>
              <UiButton variant="ghost" size="sm" icon-only :label="t('common.editName', { name: account.name })" :title="t('common.editName', { name: account.name })" @press="editor.open(account)">
                <Pencil aria-hidden="true" />
              </UiButton>
              <span class="hide-m">
                <UiButton variant="ghost" size="sm" icon-only :disabled="!online" :label="t('common.archiveName', { name: account.name })" :title="t('common.archiveName', { name: account.name })" @press="askArchive(account)">
                  <Archive aria-hidden="true" />
                </UiButton>
              </span>
            </template>
          </div>
        </li>
      </ul>
    </template>

    <FinanceAccountForm
      v-if="editing"
      :key="editing.key"
      :record="editing.record"
      :sort-order="nextSortOrder(accounts)"
      :today="today"
      @saved="saved"
      @close="editor.close()"
      @reload="reopen"
      @archive="askArchive(editing.record!)"
    />
    <UiConfirm v-if="archiving" :title="t('accounts.archiveTitle')" :confirm="t('common.archive')" :busy="archive.busy.value" @confirm="confirmArchive" @cancel="archiving = null">
      <p><b>{{ archiving.name }}</b> {{ t('common.archiveText') }}</p>
    </UiConfirm>
  </div>
</template>
