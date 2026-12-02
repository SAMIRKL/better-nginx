<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { PackageCheck, Upload, RefreshCw, Download, Trash2, RotateCcw, Info, ShieldCheck, ShieldAlert } from 'lucide-vue-next'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnCard from '@/components/ui/BnCard.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnInput from '@/components/ui/BnInput.vue'
import BnToggle from '@/components/ui/BnToggle.vue'
import BnModal from '@/components/ui/BnModal.vue'
import BnTable from '@/components/ui/BnTable.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import BnEmptyState from '@/components/ui/BnEmptyState.vue'
import { api, ApiError } from '@/services/api'
import { bytes } from '@/lib/format'
import { useAsync } from '@/composables/useAsync'
import { useToastStore } from '@/stores/toast'
import type { FeedCheck, UpdatePackage, UpdateState, UpdateStatus } from '@/types/update'

const { t } = useI18n()
const toast = useToastStore()

const status = useAsync(() => api.get<UpdateStatus>('/updates'))
const busy = ref<string | null>(null)
const tone = (s: UpdateState['status']) => ({ running: 'info', succeeded: 'success', failed: 'danger', interrupted: 'warning' } as const)[s]

// ---- following a running update. The agent stops this panel halfway, so failed
// requests are expected for a while; we keep asking until the state is final.
const live = ref<UpdateState | null>(null)
const unreachable = ref(false)
const finished = ref<UpdateState | null>(null)
let timer: ReturnType<typeof setTimeout> | null = null

async function poll() {
  try {
    const s = await api.get<UpdateStatus>('/updates')
    unreachable.value = false
    status.data.value = s
    live.value = s.state
    if (s.state && s.state.status !== 'running') {
      finished.value = s.state
      live.value = null
      return
    }
  } catch {
    unreachable.value = true
  }
  timer = setTimeout(poll, 2000)
}
function follow(state: UpdateState) {
  live.value = state
  finished.value = null
  if (timer) clearTimeout(timer)
  timer = setTimeout(poll, 1500)
}
onBeforeUnmount(() => { if (timer) clearTimeout(timer) })
// opened while something runs (another tab, the command line)
watch(() => status.data.value?.state, (s) => { if (s?.status === 'running' && !live.value) follow(s) }, { immediate: true })

// CHANGELOG.md is wrapped at ~88 columns for the terminal; in a narrow card that wraps
// twice, so continuation lines (and plain paragraph lines) are joined back
function unwrap(text: string): string {
  return text.replace(/\n(?![\n-]|[A-Z][^\n]*\n- ) */g, ' ')
}

// ---- feed
const feed = ref<FeedCheck | null>(null)
// quiet = the check the page does by itself on open: the result shows in the card,
// no toast, and a feed that can't be reached isn't an error popup
async function check(quiet = false) {
  busy.value = 'check'
  try {
    feed.value = await api.post<FeedCheck>('/updates/check')
    if (!quiet && feed.value.configured && !feed.value.newer) toast.success(t('updates.upToDate'))
  } catch (e) {
    if (!quiet) toast.error(t('updates.checkFailed'), (e as ApiError).message)
  } finally {
    busy.value = null
  }
}
watch(() => status.data.value?.feed_configured, (on) => { if (on && !feed.value && !busy.value) check(true) }, { immediate: true })
async function downloadFromFeed() {
  busy.value = 'download'
  try {
    selected.value = await api.post<UpdatePackage>('/updates/download')
    await status.run()
  } catch (e) {
    toast.error(t('updates.downloadFailed'), (e as ApiError).message)
  } finally {
    busy.value = null
  }
}

// ---- upload
const pkgFile = ref<File | null>(null)
const sigFile = ref<File | null>(null)
const progress = ref(0)
async function upload() {
  if (!pkgFile.value || !sigFile.value) return
  const form = new FormData()
  form.append('package', pkgFile.value)
  form.append('signature', sigFile.value)
  busy.value = 'upload'
  progress.value = 0
  try {
    selected.value = await api.upload<UpdatePackage>('/updates/upload', form, (p) => (progress.value = p))
    pkgFile.value = sigFile.value = null
    await status.run()
  } catch (e) {
    toast.error(t('updates.uploadFailed'), (e as ApiError).message)
    await status.run()
  } finally {
    busy.value = null
  }
}
const fileOf = (e: Event) => (e.target as HTMLInputElement).files?.[0] ?? null

