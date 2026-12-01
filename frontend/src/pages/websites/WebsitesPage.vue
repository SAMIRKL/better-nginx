<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Globe, Plus, Lock, Search } from 'lucide-vue-next'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnCard from '@/components/ui/BnCard.vue'
import BnTable from '@/components/ui/BnTable.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnInput from '@/components/ui/BnInput.vue'
import BnSelect from '@/components/ui/BnSelect.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnEmptyState from '@/components/ui/BnEmptyState.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import { api } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { websiteTone } from './websiteTone'
import type { Paginated } from '@/types/api'
import type { Website } from '@/types/website'

const { t } = useI18n()
const search = ref('')
const status = ref<string | null>(null)
const source = ref<string | null>(null)
const page = ref(1)

const { data, loading, error, run } = useAsync(() =>
  api.get<Paginated<Website>>('/websites', {
    search: search.value.trim() || undefined,
    status: status.value || undefined,
    source: source.value || undefined,
    page: page.value,
  }),
)

let searchTimer: ReturnType<typeof setTimeout> | null = null
watch(search, () => {
  if (searchTimer) clearTimeout(searchTimer)
  searchTimer = setTimeout(() => {
    page.value = 1
    run()
  }, 250)
})
watch([status, source], () => {
  page.value = 1
  run()
})
watch(page, run)

const filtered = computed(() => !!(search.value || status.value || source.value))
const statusOptions = computed(() => [
  { value: null, label: t('discovery.allStatuses') },
  ...['enabled', 'disabled', 'pending', 'error'].map((s) => ({ value: s, label: t('websites.status.' + s) })),
])
const sourceOptions = computed(() => [
  { value: null, label: t('websites.allSources') },
  { value: 'managed', label: t('websites.source.managed') },
  { value: 'imported', label: t('websites.source.imported') },
])

function target(w: Website) {
  if (w.template && ['proxy', 'node', 'nextjs', 'websocket'].includes(w.template)) return w.proxy_target
  return w.document_root
}
</script>

<template>
  <div>
    <BnPageHeader :title="$t('nav.websites')" :subtitle="$t('websites.subtitle')">
      <template #actions>
        <BnButton variant="primary" :icon="Plus" @click="$router.push('/websites/new')">{{ $t('websites.create') }}</BnButton>
      </template>
    </BnPageHeader>

    <BnCard :padded="false">
      <div class="flex flex-wrap items-center gap-3 border-b border-slate-100 p-4 dark:border-slate-800">
        <div class="relative w-full sm:w-72">
          <Search class="pointer-events-none absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
          <BnInput v-model="search" :placeholder="$t('websites.searchPlaceholder')" class="[&_input]:ps-9" :aria-label="$t('common.search')" />
        </div>
        <BnSelect v-model="status" :options="statusOptions" class="w-40" :aria-label="$t('common.status')" />
        <BnSelect v-model="source" :options="sourceOptions" class="w-40" :aria-label="$t('websites.sourceLabel')" />
      </div>

      <div v-if="loading && !data" class="p-5"><BnSkeleton :lines="6" /></div>
      <div v-else-if="error" class="p-5"><BnErrorState :error="error" @retry="run" /></div>
      <div v-else-if="!data?.data.length" class="p-5">
        <BnEmptyState v-if="filtered" :icon="Search" :title="$t('common.noResults')" />
        <BnEmptyState v-else :icon="Globe" :title="$t('websites.emptyTitle')" :text="$t('websites.emptyText')">
          <BnButton variant="primary" :icon="Plus" @click="$router.push('/websites/new')">{{ $t('websites.create') }}</BnButton>
          <BnButton @click="$router.push('/discovery')">{{ $t('websites.importExisting') }}</BnButton>
        </BnEmptyState>
      </div>
      <template v-else>
        <BnTable>
          <thead>
            <tr>
              <th>{{ $t('websites.domain') }}</th>
              <th>{{ $t('websites.template') }}</th>
              <th>{{ $t('common.status') }}</th>
              <th>{{ $t('websites.target') }}</th>
              <th>{{ $t('websites.lastDeployed') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="w in data.data" :key="w.id" class="cursor-pointer" @click="$router.push(`/websites/${w.id}`)">
              <td>
                <RouterLink :to="`/websites/${w.id}`" class="inline-flex items-center gap-1.5 font-medium text-slate-900 hover:underline focus-visible:underline focus-visible:outline-none dark:text-slate-100" dir="ltr" @click.stop>
                  <Lock v-if="w.ssl" class="h-3.5 w-3.5 text-emerald-600" :aria-label="$t('websites.httpsOn')" />
                  {{ w.primary_domain ?? w.name }}
                </RouterLink>
                <div class="text-xs text-slate-500">
                  {{ w.name !== w.primary_domain ? w.name : '' }}<span v-if="w.domains.length > 1" class="ms-1" dir="ltr">+{{ w.domains.length - 1 }}</span>
                </div>
              </td>
              <td class="text-sm">
                {{ w.template ? ($te('websites.templates.' + w.template) ? $t('websites.templates.' + w.template) : w.template) : w.type }}
                <BnBadge v-if="w.source === 'imported'" class="ms-1">{{ $t('websites.source.imported') }}</BnBadge>
              </td>
              <td><BnBadge :tone="websiteTone(w.status)" dot>{{ $t('websites.status.' + w.status) }}</BnBadge></td>
              <td class="max-w-xs truncate font-mono text-xs text-slate-500" dir="ltr">{{ target(w) ?? '—' }}</td>
              <td class="whitespace-nowrap text-xs text-slate-500">{{ w.last_deployed_at ? new Date(w.last_deployed_at).toLocaleString() : $t('common.never') }}</td>
            </tr>
          </tbody>
        </BnTable>
        <div v-if="data.last_page > 1" class="flex items-center justify-between border-t border-slate-100 p-4 text-sm dark:border-slate-800">
          <span class="text-slate-500">{{ $t('config.pageOf', { page: data.current_page, total: data.last_page }) }}</span>
          <div class="flex gap-2">
            <BnButton size="sm" :disabled="page <= 1" @click="page--">{{ $t('common.back') }}</BnButton>
            <BnButton size="sm" :disabled="page >= data.last_page" @click="page++">{{ $t('common.next') }}</BnButton>
          </div>
        </div>
      </template>
    </BnCard>
  </div>
</template>
