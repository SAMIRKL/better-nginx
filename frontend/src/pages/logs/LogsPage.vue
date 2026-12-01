<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Download, Radio, Pause, ArrowUpToLine, FileText, Search } from 'lucide-vue-next'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnCard from '@/components/ui/BnCard.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnInput from '@/components/ui/BnInput.vue'
import BnSelect from '@/components/ui/BnSelect.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import BnEmptyState from '@/components/ui/BnEmptyState.vue'
import { api, ApiError } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { useToastStore } from '@/stores/toast'
import { downloadFile } from '@/lib/download'
import { bytes, isolate } from '@/lib/format'
import type { LogFile, LogLine, LogList, LogRead } from '@/types/monitoring'

const { t } = useI18n()
const toast = useToastStore()
const route = useRoute()
const router = useRouter()

const MAX_LINES = 5000
const LIVE_EVERY = 2000

const list = useAsync(() => api.get<LogList>('/logs'))

// grouped by website, then the server wide logs
const groups = computed(() => {
  const out = new Map<string, LogFile[]>()
  for (const f of list.data.value?.files ?? []) {
    const key = f.website ? f.website.name : t('logs.serverLogs')
    if (!out.has(key)) out.set(key, [])
    out.get(key)!.push(f)
  }
  return [...out.entries()]
})

const path = ref<string | null>(null)
const file = computed(() => list.data.value?.files.find((f) => f.path === path.value) ?? null)

// default: ?path=, else the main error log, else the first file
watch(
  () => list.data.value,
  (l) => {
    if (!l || path.value) return
    const wanted = typeof route.query.path === 'string' ? route.query.path : null
    path.value = (wanted && l.files.some((f) => f.path === wanted) ? wanted : null) ?? l.files.find((f) => f.name === 'error.log')?.path ?? l.files[0]?.path ?? null
  },
)
function select(f: LogFile) {
  path.value = f.path
  router.replace({ query: { ...route.query, path: f.path } })
}

// ---- reading
const filter = reactive({ text: '', ip: '', status: '', host: '', since: '', until: '' })
const lineCount = ref(200)
const lines = ref<LogLine[]>([])
const startOffset = ref(0)
const endOffset = ref(0)
const exhausted = ref(false)
const loading = ref(false)
const error = ref<ApiError | null>(null)
const notice = ref<string | null>(null)
const viewer = ref<HTMLElement | null>(null)

const statuses = computed(() => [
  { value: '', label: t('logs.anyStatus') },
  ...['2xx', '3xx', '4xx', '404', '5xx', '502', '504'].map((s) => ({ value: s, label: s })),
])
const counts = [100, 200, 500, 1000, 2000].map((n) => ({ value: n, label: t('logs.lastLines', { n }) }))

function filterParams() {
  const ts = (v: string) => (v ? Math.floor(new Date(v).getTime() / 1000) : undefined)
  return {
    text: filter.text || undefined,
    ip: filter.ip || undefined,
    status: filter.status || undefined,
    host: filter.host || undefined,
    since: ts(filter.since),
    until: ts(filter.until),
  }
}
const filtering = computed(() => Object.values(filterParams()).some((v) => v !== undefined))

async function read(params: Record<string, unknown>) {
  return api.get<LogRead>('/logs/read', { path: path.value, lines: lineCount.value, filter: filterParams(), ...params })
}

async function load() {
  if (!path.value) return
  stopLive()
  loading.value = true
  error.value = null
  notice.value = null
  try {
    const r = await read({ mode: 'tail' })
    lines.value = r.lines
    startOffset.value = r.start_offset
    endOffset.value = r.end_offset
    exhausted.value = r.exhausted || r.compressed
    await scrollToEnd(true)
  } catch (e) {
    lines.value = []
    error.value = e as ApiError
  } finally {
    loading.value = false
  }
}
watch([path, lineCount], load)

async function older() {
  loading.value = true
  try {
    const r = await read({ mode: 'tail', before: startOffset.value })
    lines.value = [...r.lines, ...lines.value]
    startOffset.value = r.start_offset
    exhausted.value = r.exhausted || r.lines.length === 0
  } catch (e) {
    toast.error(t('logs.readFailed'), (e as ApiError).message)
  } finally {
    loading.value = false
  }
}

// ---- live (polls new lines after the last offset)
const live = ref(false)
let timer: ReturnType<typeof setTimeout> | null = null
const canLive = computed(() => !!file.value && !file.value.compressed && !file.value.rotated)

