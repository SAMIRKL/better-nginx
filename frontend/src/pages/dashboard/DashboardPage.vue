<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  Server, Cpu, MemoryStick, HardDrive, Network, Activity, Gauge, Globe, Plus, ArrowLeftRight, ShieldCheck, RefreshCw, RotateCcw,
  FlaskConical, ScrollText, ArrowUpRight,
} from 'lucide-vue-next'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnStat from '@/components/ui/BnStat.vue'
import BnCard from '@/components/ui/BnCard.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import BnTimeChart from '@/components/monitoring/BnTimeChart.vue'
import NotificationLevel from '@/components/notifications/NotificationLevel.vue'
import { api } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { useNginxActions } from '@/composables/useNginxActions'
import { useSystemStore } from '@/stores/system'
import { bytes, rate, percent, num, duration, isolate } from '@/lib/format'
import type { DashboardData, SeriesResponse } from '@/types/monitoring'

const { t } = useI18n()
const system = useSystemStore()
const nginxActions = useNginxActions()
const agentDown = computed(() => system.health !== null && !system.health.agent.available)

const dash = useAsync(() => api.get<DashboardData>('/dashboard'))
const history = useAsync(() =>
  api.get<SeriesResponse>('/monitoring/series', { range: '1h', metrics: ['cpu.usage', 'mem.used_percent', 'nginx.rps'] }),
)
let timer: ReturnType<typeof setInterval> | null = null
onMounted(() => {
  timer = setInterval(() => {
    dash.run()
    history.run()
  }, 30_000)
})
onBeforeUnmount(() => timer && clearInterval(timer))

const d = computed(() => dash.data.value)
const nginx = computed(() => (d.value?.nginx.available ? d.value.nginx : null))
const sys = computed(() => (d.value?.system.available ? d.value.system : null))
const stub = computed(() => nginx.value?.stub_status ?? null)

const memPercent = computed(() => (sys.value && sys.value.memory.total ? (sys.value.memory.used / sys.value.memory.total) * 100 : null))
// the fullest real disk is the one that matters
const disk = computed(() => {
  const disks = sys.value?.disks ?? []
  return disks.reduce<(typeof disks)[number] | null>((worst, x) => (!worst || x.used / x.total > worst.used / worst.total ? x : worst), null)
})

const nginxState = computed(() => {
  if (!d.value) return null
  if (!d.value.nginx.available) return { tone: 'neutral' as const, label: t('common.unknown') }
  if (!d.value.nginx.installed) return { tone: 'neutral' as const, label: t('dashboard.notInstalled') }
  return d.value.nginx.running ? { tone: 'success' as const, label: t('dashboard.running') } : { tone: 'danger' as const, label: t('dashboard.stopped') }
})

const chartSeries = computed(() => {
  const s = history.data.value?.series ?? {}
  return {
    usage: [
      ...(s['cpu.usage'] ?? []).map((x) => ({ name: t('monitoring.metrics.cpu.usage'), points: x.points })),
      ...(s['mem.used_percent'] ?? []).map((x) => ({ name: t('monitoring.metrics.mem.used_percent'), points: x.points })),
    ],
    rps: (s['nginx.rps'] ?? []).map((x) => ({ name: t('monitoring.metrics.nginx.rps'), points: x.points })),
  }
})

const unitTone = (state: string) => (state === 'active' ? 'success' : state === 'failed' ? 'danger' : state === 'activating' || state === 'reloading' ? 'info' : 'neutral')

async function nginxAction(a: 'test' | 'reload' | 'restart') {
  await nginxActions.run(a)
  dash.run()
}
</script>

