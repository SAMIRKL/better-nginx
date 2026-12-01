<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Archive, Download, ShieldCheck, RotateCcw, Trash2, Plus, Info, FlaskConical } from 'lucide-vue-next'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnCard from '@/components/ui/BnCard.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnInput from '@/components/ui/BnInput.vue'
import BnSelect from '@/components/ui/BnSelect.vue'
import BnToggle from '@/components/ui/BnToggle.vue'
import BnCheckbox from '@/components/ui/BnCheckbox.vue'
import BnModal from '@/components/ui/BnModal.vue'
import BnTable from '@/components/ui/BnTable.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import BnEmptyState from '@/components/ui/BnEmptyState.vue'
import { api, ApiError } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { useOperation } from '@/composables/useOperation'
import { useToastStore } from '@/stores/toast'
import { useConfirmStore } from '@/stores/confirm'
import { useSystemStore } from '@/stores/system'
import type { Backup, BackupComponent, BackupList, BackupSettings } from '@/types/backup'

const { t } = useI18n()
const toast = useToastStore()
const confirm = useConfirmStore()
const system = useSystemStore()
const { operation, polling, track } = useOperation()
const agentDown = computed(() => system.health !== null && !system.health.agent.available)

const page = ref(1)
const list = useAsync(() => api.get<BackupList>(`/backups?page=${page.value}`))
watch(page, () => list.run())
const settings = useAsync(() => api.get<BackupSettings>('/backups/settings'))
const busy = ref<string | null>(null)