async function tick() {
  if (!live.value) return
  try {
    const r = await read({ mode: 'follow', after: endOffset.value, lines: 2000 })
    if (r.rotated) notice.value = t('logs.rotatedNotice')
    if (r.lines.length) {
      const stick = atBottom()
      lines.value = [...lines.value, ...r.lines]
      if (lines.value.length > MAX_LINES) {
        // keep memory bounded; older lines can be loaded again
        lines.value = lines.value.slice(-MAX_LINES)
        startOffset.value = lines.value[0]!.offset
        exhausted.value = false
      }
      await scrollToEnd(stick)
    }
    endOffset.value = r.end_offset
  } catch (e) {
    toast.error(t('logs.liveStopped'), (e as ApiError).message)
    stopLive()
    return
  }
  if (live.value) timer = setTimeout(tick, LIVE_EVERY)
}
function startLive() {
  live.value = true
  tick()
}
function stopLive() {
  live.value = false
  if (timer) clearTimeout(timer)
  timer = null
}
onBeforeUnmount(stopLive)

function atBottom() {
  const el = viewer.value
  return !el || el.scrollHeight - el.scrollTop - el.clientHeight < 40
}
async function scrollToEnd(force: boolean) {
  await nextTick()
  if (force && viewer.value) viewer.value.scrollTop = viewer.value.scrollHeight
}

function applyFilter() {
  load()
}
function clearFilter() {
  Object.assign(filter, { text: '', ip: '', status: '', host: '', since: '', until: '' })
  load()
}

