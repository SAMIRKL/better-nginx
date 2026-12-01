<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { CircleCheck, CircleAlert, Gauge } from 'lucide-vue-next'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnCard from '@/components/ui/BnCard.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnInput from '@/components/ui/BnInput.vue'
import BnTabs from '@/components/ui/BnTabs.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import BnTimeChart, { type ChartSeries } from '@/components/monitoring/BnTimeChart.vue'
import { api, ApiError } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { useToastStore } from '@/stores/toast'
import { useConfirmStore } from '@/stores/confirm'
import { useSystemStore } from '@/stores/system'
import { bytes, rate, percent, num } from '@/lib/format'
import type { MetricName, MonitoringStatus, Range, SeriesResponse } from '@/types/monitoring'

const { t } = useI18n()
const toast = useToastStore()
const confirm = useConfirmStore()
const system = useSystemStore()
const agentDown = computed(() => system.health !== null && !system.health.agent.available)

const range = ref<Range>('1h')
const seconds: Record<Range, number> = { '1h': 3600, '6h': 21600, '24h': 86400, '7d': 604800, '30d': 2592000 }
const ranges = computed(() => (['1h', '6h', '24h', '7d', '30d'] as Range[]).map((r) => ({ key: r, label: t('monitoring.ranges.' + r) })))

// the api takes 10 metrics per request
const groups: MetricName[][] = [
  ['cpu.usage', 'cpu.load1', 'mem.used_percent', 'disk.used_percent', 'net.rx_rate', 'net.tx_rate', 'nginx.rps', 'nginx.error_lines'],
  ['nginx.active', 'nginx.reading', 'nginx.writing', 'nginx.waiting', 'php.workers', 'php.memory'],
]
const query = (metrics: MetricName[]) => `/monitoring/series?range=${range.value}&` + metrics.map((m) => `metrics[]=${m}`).join('&')
const data = useAsync(async () => {
  const [a, b] = (await Promise.all(groups.map((g) => api.get<SeriesResponse>(query(g))))) as [SeriesResponse, SeriesResponse]
  return { ...a, series: { ...a.series, ...b.series } }
})
const status = useAsync(() => api.get<MonitoringStatus>('/monitoring/status'))
watch(range, () => data.run())

let timer: ReturnType<typeof setInterval> | null = null
onMounted(() => (timer = setInterval(() => data.run(), 60_000)))
onBeforeUnmount(() => timer && clearInterval(timer))

// one line per label (interface, mount, pool), or the metric's own name
function lines(metric: MetricName, name?: (label: string | null) => string): ChartSeries[] {
  return (data.data.value?.series[metric] ?? []).map((s) => ({ name: name ? name(s.label) : (s.label ?? t('monitoring.metrics.' + metric)), points: s.points }))
}
const named = (metrics: MetricName[]): ChartSeries[] =>
  metrics.flatMap((m) => (data.data.value?.series[m] ?? []).map((s) => ({ name: t('monitoring.metrics.' + m), points: s.points })))

const charts = computed(() => [
  { key: 'cpu', series: named(['cpu.usage', 'mem.used_percent']), format: (v: number) => percent(v, 0), max: 100 },
  { key: 'load', series: named(['cpu.load1']), format: (v: number) => num(v, 2) },
  { key: 'disk', series: lines('disk.used_percent'), format: (v: number) => percent(v, 0), max: 100 },
  {
    key: 'network',
    series: [...lines('net.rx_rate', (l) => t('monitoring.in', { name: l ?? '' })), ...lines('net.tx_rate', (l) => t('monitoring.out', { name: l ?? '' }))],
    format: (v: number) => rate(v),
  },
  { key: 'rps', series: named(['nginx.rps']), format: (v: number) => num(v, 2), source: 'stub_status' },
  { key: 'connections', series: named(['nginx.active', 'nginx.reading', 'nginx.writing', 'nginx.waiting']), format: (v: number) => num(v), source: 'stub_status', integer: true },
  { key: 'errors', series: named(['nginx.error_lines']), format: (v: number) => num(v, 1), source: 'error_logs' },
  { key: 'phpWorkers', series: lines('php.workers'), format: (v: number) => num(v, 1), source: 'php', integer: true },
  { key: 'phpMemory', series: lines('php.memory', (l) => 'PHP ' + (l ?? '')), format: (v: number) => bytes(v), source: 'php' },
])

const availability = computed(() => status.data.value?.availability ?? data.data.value?.availability ?? null)
const sources = ['system', 'stub_status', 'php', 'error_logs'] as const
const sourceReason = (key?: string) => (key ? availability.value?.[key as (typeof sources)[number]] : undefined)

// ---- stub_status endpoint
const enabling = ref(false)
async function enableEndpoint() {
  const s = status.data.value?.status_endpoint
  if (!s) return
  const ok = await confirm.ask({
    title: t('monitoring.endpoint.confirmTitle'),
    message: t('monitoring.endpoint.confirmText', { url: s.url ?? '', file: s.managed_file ?? '' }),
    confirmLabel: t('monitoring.endpoint.enable'),
  })
  if (!ok) return
  enabling.value = true
  try {
    await api.post('/monitoring/status-endpoint')
    toast.success(t('monitoring.endpoint.enabled'))
    status.run()
  } catch (e) {
    toast.error(t('monitoring.endpoint.failed'), (e as ApiError).message)
  } finally {
    enabling.value = false
  }
}