// ---- packages in the inbox
const selected = ref<UpdatePackage | null>(null)
async function inspect(name: string) {
  busy.value = `inspect-${name}`
  try {
    selected.value = await api.post<UpdatePackage>('/updates/inspect', { name })
  } catch (e) {
    toast.error(t('updates.verifyFailed'), (e as ApiError).message)
  } finally {
    busy.value = null
  }
}
async function discard(name: string) {
  busy.value = `discard-${name}`
  try {
    await api.delete(`/updates/packages/${encodeURIComponent(name)}`)
    if (selected.value?.name === name) selected.value = null
    await status.run()
  } catch (e) {
    toast.error(t('updates.discardFailed'), (e as ApiError).message)
  } finally {
    busy.value = null
  }
}

// ---- install
const installOpen = ref(false)
const withBackup = ref(true)
const allowDowngrade = ref(false)
async function install() {
  if (!selected.value) return
  busy.value = 'apply'
  try {
    const r = await api.post<{ state: UpdateState }>('/updates/apply', { name: selected.value.name, backup: withBackup.value, allow_downgrade: allowDowngrade.value })
    installOpen.value = false
    selected.value = null
    follow(r.state)
  } catch (e) {
    toast.error(t('updates.applyFailed'), (e as ApiError).message)
  } finally {
    busy.value = null
  }
}

// ---- rollback: only the last finished update, when it is what's running
const rollbackOpen = ref(false)
const typed = ref('')
const lastUpdate = computed(() => status.data.value?.history.find((h) => h.kind === 'update' && h.status === 'succeeded') ?? null)
const canRollback = computed(() => !!lastUpdate.value && lastUpdate.value.to === status.data.value?.current && status.data.value?.history[0]?.kind !== 'rollback')
async function rollback() {
  busy.value = 'rollback'
  try {
    const r = await api.post<{ state: UpdateState }>('/updates/rollback', { confirm: typed.value })
    rollbackOpen.value = false
    typed.value = ''
    follow(r.state)
  } catch (e) {
    toast.error(t('updates.rollbackFailed'), (e as ApiError).message)
  } finally {
    busy.value = null
  }
}

const reload = () => window.location.reload()
const when = (s?: string) => (s ? new Date(s).toLocaleString() : '—')
</script>

