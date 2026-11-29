<script setup lang="ts">
import { computed, ref, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { Radar, AlertTriangle, CheckCircle2, XCircle } from 'lucide-vue-next'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnCard from '@/components/ui/BnCard.vue'
import BnStat from '@/components/ui/BnStat.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnTabs from '@/components/ui/BnTabs.vue'
import BnTable from '@/components/ui/BnTable.vue'
import BnSelect from '@/components/ui/BnSelect.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnEmptyState from '@/components/ui/BnEmptyState.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import ConfigFileViewer from '@/components/config/ConfigFileViewer.vue'
import DiscoveryImport from './DiscoveryImport.vue'
import { api, ApiError } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { useOperation } from '@/composables/useOperation'
import { useToastStore } from '@/stores/toast'
import { useSystemStore } from '@/stores/system'
import { confidenceTone, ownershipTone, statusTone } from '@/components/config/tones'
import type { DiscoveryRun } from '@/types/discovery'

const { t } = useI18n()
const toast = useToastStore()
const system = useSystemStore()
const { operation, polling, track } = useOperation()

const { data: run, loading, error, reload } = useAsync(() => api.get<DiscoveryRun | null>('/discovery/latest'))
const tab = ref('files')
const roleFilter = ref<string | null>(null)
const statusFilter = ref<string | null>(null)
const viewerOpen = ref(false)
const viewerId = ref<number | null>(null)
const starting = ref(false)

const agentDown = computed(() => system.health !== null && !system.health.agent.available)

async function start() {
  starting.value = true
  try {
    const ref_ = await api.post<{ operation_id: string; already_running?: boolean }>('/discovery/run')
    starting.value = false
    const op = await track(ref_.operation_id)
    if (op.status === 'succeeded') toast.success(t('discovery.finished'))
    else toast.error(t('discovery.failedTitle'), op.error ?? undefined)
    await reload()
    system.refresh()
  } catch (e) {
    toast.error(t('discovery.failedTitle'), (e as ApiError).message)
  } finally {
    starting.value = false
  }
}

// a run started from somewhere else (installer, another tab) is picked up on load
onMounted(async () => {
  const r = await reload()
  if (r?.status === 'running' && r.operation_id) {
    await track(r.operation_id).catch(() => null)
    reload()
  }
})

const tabs = computed(() => [
  { key: 'files', label: t('discovery.tabs.files'), count: run.value?.configurations?.length },
  { key: 'import', label: t('discovery.tabs.import') },
  { key: 'warnings', label: t('discovery.tabs.warnings'), count: run.value?.warnings?.length },
  { key: 'capabilities', label: t('discovery.tabs.capabilities') },
  { key: 'services', label: t('discovery.tabs.services'), count: run.value?.services?.length },
])

const files = computed(() =>
  (run.value?.configurations ?? []).filter(
    (c) => (!roleFilter.value || c.role === roleFilter.value) && (!statusFilter.value || c.status === statusFilter.value),
  ),
)
const roleOptions = computed(() => [
  { value: null, label: t('discovery.allRoles') },
  ...[...new Set((run.value?.configurations ?? []).map((c) => c.role).filter(Boolean))].map((r) => ({ value: r as string, label: t('discovery.roles.' + r) })),
])
const statusOptions = computed(() => [
  { value: null, label: t('discovery.allStatuses') },
  ...[...new Set((run.value?.configurations ?? []).map((c) => c.status))].map((s) => ({ value: s, label: t('discovery.status.' + s) })),
])

const capabilityGroups = computed(() => {
  const caps = run.value?.capabilities ?? {}
  const entries = Object.entries(caps)
  return {
    available: entries.filter(([, v]) => v === 'available').map(([k]) => k),
    unavailable: entries.filter(([, v]) => v === 'unavailable').map(([k]) => k),
    unknown: entries.filter(([, v]) => v === 'unknown').map(([k]) => k),
  }
})

function openFile(id: number | null) {
  if (!id) return
  viewerId.value = id
  viewerOpen.value = true
}

const busy = computed(() => starting.value || polling.value)
const lastLog = computed(() => operation.value?.log?.slice(-6) ?? [])
</script>

<template>
  <div>
    <BnPageHeader :title="$t('nav.discovery')" :subtitle="$t('discovery.subtitle')">
      <template #actions>
        <BnButton variant="primary" :icon="Radar" :loading="busy" :disabled="busy || agentDown" @click="start">
          {{ busy ? $t('discovery.running') : run ? $t('discovery.runAgain') : $t('discovery.run') }}
        </BnButton>
      </template>
    </BnPageHeader>

    <!-- live progress -->
    <BnCard v-if="polling && operation" class="mb-6">
      <div class="flex items-center justify-between text-sm">
        <span class="font-medium text-slate-900 dark:text-slate-100">{{ $t('discovery.running') }}</span>
        <span class="text-slate-500">{{ operation.progress }}%</span>
      </div>
      <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800" role="progressbar" :aria-valuenow="operation.progress" aria-valuemin="0" aria-valuemax="100">
        <div class="h-full bg-slate-900 transition-all dark:bg-slate-100" :style="{ width: operation.progress + '%' }" />
      </div>
      <ul class="mt-3 space-y-0.5 text-xs text-slate-500">
        <li v-for="(l, i) in lastLog" :key="i">{{ l.message }}</li>
      </ul>
    </BnCard>

    <BnSkeleton v-if="loading && !run" :lines="6" />
    <BnErrorState v-else-if="error" :error="error" @retry="reload" />
    <BnEmptyState v-else-if="!run" :icon="Radar" :title="$t('discovery.emptyTitle')" :text="$t('discovery.emptyText')" />

    <template v-else-if="run.status !== 'running' || !polling">
      <!-- result banner: a failed run is shown as failed, never as "done" -->
      <div
        class="mb-6 flex items-start gap-3 rounded-2xl border p-4 text-sm"
        :class="{
          'border-green-200 bg-green-50 text-green-800 dark:border-green-900 dark:bg-green-950/40 dark:text-green-300': run.status === 'completed',
          'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-300': run.status === 'partial',
          'border-red-200 bg-red-50 text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300': run.status === 'failed',
          'border-slate-200 bg-slate-50 text-slate-700 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300': run.status === 'running',
        }"
      >
        <CheckCircle2 v-if="run.status === 'completed'" class="mt-0.5 h-4 w-4 shrink-0" />
        <AlertTriangle v-else-if="run.status === 'partial'" class="mt-0.5 h-4 w-4 shrink-0" />
        <XCircle v-else class="mt-0.5 h-4 w-4 shrink-0" />
        <div class="min-w-0">
          <p class="font-medium">{{ $t('discovery.result.' + run.status) }}</p>
          <p v-if="!run.nginx_found" class="mt-1">{{ $t('discovery.noNginx') }}</p>
          <p v-if="run.error" class="mt-1">{{ run.error }}</p>
          <pre v-if="run.status === 'failed' && run.dump_stderr" class="mt-2 whitespace-pre-wrap font-mono text-xs" dir="ltr">{{ run.dump_stderr }}</pre>
          <p class="mt-1 text-xs opacity-80">{{ $t('discovery.finishedAt', { at: run.finished_at ? new Date(run.finished_at).toLocaleString() : '—' }) }}</p>
        </div>
      </div>

      <!-- nginx install -->
      <BnCard v-if="run.nginx" :title="$t('discovery.nginxInstall')" class="mb-6">
        <dl class="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
          <div><dt class="text-xs text-slate-500">{{ $t('discovery.version') }}</dt><dd class="font-medium" dir="ltr">{{ run.nginx.version }} <span class="text-slate-500">({{ run.nginx.edition }})</span></dd></div>
          <div><dt class="text-xs text-slate-500">{{ $t('discovery.binary') }}</dt><dd class="font-mono text-xs" dir="ltr">{{ run.nginx.binary }}</dd></div>
          <div><dt class="text-xs text-slate-500">{{ $t('discovery.mainConfig') }}</dt><dd class="font-mono text-xs" dir="ltr">{{ run.nginx.conf_path }}</dd></div>
          <div><dt class="text-xs text-slate-500">{{ $t('discovery.service') }}</dt><dd>{{ run.nginx.unit ?? $t('discovery.noUnit') }}</dd></div>
          <div><dt class="text-xs text-slate-500">{{ $t('common.status') }}</dt><dd><BnBadge :tone="run.nginx.running ? 'success' : 'danger'" dot>{{ run.nginx.running ? $t('discovery.nginxRunning') : $t('discovery.nginxStopped') }}</BnBadge></dd></div>
          <div v-if="run.nginx.built_with"><dt class="text-xs text-slate-500">TLS</dt><dd class="text-xs" dir="ltr">{{ run.nginx.built_with }}</dd></div>
        </dl>
      </BnCard>

      <!-- counts -->
      <div v-if="run.summary" class="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <BnStat :label="$t('discovery.stats.serverBlocks')" :value="run.summary.server_blocks" :hint="$t('discovery.stats.enabled', { n: run.summary.enabled_server_blocks })" />
        <BnStat :label="$t('discovery.stats.domains')" :value="run.summary.domains" />
        <BnStat :label="$t('discovery.stats.certificates')" :value="run.summary.certificates" />
        <BnStat :label="$t('discovery.stats.upstreams')" :value="run.summary.upstreams" />
        <BnStat :label="$t('discovery.stats.phpVersions')" :value="run.summary.php_versions" :hint="$t('discovery.stats.pools', { n: run.summary.php_pools })" />
        <BnStat :label="$t('discovery.stats.files')" :value="run.summary.files" :hint="$t('discovery.stats.loaded', { n: run.summary.loaded_files })" />
        <BnStat :label="$t('discovery.stats.invalid')" :value="run.summary.invalid_files" :hint="$t('discovery.stats.partial', { n: run.summary.partial_files })" />
        <BnStat :label="$t('discovery.stats.warnings')" :value="run.summary.warnings" />
      </div>

      <BnTabs v-model="tab" :tabs="tabs" class="mb-4" />

      <!-- files -->
      <BnCard v-if="tab === 'files'" :padded="false">
        <div class="flex flex-wrap gap-3 border-b border-slate-100 p-4 dark:border-slate-800">
          <BnSelect v-model="roleFilter" :options="roleOptions" class="w-44" :aria-label="$t('discovery.role')" />
          <BnSelect v-model="statusFilter" :options="statusOptions" class="w-44" :aria-label="$t('common.status')" />
        </div>
        <BnTable>
          <thead>
            <tr>
              <th>{{ $t('common.path') }}</th>
              <th>{{ $t('discovery.role') }}</th>
              <th>{{ $t('common.status') }}</th>
              <th>{{ $t('discovery.confidenceLabel') }}</th>
              <th>{{ $t('discovery.domainsCol') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="c in files" :key="c.id" class="cursor-pointer" @click="openFile(c.configuration_file_id)">
              <td>
                <button type="button" class="text-start font-mono text-xs text-slate-900 hover:underline focus-visible:underline focus-visible:outline-none dark:text-slate-100" dir="ltr" @click.stop="openFile(c.configuration_file_id)">{{ c.path }}</button>
                <div v-if="c.warnings.length" class="mt-0.5 text-xs text-amber-700 dark:text-amber-400">{{ c.warnings[0] }}</div>
              </td>
              <td><BnBadge>{{ c.role ? $t('discovery.roles.' + c.role) : '—' }}</BnBadge></td>
              <td>
                <BnBadge :tone="statusTone(c.status)">{{ $t('discovery.status.' + c.status) }}</BnBadge>
                <BnBadge v-if="c.ownership && c.ownership !== 'discovered'" :tone="ownershipTone(c.ownership)" class="ms-1">{{ $t('discovery.ownership.' + c.ownership) }}</BnBadge>
              </td>
              <td><BnBadge :tone="confidenceTone(c.confidence)">{{ $t('discovery.confidence.' + c.confidence) }}</BnBadge></td>
              <td class="text-xs" dir="ltr">{{ c.domains.filter((d) => d !== '_').join(', ') || '—' }}</td>
            </tr>
          </tbody>
        </BnTable>
      </BnCard>

      <BnCard v-else-if="tab === 'import'">
        <DiscoveryImport @imported="reload" />
      </BnCard>

      <BnCard v-else-if="tab === 'warnings'">
        <BnEmptyState v-if="!run.warnings?.length" :title="$t('discovery.noWarnings')" />
        <ul v-else class="divide-y divide-slate-100 text-sm dark:divide-slate-800">
          <li v-for="(w, i) in run.warnings" :key="i" class="py-3">
            <p class="text-slate-900 dark:text-slate-100">{{ w.message }}</p>
            <p v-if="w.file" class="mt-0.5 font-mono text-xs text-slate-500" dir="ltr">{{ w.file }}<template v-if="w.line">:{{ w.line }}</template></p>
          </li>
        </ul>
      </BnCard>

      <BnCard v-else-if="tab === 'capabilities'">
        <p class="mb-4 text-sm text-slate-600 dark:text-slate-400">{{ $t('discovery.capabilitiesExplain') }}</p>
        <div class="grid gap-6 md:grid-cols-3">
          <div v-for="(list, group) in capabilityGroups" :key="group">
            <h3 class="mb-2 text-xs font-medium uppercase tracking-wide text-slate-500">{{ $t('common.' + group) }} ({{ list.length }})</h3>
            <ul class="space-y-1 text-sm">
              <li v-for="cap in list" :key="cap" class="font-mono text-xs" dir="ltr">{{ cap }}</li>
            </ul>
          </div>
        </div>
      </BnCard>

      <BnCard v-else-if="tab === 'services'">
        <BnEmptyState v-if="!run.services?.length" :title="$t('discovery.noServices')" :text="$t('discovery.noServicesText')" />
        <BnTable v-else>
          <thead><tr><th>Unit</th><th>{{ $t('common.type') }}</th><th>{{ $t('common.status') }}</th></tr></thead>
          <tbody>
            <tr v-for="s in run.services" :key="s.unit">
              <td class="font-mono text-xs" dir="ltr">{{ s.unit }}</td>
              <td>{{ s.kind }}</td>
              <td><BnBadge :tone="s.active_state === 'active' ? 'success' : s.active_state === 'failed' ? 'danger' : 'neutral'" dot>{{ s.active_state }} / {{ s.sub_state }}</BnBadge></td>
            </tr>
          </tbody>
        </BnTable>
      </BnCard>
    </template>

    <ConfigFileViewer v-model:open="viewerOpen" :file-id="viewerId" />
  </div>
</template>