// ---- retention
const retention = ref<number | null>(null)
watch(() => status.data.value?.retention_days, (v) => (retention.value = v ?? null), { immediate: true })
const savingRetention = ref(false)
async function saveRetention() {
  savingRetention.value = true
  try {
    await api.put('/monitoring/settings', { retention_days: Number(retention.value) })
    toast.success(t('monitoring.retentionSaved'))
    status.run()
  } catch (e) {
    toast.error(t('common.somethingWrong'), (e as ApiError).message)
  } finally {
    savingRetention.value = false
  }
}
</script>

<template>
  <div>
    <BnPageHeader :title="$t('nav.monitoring')" :subtitle="$t('monitoring.subtitle')" />

    <!-- what could be read, and why not -->
    <BnCard :title="$t('monitoring.sources')" class="mb-6">
      <BnSkeleton v-if="status.loading.value && !status.data.value" class="h-16" />
      <BnErrorState v-else-if="status.error.value" :error="status.error.value" @retry="status.run()" />
      <div v-else-if="status.data.value" class="space-y-4">
        <p v-if="!availability" class="text-sm text-amber-700 dark:text-amber-400">{{ $t('monitoring.neverCollected') }}</p>
        <ul v-else class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <li v-for="s in sources" :key="s" class="flex items-start gap-2 text-sm">
            <CircleCheck v-if="availability[s]?.available" class="mt-0.5 size-4 shrink-0 text-green-600" aria-hidden="true" />
            <CircleAlert v-else class="mt-0.5 size-4 shrink-0 text-amber-600" aria-hidden="true" />
            <div class="min-w-0">
              <div class="font-medium">{{ $t('monitoring.source.' + s) }}</div>
              <div class="text-xs text-slate-500">
                {{ availability[s]?.available ? $t('common.available') : (availability[s]?.reason ?? $t('common.unavailable')) }}
              </div>
            </div>
          </li>
        </ul>
        <p v-if="availability?.checked_at" class="text-xs text-slate-500">{{ $t('monitoring.checkedAt', { at: new Date(availability.checked_at).toLocaleString() }) }}</p>

        <div
          v-if="!status.data.value.status_endpoint.answering"
          class="flex flex-wrap items-start justify-between gap-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm dark:border-amber-900 dark:bg-amber-950/40"
        >
          <div class="min-w-0">
            <div class="flex items-center gap-2 font-medium"><Gauge class="size-4" aria-hidden="true" />{{ $t('monitoring.endpoint.title') }}</div>
            <p class="mt-1 text-slate-600 dark:text-slate-400">
              {{ status.data.value.status_endpoint.module === 'unavailable' ? $t('monitoring.endpoint.noModule') : $t('monitoring.endpoint.text', { url: status.data.value.status_endpoint.url ?? '—' }) }}
            </p>
            <p v-if="status.data.value.status_endpoint.reason" class="mt-1 font-mono text-xs break-all text-slate-500">{{ status.data.value.status_endpoint.reason }}</p>
          </div>
          <BnButton
            v-if="status.data.value.status_endpoint.module !== 'unavailable'"
            size="sm"
            variant="primary"
            :loading="enabling"
            :disabled="agentDown || !status.data.value.status_endpoint.url"
            @click="enableEndpoint"
          >
            {{ $t('monitoring.endpoint.enable') }}
          </BnButton>
        </div>

        <details class="text-sm">
          <summary class="cursor-pointer text-slate-600 dark:text-slate-400">{{ $t('monitoring.notMeasured') }}</summary>
          <ul class="mt-2 list-disc space-y-1 ps-5 text-slate-600 dark:text-slate-400">
            <li v-for="(text, key) in status.data.value.not_available" :key="key">{{ text }}</li>
          </ul>
        </details>
      </div>
    </BnCard>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
      <BnTabs v-model="range" :tabs="ranges" />
      <span class="text-xs text-slate-500">{{ $t('monitoring.autoRefresh') }}</span>
    </div>

    <BnErrorState v-if="data.error.value" :error="data.error.value" @retry="data.run()" />
    <div v-else class="grid gap-4 lg:grid-cols-2">
      <BnCard v-for="c in charts" :key="c.key" :title="$t('monitoring.charts.' + c.key)">
        <BnSkeleton v-if="data.loading.value && !data.data.value" class="h-[200px]" />
        <template v-else>
          <p v-if="c.source && sourceReason(c.source) && !sourceReason(c.source)!.available" class="mb-2 text-xs text-amber-700 dark:text-amber-400">
            {{ sourceReason(c.source)!.reason }}
          </p>
          <BnTimeChart :series="c.series" :format="c.format" :max="c.max" :range="seconds[range]" :integer="c.integer" :label="$t('monitoring.charts.' + c.key)" />
        </template>
      </BnCard>
    </div>

    <BnCard :title="$t('monitoring.retention')" class="mt-6">
      <form class="flex flex-wrap items-end gap-3" @submit.prevent="saveRetention">
        <div class="w-40">
          <BnInput v-model="retention" type="number" :label="$t('monitoring.retentionDays')" />
        </div>
        <BnButton type="submit" :loading="savingRetention" :disabled="!retention">{{ $t('common.save') }}</BnButton>
        <p class="basis-full text-xs text-slate-500">{{ $t('monitoring.retentionHelp') }}</p>
      </form>
    </BnCard>
  </div>
</template>