<template>
  <div>
    <BnPageHeader :title="$t('nav.updates')" :subtitle="$t('updates.subtitle')">
      <template #actions>
        <BnButton :icon="RefreshCw" :loading="status.loading.value" :disabled="!!live" @click="status.run">{{ $t('common.refresh') }}</BnButton>
      </template>
    </BnPageHeader>

    <BnSkeleton v-if="status.loading.value && !status.data.value" :lines="6" />
    <BnErrorState v-else-if="status.error.value && !status.data.value" :error="status.error.value" @retry="status.run" />

    <template v-else-if="status.data.value">
      <!-- running -->
      <BnCard v-if="live" class="mb-6" :title="$t(live.kind === 'rollback' ? 'updates.rollingBack' : 'updates.updating', { from: live.from, to: live.to })">
        <p class="mb-3 text-sm text-slate-600 dark:text-slate-400" role="status">
          {{ unreachable ? $t('updates.restarting') : $t('updates.runningHelp') }}
        </p>
        <ol class="space-y-1 text-sm">
          <li v-for="(s, i) in live.steps" :key="i" :class="s.error ? 'text-red-600' : 'text-slate-700 dark:text-slate-300'">
            <span class="me-2 font-mono text-xs text-slate-400" dir="ltr">{{ new Date(s.at).toLocaleTimeString() }}</span>{{ s.message }}
          </li>
        </ol>
      </BnCard>

      <!-- just finished -->
      <div v-if="finished" class="mb-6 rounded-2xl p-4 text-sm" :role="finished.status === 'succeeded' ? 'status' : 'alert'"
        :class="finished.status === 'succeeded' ? 'bg-emerald-50 text-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200' : 'bg-red-50 text-red-800 dark:bg-red-950/40 dark:text-red-200'">
        <p class="font-medium">
          {{ finished.status === 'succeeded'
            ? $t(finished.kind === 'rollback' ? 'updates.rolledBackTo' : 'updates.updatedTo', { v: finished.to })
            : $t('updates.failedText', { error: finished.error ?? '' }) }}
        </p>
        <p v-if="finished.status !== 'succeeded'" class="mt-1">{{ finished.rolled_back ? $t('updates.autoRolledBack', { v: finished.from }) : $t('updates.notRolledBack') }}</p>
        <BnButton v-if="finished.status === 'succeeded'" class="mt-3" size="sm" variant="primary" @click="reload">{{ $t('updates.reload') }}</BnButton>
      </div>

      <div class="grid gap-6 xl:grid-cols-[1fr_24rem]">
        <div class="space-y-6">
          <!-- packages -->
          <BnCard :title="$t('updates.packages')" :padded="false">
            <div v-if="!status.data.value.packages.length" class="p-5">
              <BnEmptyState :icon="PackageCheck" :title="$t('updates.noPackages')" :text="$t('updates.noPackagesText')" />
            </div>
            <BnTable v-else>
              <thead><tr><th>{{ $t('updates.file') }}</th><th class="text-end">{{ $t('common.actions') }}</th></tr></thead>
              <tbody>
                <tr v-for="p in status.data.value.packages" :key="p">
                  <td class="font-mono text-xs" dir="ltr">{{ p }}</td>
                  <td class="text-end">
                    <div class="flex justify-end gap-1">
                      <BnButton size="sm" :icon="ShieldCheck" :loading="busy === `inspect-${p}`" :disabled="!!busy || !!live" @click="inspect(p)">{{ $t('updates.verify') }}</BnButton>
                      <BnButton size="sm" variant="ghost" :icon="Trash2" :aria-label="$t('common.delete')" :title="$t('common.delete')" :loading="busy === `discard-${p}`" :disabled="!!busy || !!live" @click="discard(p)" />
                    </div>
                  </td>
                </tr>
              </tbody>
            </BnTable>

            <div v-if="selected" class="space-y-3 border-t border-slate-100 p-5 dark:border-slate-800">
              <div class="flex flex-wrap items-center gap-2">
                <BnBadge tone="success" dot>{{ $t('updates.signatureOk') }}</BnBadge>
                <span class="text-sm font-medium" dir="ltr">{{ selected.current }} → {{ selected.version }}</span>
                <BnBadge v-if="!selected.newer" tone="warning">{{ $t('updates.notNewer') }}</BnBadge>
              </div>
              <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-xs text-slate-600 dark:text-slate-400">
                <dt>{{ $t('updates.built') }}</dt><dd dir="ltr">{{ when(selected.built_at) }} · {{ selected.commit }}</dd>
                <dt>{{ $t('updates.size') }}</dt><dd dir="ltr">{{ bytes(selected.size) }}</dd>
                <dt>sha256</dt><dd class="break-all font-mono" dir="ltr">{{ selected.sha256 }}</dd>
              </dl>
              <div>
                <div class="mb-1 text-sm font-medium">{{ $t('updates.changelog') }}</div>
                <pre v-if="selected.changelog" class="max-h-60 overflow-auto whitespace-pre-wrap rounded-xl bg-slate-50 p-3 text-xs dark:bg-slate-800/60" dir="ltr">{{ unwrap(selected.changelog) }}</pre>
                <p v-else class="text-xs text-slate-500">{{ $t('updates.noChangelog') }}</p>
              </div>
              <div class="flex justify-end gap-2">
                <BnButton variant="ghost" @click="selected = null">{{ $t('common.close') }}</BnButton>
                <BnButton variant="primary" :icon="PackageCheck" :disabled="!!busy || !!live" @click="allowDowngrade = false; withBackup = true; installOpen = true">
                  {{ $t('updates.install', { v: selected.version }) }}
                </BnButton>
              </div>
            </div>
          </BnCard>

          <!-- history -->
          <BnCard :title="$t('updates.history')" :padded="false">
            <div v-if="!status.data.value.history.length" class="p-5 text-sm text-slate-500">{{ $t('updates.noHistory') }}</div>
            <BnTable v-else>
              <thead><tr><th>{{ $t('common.type') }}</th><th>{{ $t('updates.versions') }}</th><th>{{ $t('common.status') }}</th><th>{{ $t('updates.started') }}</th></tr></thead>
              <tbody>
                <tr v-for="h in status.data.value.history" :key="h.id + h.kind">
                  <td>{{ $t('updates.kind.' + h.kind) }}</td>
                  <td class="whitespace-nowrap font-mono text-xs" dir="ltr">{{ h.from }} → {{ h.to }}</td>
                  <td>
                    <BnBadge :tone="tone(h.status)" dot>{{ $t('updates.status.' + h.status) }}</BnBadge>
                    <div v-if="h.error" class="mt-1 max-w-md text-xs text-red-600">{{ h.error }}</div>
                    <div v-if="h.status === 'failed'" class="text-xs text-slate-500">{{ h.rolled_back ? $t('updates.autoRolledBack', { v: h.from }) : $t('updates.notRolledBack') }}</div>
                    <details class="mt-1 text-xs text-slate-500">
                      <summary class="cursor-pointer">{{ $t('updates.steps', { n: h.steps.length }) }}</summary>
                      <ol class="mt-1 space-y-0.5">
                        <li v-for="(s, i) in h.steps" :key="i" :class="{ 'text-red-600': s.error }">{{ s.message }}</li>
                      </ol>
                    </details>
                  </td>
                  <td class="whitespace-nowrap text-xs text-slate-500">{{ when(h.started_at) }}</td>
                </tr>
              </tbody>
            </BnTable>
          </BnCard>
        </div>

        <div class="space-y-6">
          <BnCard :title="$t('updates.installed')">
            <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 text-sm">
              <dt class="text-slate-500">{{ $t('updates.panel') }}</dt><dd class="font-mono" dir="ltr">{{ status.data.value.current }}</dd>
              <dt class="text-slate-500">{{ $t('updates.agent') }}</dt><dd class="font-mono" dir="ltr">{{ status.data.value.agent_version }}</dd>
            </dl>
            <p class="mt-3 flex items-start gap-2 text-xs" :class="status.data.value.release_key ? 'text-slate-500' : 'text-red-600'">
              <component :is="status.data.value.release_key ? ShieldCheck : ShieldAlert" class="mt-0.5 h-4 w-4 shrink-0" />
              {{ status.data.value.release_key ? $t('updates.keyPresent') : $t('updates.keyMissing') }}
            </p>
            <div v-if="canRollback" class="mt-4 border-t border-slate-100 pt-4 dark:border-slate-800">
              <p class="mb-2 text-xs text-slate-500">{{ $t('updates.rollbackHelp', { v: lastUpdate?.from }) }}</p>
              <BnButton size="sm" :icon="RotateCcw" :disabled="!!busy || !!live" @click="typed = ''; rollbackOpen = true">{{ $t('updates.rollback', { v: lastUpdate?.from }) }}</BnButton>
            </div>
          </BnCard>

          <BnCard :title="$t('updates.get')">
            <div class="space-y-5">
              <div>
                <div class="mb-2 text-sm font-medium">{{ $t('updates.feed') }}</div>
                <p v-if="!status.data.value.feed_configured" class="flex items-start gap-2 text-xs text-slate-500">
                  <Info class="mt-0.5 h-4 w-4 shrink-0" />{{ $t('updates.noFeed') }}
                </p>
                <template v-else>
                  <BnButton size="sm" :icon="RefreshCw" :loading="busy === 'check'" :disabled="!!busy || !!live" @click="check()">{{ $t('updates.check') }}</BnButton>
                  <div v-if="feed && feed.configured" class="mt-3 space-y-2 text-sm">
                    <p v-if="!feed.newer" class="text-slate-600 dark:text-slate-400">{{ $t('updates.upToDate') }}</p>
                    <template v-else>
                      <p><span class="font-medium" dir="ltr">{{ feed.version }}</span> {{ $t('updates.available') }}</p>
                      <pre v-if="feed.changelog" class="max-h-40 overflow-auto whitespace-pre-wrap rounded-xl bg-slate-50 p-2 text-xs dark:bg-slate-800/60" dir="ltr">{{ unwrap(feed.changelog) }}</pre>
                      <BnButton size="sm" variant="primary" :icon="Download" :loading="busy === 'download'" :disabled="!!busy || !!live" @click="downloadFromFeed">{{ $t('updates.downloadVerify') }}</BnButton>
                    </template>
                  </div>
                </template>
              </div>

              <div class="border-t border-slate-100 pt-4 dark:border-slate-800">
                <div class="mb-2 text-sm font-medium">{{ $t('updates.upload') }}</div>
                <label class="mb-2 block text-xs text-slate-600 dark:text-slate-400">
                  {{ $t('updates.packageFile') }}
                  <input type="file" accept=".gz" class="mt-1 block w-full text-xs" @change="pkgFile = fileOf($event)" />
                </label>
                <label class="mb-3 block text-xs text-slate-600 dark:text-slate-400">
                  {{ $t('updates.signatureFile') }}
                  <input type="file" accept=".sig" class="mt-1 block w-full text-xs" @change="sigFile = fileOf($event)" />
                </label>
                <BnButton size="sm" :icon="Upload" :loading="busy === 'upload'" :disabled="!pkgFile || !sigFile || !!busy || !!live" @click="upload">
                  {{ busy === 'upload' ? $t('updates.uploading', { p: progress }) : $t('updates.uploadVerify') }}
                </BnButton>
                <p class="mt-2 text-xs text-slate-500">{{ $t('updates.cliHint') }}</p>
              </div>
            </div>
          </BnCard>
        </div>
      </div>
    </template>

    <BnModal v-model:open="installOpen" :title="$t('updates.installTitle', { v: selected?.version })" size="md">
      <div class="space-y-4 text-sm">
        <ol class="list-decimal space-y-1 ps-5 text-slate-600 dark:text-slate-400">
          <li v-if="withBackup">{{ $t('updates.stepBackup') }}</li>
          <li>{{ $t('updates.stepStop') }}</li>
          <li>{{ $t('updates.stepDb') }}</li>
          <li>{{ $t('updates.stepMigrate') }}</li>
          <li>{{ $t('updates.stepStart') }}</li>
        </ol>
        <p class="text-xs text-slate-500">{{ $t('updates.nginxUntouched') }}</p>
        <BnToggle v-model="withBackup" :label="$t('updates.backupFirst')" :description="$t('updates.backupFirstHelp')" />
        <BnToggle v-if="selected && !selected.newer" v-model="allowDowngrade" :label="$t('updates.allowDowngrade')" :description="$t('updates.allowDowngradeHelp')" />
      </div>
      <template #footer>
        <BnButton variant="ghost" @click="installOpen = false">{{ $t('common.cancel') }}</BnButton>
        <BnButton variant="primary" :loading="busy === 'apply'" :disabled="!!busy || (!!selected && !selected.newer && !allowDowngrade)" @click="install">{{ $t('updates.installNow') }}</BnButton>
      </template>
    </BnModal>

    <BnModal v-model:open="rollbackOpen" :title="$t('updates.rollbackTitle', { v: lastUpdate?.from })" size="md">
      <div class="space-y-3 text-sm">
        <p class="text-slate-600 dark:text-slate-400">{{ $t('updates.rollbackExplain', { v: lastUpdate?.from, date: when(lastUpdate?.started_at) }) }}</p>
        <BnInput v-model="typed" :label="$t('common.typeToConfirm', { text: 'rollback' })" placeholder="rollback" mono ltr autocomplete="off" />
      </div>
      <template #footer>
        <BnButton variant="ghost" @click="rollbackOpen = false">{{ $t('common.cancel') }}</BnButton>
        <BnButton variant="danger" :icon="RotateCcw" :loading="busy === 'rollback'" :disabled="typed !== 'rollback' || !!busy" @click="rollback">{{ $t('updates.rollbackNow') }}</BnButton>
      </template>
    </BnModal>
  </div>
</template>
