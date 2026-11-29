<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { FileCode2, Radar } from 'lucide-vue-next'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnCard from '@/components/ui/BnCard.vue'
import BnTable from '@/components/ui/BnTable.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnInput from '@/components/ui/BnInput.vue'
import BnSelect from '@/components/ui/BnSelect.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnEmptyState from '@/components/ui/BnEmptyState.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import ConfigFileViewer from '@/components/config/ConfigFileViewer.vue'
import { api } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { confidenceTone, ownershipTone } from '@/components/config/tones'
import type { Paginated } from '@/types/api'
import type { ConfigFile } from '@/types/discovery'

const { t } = useI18n()
const search = ref('')
const ownership = ref<string | null>(null)
const role = ref<string | null>(null)
const page = ref(1)
const viewerOpen = ref(false)
const viewerId = ref<number | null>(null)

const { data, loading, error, run } = useAsync(() =>
  api.get<Paginated<ConfigFile>>('/config/files', {
    search: search.value || undefined,
    ownership: ownership.value || undefined,
    role: role.value || undefined,
    page: page.value,
  }),
)

let timer: ReturnType<typeof setTimeout> | null = null
watch(search, () => {
  if (timer) clearTimeout(timer)
  timer = setTimeout(() => {
    page.value = 1
    run()
  }, 250)
})
watch([ownership, role], () => {
  page.value = 1
  run()
})
watch(page, run)

const ownershipOptions = computed(() => [
  { value: null, label: t('config.allOwnership') },
  ...['managed', 'discovered', 'external'].map((o) => ({ value: o, label: t('discovery.ownership.' + o) })),
])
const roleOptions = computed(() => [
  { value: null, label: t('discovery.allRoles') },
  ...['main', 'site', 'snippet', 'upstream', 'hook', 'php_pool', 'other'].map((r) => ({ value: r, label: t('discovery.roles.' + r) })),
])

function open(id: number) {
  viewerId.value = id
  viewerOpen.value = true
}
</script>

<template>
  <div>
    <BnPageHeader :title="$t('nav.config')" :subtitle="$t('config.subtitle')" />

    <BnCard :padded="false">
      <div class="flex flex-wrap gap-3 border-b border-slate-100 p-4 dark:border-slate-800">
        <BnInput v-model="search" :placeholder="$t('config.searchPlaceholder')" ltr class="w-full sm:w-72" :aria-label="$t('common.search')" />
        <BnSelect v-model="ownership" :options="ownershipOptions" class="w-44" :aria-label="$t('config.ownership')" />
        <BnSelect v-model="role" :options="roleOptions" class="w-44" :aria-label="$t('discovery.role')" />
      </div>

      <div v-if="loading && !data" class="p-5"><BnSkeleton :lines="6" /></div>
      <div v-else-if="error" class="p-5"><BnErrorState :error="error" @retry="run" /></div>
      <div v-else-if="!data?.data.length" class="p-5">
        <BnEmptyState :icon="FileCode2" :title="$t('config.emptyTitle')" :text="$t('config.emptyText')">
          <BnButton :icon="Radar" @click="$router.push('/discovery')">{{ $t('discovery.run') }}</BnButton>
        </BnEmptyState>
      </div>
      <template v-else>
        <BnTable>
          <thead>
            <tr>
              <th>{{ $t('common.path') }}</th>
              <th>{{ $t('config.ownership') }}</th>
              <th>{{ $t('discovery.role') }}</th>
              <th>{{ $t('discovery.confidenceLabel') }}</th>
              <th>{{ $t('common.status') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="f in data.data" :key="f.id" class="cursor-pointer" @click="open(f.id)">
              <td>
                <button type="button" class="text-start font-mono text-xs text-slate-900 hover:underline focus-visible:underline focus-visible:outline-none dark:text-slate-100" dir="ltr" @click.stop="open(f.id)">{{ f.path }}</button>
                <div v-if="f.is_symlink && f.real_path" class="text-xs text-slate-500" dir="ltr">→ {{ f.real_path }}</div>
              </td>
              <td><BnBadge :tone="ownershipTone(f.ownership)">{{ $t('discovery.ownership.' + f.ownership) }}</BnBadge></td>
              <td><BnBadge>{{ $t('discovery.roles.' + f.role) }}</BnBadge></td>
              <td><BnBadge v-if="f.parse_status" :tone="confidenceTone(f.parse_status)">{{ $t('discovery.confidence.' + f.parse_status) }}</BnBadge></td>
              <td>
                <BnBadge v-if="!f.exists_on_disk" tone="danger">{{ $t('config.missing') }}</BnBadge>
                <BnBadge v-else-if="!f.is_enabled" tone="warning">{{ $t('discovery.notLoaded') }}</BnBadge>
                <BnBadge v-else tone="success">{{ $t('config.loaded') }}</BnBadge>
              </td>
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

    <ConfigFileViewer v-model:open="viewerOpen" :file-id="viewerId" />
  </div>
</template>