// level / status colouring, only on the token itself
function severity(text: string): 'danger' | 'warning' | null {
  const level = text.match(/\[(emerg|alert|crit|error|warn)\]/)?.[1]
  if (level) return level === 'warn' ? 'warning' : 'danger'
  const status = text.match(/" (\d{3}) /)?.[1]
  if (status) return status[0] === '5' ? 'danger' : status[0] === '4' ? 'warning' : null
  return null
}

const downloading = ref(false)
async function download() {
  if (!file.value) return
  downloading.value = true
  try {
    await downloadFile(`/api/v1/logs/download?path=${encodeURIComponent(file.value.path)}`, file.value.name)
  } catch (e) {
    toast.error(t('logs.downloadFailed'), (e as Error).message)
  } finally {
    downloading.value = false
  }
}
</script>

<template>
  <div>
    <BnPageHeader :title="$t('nav.logs')" :subtitle="$t('logs.subtitle')" />

    <BnErrorState v-if="list.error.value" :error="list.error.value" @retry="list.run()" />
    <BnSkeleton v-else-if="list.loading.value && !list.data.value" class="h-96" />
    <BnEmptyState v-else-if="list.data.value && !list.data.value.files.length" :icon="FileText" :title="$t('logs.noFiles')" :text="$t('logs.noFilesText', { roots: list.data.value.roots.join(', ') })" />

    <div v-else-if="list.data.value" class="grid gap-4 lg:grid-cols-[18rem_minmax(0,1fr)]">
      <!-- files -->
      <BnCard :padded="false" class="self-start">
        <nav :aria-label="$t('logs.files')" class="max-h-[70vh] overflow-y-auto py-2">
          <div v-for="[group, files] in groups" :key="group" class="mb-2">
            <p class="px-4 py-1 text-[11px] font-medium tracking-wide text-slate-400 uppercase">{{ group }}</p>
            <button
              v-for="f in files"
              :key="f.path"
              type="button"
              class="flex w-full items-center justify-between gap-2 px-4 py-1.5 text-start text-sm outline-none hover:bg-slate-50 focus-visible:bg-slate-100 dark:hover:bg-slate-800/60 dark:focus-visible:bg-slate-800"
              :class="f.path === path ? 'bg-slate-100 font-medium dark:bg-slate-800' : ''"
              :aria-current="f.path === path ? 'true' : undefined"
              @click="select(f)"
            >
              <span class="min-w-0 truncate font-mono text-xs" :title="f.path">{{ f.name }}</span>
              <span class="shrink-0 text-xs text-slate-500 tabular-nums">{{ bytes(f.size) }}</span>
            </button>
          </div>
        </nav>
      </BnCard>

      <!-- viewer -->
      <div class="min-w-0 space-y-3">
        <BnCard v-if="file">
          <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="min-w-0">
              <div class="flex flex-wrap items-center gap-2">
                <span class="font-mono text-sm break-all">{{ file.path }}</span>
                <BnBadge v-if="file.rotated">{{ $t('logs.rotated') }}</BnBadge>
                <BnBadge v-if="file.compressed">gzip</BnBadge>
                <RouterLink v-if="file.website" :to="`/websites/${file.website.id}`" class="text-xs text-slate-500 underline-offset-2 hover:underline">{{ file.website.domain }}</RouterLink>
              </div>
              <p class="mt-0.5 text-xs text-slate-500">{{ $t('logs.fileInfo', { size: isolate(bytes(file.size)), at: isolate(new Date(file.mtime * 1000).toLocaleString()) }) }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
              <div class="w-40">
                <BnSelect v-model="lineCount" :options="counts" :aria-label="$t('logs.lines')" />
              </div>
              <BnButton v-if="!live" size="sm" :icon="Radio" :disabled="!canLive || loading" :title="canLive ? undefined : $t('logs.noLive')" @click="startLive">{{ $t('logs.live') }}</BnButton>
              <BnButton v-else size="sm" variant="primary" :icon="Pause" @click="stopLive">{{ $t('logs.pause') }}</BnButton>
              <BnButton size="sm" :icon="Download" :loading="downloading" @click="download">{{ $t('common.download') }}</BnButton>
            </div>
          </div>

          <form class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4" @submit.prevent="applyFilter">
            <BnInput v-model="filter.text" :label="$t('logs.filter.text')" :placeholder="$t('logs.filter.textPlaceholder')" />
            <BnInput v-model="filter.ip" :label="$t('logs.filter.ip')" placeholder="203.0.113.5" ltr mono />
            <BnSelect v-model="filter.status" :label="$t('logs.filter.status')" :options="statuses" :help="file.kind === 'error' ? $t('logs.filter.statusAccessOnly') : undefined" />
            <BnInput v-model="filter.host" :label="$t('logs.filter.host')" placeholder="example.com" ltr mono />
            <BnInput v-model="filter.since" type="datetime-local" :label="$t('logs.filter.since')" />
            <BnInput v-model="filter.until" type="datetime-local" :label="$t('logs.filter.until')" />
            <div class="flex items-end gap-2 sm:col-span-2">
              <BnButton type="submit" :icon="Search" :disabled="loading">{{ $t('common.apply') }}</BnButton>
              <BnButton v-if="filtering" variant="ghost" @click="clearFilter">{{ $t('common.clear') }}</BnButton>
            </div>
          </form>
        </BnCard>

        <p v-if="notice" class="rounded-lg bg-sky-50 px-3 py-2 text-sm text-sky-800 dark:bg-sky-950 dark:text-sky-300" role="status">{{ notice }}</p>
        <BnErrorState v-if="error" :error="error" @retry="load" />

        <div v-else class="overflow-hidden rounded-2xl border border-slate-200 bg-slate-950 dark:border-slate-800">
          <div class="flex items-center justify-between gap-2 border-b border-slate-800 px-3 py-2 text-xs text-slate-400">
            <span aria-live="polite">
              {{ $t('logs.showing', { n: lines.length }) }}<template v-if="filtering"> · {{ $t('logs.filtered') }}</template>
              <template v-if="live"> · <span class="text-green-400">{{ $t('logs.liveOn') }}</span></template>
            </span>
            <button v-if="!exhausted && lines.length" type="button" class="inline-flex items-center gap-1 rounded px-1.5 py-0.5 hover:bg-slate-800 hover:text-slate-200 disabled:opacity-50" :disabled="loading" @click="older">
              <ArrowUpToLine class="size-3.5" aria-hidden="true" />{{ $t('logs.older') }}
            </button>
          </div>
          <div ref="viewer" dir="ltr" class="scrollbar-thin h-[60vh] overflow-auto p-3 font-mono text-xs leading-5 text-slate-200" tabindex="0" :aria-label="$t('logs.content')">
            <p v-if="loading && !lines.length" class="text-slate-500">{{ $t('common.loading') }}</p>
            <p v-else-if="!lines.length" class="text-slate-500">{{ filtering ? $t('logs.noMatch') : $t('logs.empty') }}</p>
            <div
              v-for="l in lines"
              :key="l.offset"
              class="border-s-2 ps-2 break-all whitespace-pre-wrap"
              :class="{ 'border-red-500 text-red-200': severity(l.text) === 'danger', 'border-amber-500 text-amber-100': severity(l.text) === 'warning', 'border-transparent': !severity(l.text) }"
            >{{ l.text }}</div>
          </div>
        </div>

        <details v-if="list.data.value.logrotate" class="text-sm">
          <summary class="cursor-pointer text-slate-600 dark:text-slate-400">{{ $t('logs.logrotate') }}</summary>
          <pre dir="ltr" class="mt-2 overflow-x-auto rounded-lg bg-slate-100 p-3 font-mono text-xs dark:bg-slate-900">{{ list.data.value.logrotate }}</pre>
        </details>
      </div>
    </div>
  </div>
</template>
