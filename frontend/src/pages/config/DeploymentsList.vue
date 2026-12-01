<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { History } from 'lucide-vue-next'
import BnTable from '@/components/ui/BnTable.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnSelect from '@/components/ui/BnSelect.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnCheckbox from '@/components/ui/BnCheckbox.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnEmptyState from '@/components/ui/BnEmptyState.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import DeploymentDetail from '@/components/config/DeploymentDetail.vue'
import { api } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { deploymentTone } from '@/components/config/deploymentTone'
import type { Paginated } from '@/types/api'
import type { Deployment } from '@/types/discovery'

const { t } = useI18n()
const status = ref<string | null>(null)
const includeTests = ref(false)
const page = ref(1)
const detailOpen = ref(false)
const detailId = ref<number | null>(null)

const { data, loading, error, run } = useAsync(() =>
  api.get<Paginated<Deployment>>('/config/deployments', {
    status: status.value || undefined,
    include_tests: includeTests.value ? 1 : undefined,
    page: page.value,
  }),
)
watch([status, includeTests], () => {
  page.value = 1
  run()
})
watch(page, run)

const statusOptions = computed(() => [
  { value: null, label: t('discovery.allStatuses') },
  ...['succeeded', 'failed_test', 'failed_reload', 'conflict', 'failed_validation', 'failed'].map((s) => ({ value: s, label: t('config.status.' + s) })),
])

function open(id: number) {
  detailId.value = id
  detailOpen.value = true
}

defineExpose({ reload: run })
</script>

<template>
  <div>
    <div class="flex flex-wrap items-center gap-4 border-b border-slate-100 p-4 dark:border-slate-800">
      <BnSelect v-model="status" :options="statusOptions" class="w-48" :aria-label="$t('common.status')" />
      <BnCheckbox v-model="includeTests" :label="$t('config.includeDryRuns')" />
    </div>

    <div v-if="loading && !data" class="p-5"><BnSkeleton :lines="6" /></div>
    <div v-else-if="error" class="p-5"><BnErrorState :error="error" @retry="run" /></div>
    <div v-else-if="!data?.data.length" class="p-5">
      <BnEmptyState :icon="History" :title="$t('config.noDeploymentsTitle')" :text="$t('config.noDeploymentsText')" />
    </div>
    <template v-else>
      <BnTable>
        <thead>
          <tr>
            <th>#</th>
            <th>{{ $t('config.change') }}</th>
            <th>{{ $t('common.status') }}</th>
            <th>{{ $t('config.files') }}</th>
            <th>{{ $t('config.when') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="d in data.data" :key="d.id" class="cursor-pointer" @click="open(d.id)">
            <td class="text-xs text-slate-500">{{ d.id }}</td>
            <td>
              <button type="button" class="text-start font-medium text-slate-900 hover:underline focus-visible:underline focus-visible:outline-none dark:text-slate-100" @click.stop="open(d.id)">
                {{ d.summary ?? $t('config.trigger.' + d.trigger) }}
              </button>
              <div class="text-xs text-slate-500">{{ $t('config.trigger.' + d.trigger) }} · {{ d.user?.name ?? $t('config.system') }}</div>
            </td>
            <td>
              <BnBadge :tone="deploymentTone(d.status)" dot>{{ $t('config.status.' + d.status) }}</BnBadge>
              <BnBadge v-if="d.test_only" class="ms-1">{{ $t('config.dryRun') }}</BnBadge>
            </td>
            <td class="font-mono text-xs text-slate-500" dir="ltr">
              {{ d.files[0] }}<span v-if="d.files.length > 1"> +{{ d.files.length - 1 }}</span>
            </td>
            <td class="whitespace-nowrap text-xs text-slate-500">{{ new Date(d.created_at).toLocaleString() }}</td>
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

    <DeploymentDetail v-model:open="detailOpen" :deployment-id="detailId" @changed="run" />
  </div>
</template>
