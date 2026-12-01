<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { ShieldCheck, ShieldPlus, Upload, Search, RefreshCw } from 'lucide-vue-next'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnCard from '@/components/ui/BnCard.vue'
import BnTabs from '@/components/ui/BnTabs.vue'
import BnTable from '@/components/ui/BnTable.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnSelect from '@/components/ui/BnSelect.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnEmptyState from '@/components/ui/BnEmptyState.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import ImportCertificateModal from '@/components/ssl/ImportCertificateModal.vue'
import DnsProvidersList from '@/components/ssl/DnsProvidersList.vue'
import { certificateTone } from '@/components/ssl/sslTone'
import { api } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import type { Paginated } from '@/types/api'
import type { Certificate } from '@/types/ssl'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const tab = ref(route.query.tab === 'dns' ? 'dns' : 'certificates')
const status = ref<string | null>(null)
const page = ref(1)
const importOpen = ref(false)

const { data, loading, error, run } = useAsync(() =>
  api.get<Paginated<Certificate>>('/ssl/certificates', { status: status.value || undefined, page: page.value }),
)
watch(status, () => {
  page.value = 1
  run()
})
watch(page, run)
watch(tab, (v) => router.replace({ query: v === 'dns' ? { tab: 'dns' } : {} }))

const tabs = computed(() => [
  { key: 'certificates', label: t('ssl.tabs.certificates') },
  { key: 'dns', label: t('ssl.tabs.dns') },
])
const statusOptions = computed(() => [
  { value: null, label: t('ssl.allStatuses') },
  ...['valid', 'expiring', 'expired', 'pending', 'failed'].map((s) => ({ value: s, label: t('ssl.status.' + s) })),
])

function sourceLabel(c: Certificate) {
  if (c.certbot) return 'certbot'
  return t('ssl.source.' + c.source)
}

function imported(id: number) {
  importOpen.value = false
  router.push(`/ssl/${id}`)
}
</script>

<template>
  <div>
    <BnPageHeader :title="$t('nav.ssl')" :subtitle="$t('ssl.subtitle')">
      <template #actions>
        <BnButton :icon="Upload" @click="importOpen = true">{{ $t('ssl.import') }}</BnButton>
        <BnButton variant="primary" :icon="ShieldPlus" @click="$router.push('/ssl/issue')">{{ $t('ssl.issue') }}</BnButton>
      </template>
    </BnPageHeader>

    <BnTabs v-model="tab" :tabs="tabs" />

    <BnCard v-if="tab === 'certificates'" :padded="false">
      <div class="flex flex-wrap items-center gap-3 border-b border-slate-100 p-4 dark:border-slate-800">
        <BnSelect v-model="status" :options="statusOptions" class="w-44" :aria-label="$t('common.status')" />
        <BnButton size="sm" variant="ghost" :icon="RefreshCw" :loading="loading" @click="run">{{ $t('common.refresh') }}</BnButton>
      </div>
      <div v-if="loading && !data" class="p-5"><BnSkeleton :lines="6" /></div>
      <div v-else-if="error" class="p-5"><BnErrorState :error="error" @retry="run" /></div>
      <div v-else-if="!data?.data.length" class="p-5">
        <BnEmptyState v-if="status" :icon="Search" :title="$t('common.noResults')" />
        <BnEmptyState v-else :icon="ShieldCheck" :title="$t('ssl.emptyTitle')" :text="$t('ssl.emptyText')">
          <BnButton variant="primary" :icon="ShieldPlus" @click="$router.push('/ssl/issue')">{{ $t('ssl.issue') }}</BnButton>
          <BnButton :icon="Upload" @click="importOpen = true">{{ $t('ssl.import') }}</BnButton>
        </BnEmptyState>
      </div>
      <template v-else>
        <BnTable>
          <thead>
            <tr>
              <th>{{ $t('ssl.domains') }}</th>
              <th>{{ $t('common.status') }}</th>
              <th>{{ $t('ssl.expires') }}</th>
              <th>{{ $t('ssl.sourceLabel') }}</th>
              <th>{{ $t('ssl.usedBy') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="c in data.data" :key="c.id" class="cursor-pointer" @click="$router.push(`/ssl/${c.id}`)">
              <td>
                <RouterLink :to="`/ssl/${c.id}`" class="font-medium text-slate-900 hover:underline focus-visible:underline focus-visible:outline-none dark:text-slate-100" dir="ltr" @click.stop>
                  {{ c.domains[0] ?? c.name }}
                </RouterLink>
                <span v-if="c.domains.length > 1" class="ms-1 text-xs text-slate-500" dir="ltr">+{{ c.domains.length - 1 }}</span>
                <div v-if="c.last_error" class="max-w-md truncate text-xs text-red-600" :title="c.last_error">{{ c.last_error }}</div>
              </td>
              <td><BnBadge :tone="certificateTone(c.status)" dot>{{ $t('ssl.status.' + c.status) }}</BnBadge></td>
              <td class="whitespace-nowrap text-sm">
                <template v-if="c.not_after">
                  {{ new Date(c.not_after).toLocaleDateString() }}
                  <span class="text-xs" :class="(c.days_left ?? 0) <= 21 ? 'text-amber-700 dark:text-amber-400' : 'text-slate-500'">· {{ $t('ssl.daysLeft', { n: c.days_left }) }}</span>
                </template>
                <span v-else class="text-slate-400">—</span>
              </td>
              <td class="text-sm">
                {{ sourceLabel(c) }}
                <BnBadge v-if="c.auto_renew && c.can_renew" tone="info" class="ms-1">{{ $t('ssl.autoRenew') }}</BnBadge>
              </td>
              <td class="text-sm text-slate-500">{{ c.websites_count ? $t('ssl.sitesCount', { n: c.websites_count }) : '—' }}</td>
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

    <DnsProvidersList v-else />

    <ImportCertificateModal v-model:open="importOpen" @imported="imported" />
  </div>
</template>