const statusTone = (b: Backup) => ({ completed: 'success', restored: 'info', pending: 'neutral', failed: 'danger', missing: 'warning' } as const)[b.status]
function size(n: number | null) {
  if (n === null) return '—'
  if (n < 1024) return `${n} B`
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`
  return `${(n / 1024 / 1024).toFixed(1)} MB`
}
const usable = (b: Backup) => !!b.archive_id && (b.status === 'completed' || b.status === 'restored')

// ---- create
const createOpen = ref(false)
const picked = ref<BackupComponent[]>(['nginx_managed', 'php', 'certs', 'panel'])
const note = ref('')
const allComponents: BackupComponent[] = ['nginx_managed', 'nginx', 'php', 'certs', 'panel']
function toggle(list: BackupComponent[], c: BackupComponent, on: boolean) {
  const i = list.indexOf(c)
  if (on && i < 0) list.push(c)
  if (!on && i >= 0) list.splice(i, 1)
}

async function create() {
  busy.value = 'create'
  try {
    const res = await api.post<{ operation_id: string }>('/backups', { components: picked.value, note: note.value || null })
    createOpen.value = false
    const op = await track(res.operation_id)
    if (op.status === 'succeeded') toast.success(t('backups.created'))
    else toast.error(t('backups.createFailed'), op.error ?? undefined)
    note.value = ''
  } catch (e) {
    toast.error(t('backups.createFailed'), (e as ApiError).message)
  } finally {
    busy.value = null
    list.run()
  }
}

async function verify(b: Backup) {
  busy.value = `verify-${b.id}`
  try {
    const r = await api.post<Backup>(`/backups/${b.id}/verify`)
    if (r.integrity === 'passed') toast.success(t('backups.verifyOk'))
    else toast.error(t('backups.verifyFailed'), r.error ?? undefined)
  } catch (e) {
    toast.error(t('backups.verifyFailed'), (e as ApiError).message)
  } finally {
    busy.value = null
    list.run()
  }
}

// a plain link would lose nothing, but fetch lets us show errors instead of a broken file
async function download(b: Backup) {
  busy.value = `download-${b.id}`
  try {
    const res = await fetch(`/api/v1/backups/${b.id}/download`, { credentials: 'same-origin', headers: { Accept: 'application/octet-stream' } })
    if (!res.ok) {
      const body = await res.json().catch(() => null)
      throw new Error(body?.message ?? res.statusText)
    }
    const url = URL.createObjectURL(await res.blob())
    const a = document.createElement('a')
    a.href = url
    a.download = `${b.archive_id}.bnbk`
    a.click()
    URL.revokeObjectURL(url)
  } catch (e) {
    toast.error(t('backups.downloadFailed'), (e as Error).message)
  } finally {
    busy.value = null
  }
}

async function remove(b: Backup) {
  const ok = await confirm.ask({ title: t('backups.deleteTitle'), message: t('backups.deleteText', { name: b.name }), danger: true, confirmLabel: t('common.delete') })
  if (!ok) return
  busy.value = `delete-${b.id}`
  try {
    await api.delete(`/backups/${b.id}`)
    toast.success(t('backups.deleted'))
  } catch (e) {
    toast.error(t('backups.deleteFailed'), (e as ApiError).message)
  } finally {
    busy.value = null
    list.run()
  }
}

// ---- restore: test first, then type the archive id
const restoreOf = ref<Backup | null>(null)
const restoreComponent = ref<BackupComponent | null>(null)
const typed = ref('')
const restoreResult = ref<{ ok: boolean; dry: boolean; text: string; drift?: number | null } | null>(null)
const restorable = computed(() => (restoreOf.value?.components ?? []).filter((c) => (settings.data.value?.restorable ?? ['nginx_managed', 'nginx', 'php']).includes(c)))

function openRestore(b: Backup) {
  restoreOf.value = b
  restoreComponent.value = (b.components ?? []).find((c) => ['nginx_managed', 'nginx', 'php'].includes(c)) ?? null
  typed.value = ''
  restoreResult.value = null
}

async function restore(dry: boolean) {
  if (!restoreOf.value || !restoreComponent.value) return
  busy.value = dry ? 'restore-test' : 'restore'
  restoreResult.value = null
  try {
    const res = await api.post<{ operation_id: string }>(`/backups/${restoreOf.value.id}/restore`, { component: restoreComponent.value, dry_run: dry, confirm: dry ? null : typed.value })
    const op = await track(res.operation_id)
    const r = (op.result ?? {}) as { changed?: number; unchanged?: number; drift?: number | null }
    restoreResult.value = op.status === 'succeeded'
      ? { ok: true, dry, text: t(dry ? 'backups.testOk' : 'backups.restored', { changed: r.changed ?? 0, unchanged: r.unchanged ?? 0 }), drift: r.drift }
      : { ok: false, dry, text: op.error ?? t('backups.restoreFailed') }
    if (!dry && op.status === 'succeeded') list.run()
  } catch (e) {
    restoreResult.value = { ok: false, dry, text: (e as ApiError).message }
  } finally {
    busy.value = null
  }
}

// ---- schedule and retention
const form = ref<BackupSettings | null>(null)
watch(() => settings.data.value, (s) => { form.value = s ? JSON.parse(JSON.stringify(s)) : null })
const scheduleOptions = computed(() => (['off', 'daily', 'weekly'] as const).map((v) => ({ value: v, label: t('backups.schedule.' + v) })))
const hourOptions = Array.from({ length: 24 }, (_, h) => ({ value: h, label: `${String(h).padStart(2, '0')}:00` }))
const settingsErrors = ref<Record<string, string>>({})

async function saveSettings() {
  if (!form.value) return
  busy.value = 'settings'
  settingsErrors.value = {}
  try {
    const { schedule, schedule_hour, components, retention_count, before_deploy } = form.value
    settings.data.value = await api.put<BackupSettings>('/backups/settings', { schedule, schedule_hour, components, retention_count: Number(retention_count), before_deploy })
    toast.success(t('backups.settingsSaved'))
  } catch (e) {
    settingsErrors.value = (e as ApiError).fieldErrors ?? {}
    toast.error(t('backups.settingsFailed'), (e as ApiError).message)
  } finally {
    busy.value = null
  }
}
</script>

<template>
  <div>
    <BnPageHeader :title="$t('nav.backups')" :subtitle="$t('backups.subtitle')">
      <template #actions>
        <BnButton variant="primary" :icon="Plus" :disabled="agentDown || !!busy" @click="createOpen = true">{{ $t('backups.create') }}</BnButton>
      </template>
    </BnPageHeader>

    <p class="mb-6 flex items-start gap-2 rounded-2xl border border-slate-200 bg-white p-4 text-sm text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300">
      <Info class="mt-0.5 h-4 w-4 shrink-0" />{{ $t('backups.encryptedNote') }}
    </p>
    <p v-if="list.data.value?.warning" class="mb-4 rounded-xl bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950/40 dark:text-amber-200" role="alert">
      {{ $t('backups.staleList', { reason: list.data.value.warning }) }}
    </p>
    <div v-if="polling && operation" class="mb-4 text-sm text-slate-600 dark:text-slate-400" role="status">{{ operation.log[operation.log.length - 1]?.message ?? $t('common.running') }}</div>

    <div class="grid gap-6 xl:grid-cols-[1fr_22rem]">
      <BnCard :padded="false">
        <BnSkeleton v-if="list.loading.value && !list.data.value" :lines="6" class="p-4" />
        <div v-else-if="list.error.value" class="p-4"><BnErrorState :error="list.error.value" @retry="list.run" /></div>
        <div v-else-if="!list.data.value?.backups.data.length" class="p-5"><BnEmptyState :icon="Archive" :title="$t('backups.emptyTitle')" :text="$t('backups.emptyText')" /></div>
        <template v-else>
          <BnTable>
            <thead><tr><th>{{ $t('common.name') }}</th><th>{{ $t('backups.contents') }}</th><th>{{ $t('backups.size') }}</th><th>{{ $t('common.status') }}</th><th class="text-end">{{ $t('common.actions') }}</th></tr></thead>
            <tbody>
              <tr v-for="b in list.data.value.backups.data" :key="b.id">
                <td>
                  <div class="font-medium">{{ b.name }}</div>
                  <div class="text-xs text-slate-500">
                    {{ $t('backups.type.' + b.type) }}<span v-if="b.user"> · {{ b.user }}</span><span v-if="b.note"> · {{ b.note }}</span>
                  </div>
                  <div v-if="b.archive_id" class="font-mono text-xs text-slate-400" dir="ltr">{{ b.archive_id }}</div>
                </td>
                <td class="text-xs">
                  <span v-if="b.components">{{ b.components.map((c) => $t('backups.components.' + c + '.short')).join(', ') }}</span>
                  <span v-else class="text-slate-500">{{ $t('backups.unknownContents') }}</span>
                  <div v-if="b.file_count !== null" class="text-slate-500">{{ $t('backups.files', { n: b.file_count }) }}</div>
                </td>
                <td class="whitespace-nowrap text-xs" dir="ltr">{{ size(b.size) }}</td>
                <td>
                  <BnBadge :tone="statusTone(b)" dot>{{ $t('backups.status.' + b.status) }}</BnBadge>
                  <div v-if="b.integrity" class="mt-1 text-xs" :class="b.integrity === 'passed' ? 'text-emerald-700 dark:text-emerald-400' : 'text-red-600'">
                    {{ $t('backups.integrity.' + b.integrity) }}<span v-if="b.verified_at"> · {{ new Date(b.verified_at).toLocaleDateString() }}</span>
                  </div>
                  <div v-if="b.error" class="mt-1 max-w-xs text-xs text-red-600">{{ b.error }}</div>
                  <div class="text-xs text-slate-500">{{ new Date(b.created_at).toLocaleString() }}</div>
                </td>
                <td class="text-end">
                  <div class="flex justify-end gap-1">
                    <BnButton size="sm" variant="ghost" :icon="ShieldCheck" :aria-label="$t('backups.verify')" :title="$t('backups.verify')" :loading="busy === `verify-${b.id}`" :disabled="!usable(b) || !!busy || agentDown" @click="verify(b)" />
                    <BnButton size="sm" variant="ghost" :icon="Download" :aria-label="$t('backups.download')" :title="$t('backups.download')" :loading="busy === `download-${b.id}`" :disabled="!usable(b) || !!busy || agentDown" @click="download(b)" />
                    <BnButton size="sm" variant="ghost" :icon="RotateCcw" :aria-label="$t('backups.restore')" :title="$t('backups.restore')" :disabled="!usable(b) || !!busy || agentDown" @click="openRestore(b)" />
                    <BnButton size="sm" variant="ghost" :icon="Trash2" :aria-label="$t('common.delete')" :title="$t('common.delete')" :loading="busy === `delete-${b.id}`" :disabled="!!busy || agentDown" @click="remove(b)" />
                  </div>
                </td>
              </tr>
            </tbody>
          </BnTable>
          <div v-if="list.data.value.backups.last_page > 1" class="flex items-center justify-between border-t border-slate-100 p-4 text-sm dark:border-slate-800">
            <span class="text-slate-500">{{ $t('config.pageOf', { page: list.data.value.backups.current_page, total: list.data.value.backups.last_page }) }}</span>
            <div class="flex gap-2">
              <BnButton size="sm" :disabled="page <= 1" @click="page--">{{ $t('common.back') }}</BnButton>
              <BnButton size="sm" :disabled="page >= list.data.value.backups.last_page" @click="page++">{{ $t('common.next') }}</BnButton>
            </div>
          </div>
        </template>
      </BnCard>

      <BnCard :title="$t('backups.automatic')">
        <BnSkeleton v-if="!form" :lines="5" />
        <div v-else class="space-y-4">
          <div class="grid grid-cols-2 gap-3">
            <BnSelect v-model="form.schedule" :label="$t('backups.scheduleLabel')" :options="scheduleOptions" />
            <BnSelect v-model="form.schedule_hour" :label="$t('backups.hour')" :options="hourOptions" :disabled="form.schedule === 'off'" />
          </div>
          <fieldset class="space-y-2" :disabled="form.schedule === 'off'">
            <legend class="text-sm font-medium text-slate-700 dark:text-slate-300">{{ $t('backups.scheduledContents') }}</legend>
            <BnCheckbox v-for="c in allComponents" :key="c" :model-value="form.components.includes(c)" :label="$t('backups.components.' + c + '.short')" @update:model-value="(on: boolean) => toggle(form!.components, c, on)" />
            <p v-if="settingsErrors.components" class="text-xs text-red-600">{{ settingsErrors.components }}</p>
          </fieldset>
          <BnInput v-model.number="form.retention_count" type="number" :label="$t('backups.retention')" :help="$t('backups.retentionHelp')" :error="settingsErrors.retention_count" ltr />
          <BnToggle v-model="form.before_deploy" :label="$t('backups.beforeDeploy')" :description="$t('backups.beforeDeployHelp')" />
          <div class="flex justify-end">
            <BnButton variant="primary" :loading="busy === 'settings'" :disabled="!!busy" @click="saveSettings">{{ $t('common.save') }}</BnButton>
          </div>
        </div>
      </BnCard>
    </div>

    <BnModal v-model:open="createOpen" :title="$t('backups.create')" size="md">
      <div class="space-y-3">
        <div v-for="c in allComponents" :key="c">
          <BnCheckbox :model-value="picked.includes(c)" :label="$t('backups.components.' + c + '.short')" :disabled="c === 'panel' && settings.data.value?.panel_export_ready === false" @update:model-value="(on: boolean) => toggle(picked, c, on)" />
          <p class="ms-6 text-xs text-slate-500">{{ $t('backups.components.' + c + '.help') }}</p>
          <p v-if="c === 'panel' && settings.data.value?.panel_export_ready === false" class="ms-6 text-xs text-amber-700 dark:text-amber-400">{{ $t('backups.panelNotReady') }}</p>
        </div>
        <BnInput v-model="note" :label="$t('backups.note')" :placeholder="$t('backups.notePlaceholder')" />
      </div>
      <template #footer>
        <BnButton variant="ghost" @click="createOpen = false">{{ $t('common.cancel') }}</BnButton>
        <BnButton variant="primary" :loading="busy === 'create'" :disabled="!picked.length || !!busy" @click="create">{{ $t('backups.create') }}</BnButton>
      </template>
    </BnModal>

    <BnModal :open="!!restoreOf" :title="$t('backups.restoreTitle')" size="lg" @update:open="(v: boolean) => { if (!v) restoreOf = null }">
      <div v-if="restoreOf" class="space-y-4">
        <p class="text-sm text-slate-600 dark:text-slate-400">{{ $t('backups.restoreExplain') }}</p>
        <p v-if="!restorable.length" class="text-sm text-amber-700 dark:text-amber-400">{{ $t('backups.nothingRestorable') }}</p>
        <BnSelect v-else v-model="restoreComponent" :label="$t('backups.restoreWhat')" :options="restorable.map((c) => ({ value: c, label: $t('backups.components.' + c + '.short') }))" />
        <p class="text-xs text-slate-500">{{ $t('backups.manualRestore') }}</p>
        <div v-if="restoreResult" class="whitespace-pre-wrap rounded-xl p-3 text-sm" :role="restoreResult.ok ? 'status' : 'alert'"
          :class="restoreResult.ok ? 'bg-emerald-50 text-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200' : 'bg-red-50 text-red-800 dark:bg-red-950/40 dark:text-red-200'">
          {{ restoreResult.text }}
          <RouterLink v-if="restoreResult.drift" to="/config" class="mt-1 block underline">{{ $t('backups.driftAfter', { n: restoreResult.drift }) }}</RouterLink>
        </div>
        <BnInput v-model="typed" :label="$t('backups.typeToConfirm', { id: restoreOf.archive_id })" :placeholder="restoreOf.archive_id ?? ''" mono ltr autocomplete="off" />
      </div>
      <template #footer>
        <BnButton variant="ghost" @click="restoreOf = null">{{ $t('common.close') }}</BnButton>
        <BnButton :icon="FlaskConical" :loading="busy === 'restore-test'" :disabled="!restoreComponent || !!busy" @click="restore(true)">{{ $t('backups.testRestore') }}</BnButton>
        <BnButton variant="danger" :icon="RotateCcw" :loading="busy === 'restore'" :disabled="!restoreComponent || typed !== restoreOf?.archive_id || !!busy" @click="restore(false)">{{ $t('backups.restore') }}</BnButton>
      </template>
    </BnModal>
  </div>
</template>