<template>
  <div>
    <BnPageHeader :title="$t('nav.dashboard')" :subtitle="$t('app.tagline')">
      <template #actions>
        <BnButton size="sm" variant="ghost" :icon="RefreshCw" :loading="dash.loading.value" @click="dash.run(); history.run()">{{ $t('common.refresh') }}</BnButton>
      </template>
    </BnPageHeader>

    <!-- quick actions -->
    <section class="mb-6" :aria-label="$t('dashboard.quickActions')">
      <div class="flex flex-wrap gap-2">
        <BnButton variant="primary" size="sm" :icon="Plus" @click="$router.push('/websites/new')">{{ $t('dashboard.actions.website') }}</BnButton>
        <BnButton size="sm" :icon="ArrowLeftRight" @click="$router.push('/proxy/new')">{{ $t('dashboard.actions.proxy') }}</BnButton>
        <BnButton size="sm" :icon="ShieldCheck" @click="$router.push('/ssl/issue')">{{ $t('dashboard.actions.ssl') }}</BnButton>
        <BnButton size="sm" :icon="FlaskConical" :loading="nginxActions.busy.value === 'test'" :disabled="agentDown" @click="nginxAction('test')">{{ $t('nginx.test') }}</BnButton>
        <BnButton size="sm" :icon="RefreshCw" :loading="nginxActions.busy.value === 'reload'" :disabled="agentDown" @click="nginxAction('reload')">{{ $t('nginx.reload') }}</BnButton>
        <BnButton size="sm" :icon="RotateCcw" :loading="nginxActions.busy.value === 'restart'" :disabled="agentDown" @click="nginxAction('restart')">{{ $t('nginx.restart') }}</BnButton>
        <BnButton size="sm" variant="ghost" :icon="ScrollText" @click="$router.push('/logs')">{{ $t('dashboard.actions.logs') }}</BnButton>
      </div>
    </section>

    <BnErrorState v-if="dash.error.value && !d" :error="dash.error.value" @retry="dash.run()" />
    <div v-else-if="!d" class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
      <BnSkeleton v-for="i in 8" :key="i" class="h-28" />
    </div>

    <template v-else>
      <p v-if="d.monitoring === null" class="mb-4 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-950/50 dark:text-amber-300">
        {{ $t('dashboard.collectorNeverRan') }}
      </p>

      <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <BnStat :label="$t('dashboard.nginx')" :value="nginx ? (nginx.version ?? '—') : null" :icon="Server" :unavailable-reason="d.nginx.available ? undefined : d.nginx.reason">
          <div v-if="nginxState" class="mt-2 flex flex-wrap items-center gap-2">
            <BnBadge :tone="nginxState.tone" dot>{{ nginxState.label }}</BnBadge>
            <span v-if="nginx?.edition" class="text-xs text-slate-500">{{ nginx.edition }}</span>
          </div>
        </BnStat>
        <BnStat
          :label="$t('dashboard.connections')"
          :value="stub?.available ? num(stub.active) : null"
          :icon="Activity"
          :hint="stub?.available ? $t('dashboard.connectionsHint', { reading: stub.reading, writing: stub.writing, waiting: stub.waiting }) : undefined"
          :unavailable-reason="stub && !stub.available ? (stub.reason ?? undefined) : !nginx && !d.nginx.available ? d.nginx.reason : undefined"
        >
          <RouterLink v-if="stub && !stub.available" to="/monitoring" class="mt-1 inline-block text-xs font-medium underline underline-offset-2">{{ $t('dashboard.setUpStatus') }}</RouterLink>
        </BnStat>
        <BnStat
          :label="$t('dashboard.rps')"
          :value="nginx?.rps ? num(nginx.rps.value, 2) : null"
          :icon="Gauge"
          :hint="stub?.available ? $t('dashboard.totalRequests', { n: isolate(num(stub.requests)) }) : undefined"
          :unavailable-reason="nginx && !nginx.rps ? $t('dashboard.rpsUnavailable') : undefined"
        />
        <BnStat :label="$t('dashboard.websites')" :value="num(d.websites.enabled)" :icon="Globe" :hint="$t('dashboard.websitesHint', { total: d.websites.total, disabled: d.websites.disabled, error: d.websites.error })" />

        <BnStat
          :label="$t('dashboard.cpu')"
          :value="sys && sys.cpu.usage_percent !== null ? percent(sys.cpu.usage_percent) : null"
          :icon="Cpu"
          :hint="sys ? $t('dashboard.cpuHint', { cores: sys.cpu.cores, load: num(sys.cpu.load1, 2) }) : undefined"
          :unavailable-reason="d.system.available ? $t('dashboard.cpuFirst') : d.system.reason"
        />
        <BnStat
          :label="$t('dashboard.memory')"
          :value="memPercent !== null ? percent(memPercent) : null"
          :icon="MemoryStick"
          :hint="sys ? $t('dashboard.ofTotal', { used: isolate(bytes(sys.memory.used)), total: isolate(bytes(sys.memory.total)) }) : undefined"
          :unavailable-reason="d.system.available ? undefined : d.system.reason"
        />
        <BnStat
          :label="disk ? $t('dashboard.diskMount', { mount: isolate(disk.mount) }) : $t('dashboard.disk')"
          :value="disk ? percent((disk.used / disk.total) * 100) : null"
          :icon="HardDrive"
          :hint="disk ? $t('dashboard.diskFree', { free: isolate(bytes(disk.free)) }) : undefined"
          :unavailable-reason="d.system.available ? $t('dashboard.noDisk') : d.system.reason"
        />
        <BnStat
          :label="$t('dashboard.network')"
          :value="sys?.network ? rate(sys.network.rx_rate) : null"
          :icon="Network"
          :hint="sys?.network ? $t('dashboard.networkHint', { tx: isolate(rate(sys.network.tx_rate)), uptime: isolate(duration(sys.uptime_seconds)) }) : undefined"
          :unavailable-reason="d.system.available ? $t('dashboard.networkUnavailable') : d.system.reason"
        />
      </div>

      <div class="mt-6 grid gap-4 lg:grid-cols-2">
        <BnCard :title="$t('dashboard.usageChart')" :subtitle="$t('dashboard.lastHour')">
          <BnSkeleton v-if="!history.data.value && history.loading.value" class="h-[180px]" />
          <BnTimeChart v-else :series="chartSeries.usage" :format="(v: number) => percent(v, 0)" :max="100" :height="180" :label="$t('dashboard.usageChart')" />
        </BnCard>
        <BnCard :title="$t('dashboard.rpsChart')" :subtitle="$t('dashboard.lastHour')">
          <BnSkeleton v-if="!history.data.value && history.loading.value" class="h-[180px]" />
          <BnTimeChart v-else :series="chartSeries.rps" :format="(v: number) => num(v, 2)" :height="180" :label="$t('dashboard.rpsChart')" />
        </BnCard>
      </div>

      <div class="mt-6 grid gap-4 lg:grid-cols-3">
        <!-- ssl -->
        <BnCard :title="$t('dashboard.ssl')">
          <p class="text-sm text-slate-600 dark:text-slate-400">
            {{ $t('dashboard.sslSummary', { total: d.certificates.total, expired: d.certificates.expired }) }}
          </p>
          <ul v-if="d.certificates.expiring_soon.length" class="mt-3 space-y-2">
            <li v-for="c in d.certificates.expiring_soon" :key="c.id" class="flex items-center justify-between gap-2 text-sm">
              <RouterLink :to="`/ssl/${c.id}`" class="min-w-0 truncate hover:underline">{{ c.domains?.[0] ?? c.name }}</RouterLink>
              <BnBadge :tone="c.days_left !== null && c.days_left < 0 ? 'danger' : c.days_left !== null && c.days_left < 14 ? 'warning' : 'info'">
                {{ c.days_left !== null && c.days_left < 0 ? $t('dashboard.expired') : $t('dashboard.daysLeft', { n: c.days_left ?? '?' }) }}
              </BnBadge>
            </li>
          </ul>
          <p v-else class="mt-3 text-sm text-slate-500">{{ $t('dashboard.noneExpiring') }}</p>
        </BnCard>

        <!-- php -->
        <BnCard :title="$t('dashboard.php')">
          <p v-if="!d.php.available" class="text-sm text-slate-500">{{ d.php.reason }}</p>
          <p v-else-if="!d.php.versions.length" class="text-sm text-slate-500">{{ $t('dashboard.noPhp') }}</p>
          <ul v-else class="space-y-2">
            <li v-for="v in d.php.versions" :key="v.id" class="flex items-center justify-between gap-2 text-sm">
              <span>PHP {{ v.version }}</span>
              <span class="flex items-center gap-2">
                <span class="text-xs text-slate-500">{{ $t('dashboard.phpWorkers', { workers: v.workers, pools: v.pools }) }}</span>
                <BnBadge :tone="v.running ? 'success' : 'danger'" dot>{{ v.running ? $t('dashboard.running') : $t('dashboard.stopped') }}</BnBadge>
              </span>
            </li>
          </ul>
        </BnCard>

        <!-- services -->
        <BnCard :title="$t('dashboard.services')">
          <p v-if="!d.services.available" class="text-sm text-slate-500">{{ d.services.reason }}</p>
          <p v-else-if="!d.services.systemd" class="text-sm text-slate-500">{{ $t('dashboard.noSystemd', { init: d.services.init }) }}</p>
          <ul v-else class="space-y-2">
            <li v-for="u in d.services.units" :key="u.unit" class="flex items-center justify-between gap-2 text-sm">
              <span class="min-w-0 truncate font-mono text-xs">{{ u.unit }}</span>
              <BnBadge :tone="unitTone(u.active_state)" dot>{{ u.active_state }}</BnBadge>
            </li>
          </ul>
          <RouterLink to="/services" class="mt-3 inline-flex items-center gap-1 text-xs font-medium hover:underline">{{ $t('dashboard.openServices') }}<ArrowUpRight class="size-3.5 rtl:-scale-x-100" aria-hidden="true" /></RouterLink>
        </BnCard>
      </div>

      <div class="mt-6 grid gap-4 lg:grid-cols-3">
        <!-- recent errors -->
        <BnCard :title="$t('dashboard.recentErrors')" class="lg:col-span-2">
          <p v-if="!d.errors.available" class="text-sm text-slate-500">{{ d.errors.reason }}</p>
          <p v-else-if="!d.errors.lines.length" class="text-sm text-slate-500">{{ $t('dashboard.noErrors', { n: d.errors.files_checked }) }}</p>
          <ul v-else class="space-y-2" dir="ltr">
            <li v-for="(l, i) in d.errors.lines" :key="i" class="text-xs">
              <RouterLink :to="{ path: '/logs', query: { path: l.path } }" class="block rounded-lg p-2 hover:bg-slate-50 dark:hover:bg-slate-800/60">
                <div class="flex flex-wrap items-center gap-2 text-slate-500">
                  <BnBadge :tone="l.level === 'error' ? 'warning' : 'danger'">{{ l.level }}</BnBadge>
                  <span class="font-mono">{{ l.path }}</span>
                </div>
                <p class="mt-1 font-mono break-all text-slate-700 dark:text-slate-300">{{ l.text }}</p>
              </RouterLink>
            </li>
          </ul>
        </BnCard>

        <!-- notifications -->
        <BnCard :title="$t('notifications.title')">
          <p v-if="!d.notifications.recent.length" class="text-sm text-slate-500">{{ $t('notifications.noneUnread') }}</p>
          <ul v-else class="space-y-3">
            <li v-for="n in d.notifications.recent" :key="n.id" class="text-sm">
              <NotificationLevel :level="n.level" />
              <p class="mt-1 break-words">{{ n.title }}</p>
            </li>
          </ul>
          <RouterLink to="/notifications" class="mt-3 inline-flex items-center gap-1 text-xs font-medium hover:underline">
            {{ $t('dashboard.allNotifications', { n: d.notifications.unread }) }}<ArrowUpRight class="size-3.5 rtl:-scale-x-100" aria-hidden="true" />
          </RouterLink>
        </BnCard>
      </div>
    </template>
  </div>
</template>
