<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Lock, Link2, ShieldCheck, Check, Undo2, AlertTriangle, Pencil } from 'lucide-vue-next'
import BnButton from '@/components/ui/BnButton.vue'
import DiffView from './DiffView.vue'
import { ApiError } from '@/services/api'
import { useOperation } from '@/composables/useOperation'
import { useToastStore } from '@/stores/toast'
import { useConfirmStore } from '@/stores/confirm'
import { useSystemStore } from '@/stores/system'
import BnModal from '@/components/ui/BnModal.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import { api } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import type { ConfigFile, FileDiff } from '@/types/discovery'
import { confidenceTone, ownershipTone } from './tones'

const props = defineProps<{ fileId: number | null }>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ changed: [] }>()

const { t } = useI18n()
const toast = useToastStore()
const confirm = useConfirmStore()
const system = useSystemStore()
const { polling, track } = useOperation()
const busy = ref<string | null>(null)
const agentDown = computed(() => system.health !== null && !system.health.agent.available)

const { data: file, loading, error, run } = useAsync(
  () => api.get<ConfigFile>(`/config/files/${props.fileId}`),
  { immediate: false },
)

watch(
  () => [open.value, props.fileId],
  () => {
    if (open.value && props.fileId) run()
  },
  { immediate: true },
)

// external files: what changed on disk compared to our managed version
const diff = useAsync(() => api.get<FileDiff>(`/config/files/${props.fileId}/diff`), { immediate: false })
watch(file, (f) => {
  diff.data.value = null
  if (f?.ownership === 'external') diff.run()
})

async function refreshAll() {
  await run()
  emit('changed')
}

async function adopt() {
  if (!file.value) return
  const ok = await confirm.ask({
    title: t('config.adoptTitle'),
    message: t('config.adoptText', { path: file.value.path }),
    confirmLabel: t('config.adopt'),
  })
  if (!ok) return
  busy.value = 'adopt'
  try {
    await api.post(`/config/files/${file.value.id}/adopt`)
    toast.success(t('config.adopted'))
    await refreshAll()
  } catch (e) {
    toast.error(t('config.actionFailed'), (e as ApiError).message)
  } finally {
    busy.value = null
  }
}

async function accept() {
  if (!file.value) return
  const ok = await confirm.ask({
    title: t('config.acceptTitle'),
    message: t('config.acceptText'),
    confirmLabel: t('config.accept'),
  })
  if (!ok) return
  busy.value = 'accept'
  try {
    await api.post(`/config/files/${file.value.id}/accept`)
    toast.success(t('config.accepted'))
    await refreshAll()
  } catch (e) {
    toast.error(t('config.actionFailed'), (e as ApiError).message)
  } finally {
    busy.value = null
  }
}

async function overwrite() {
  if (!file.value) return
  const name = file.value.path.split('/').pop()!
  const ok = await confirm.ask({
    title: t('config.overwriteTitle'),
    message: t('config.overwriteText'),
    confirmLabel: t('config.overwrite'),
    danger: true,
    requireText: name,
  })
  if (!ok) return
  busy.value = 'overwrite'
  try {
    const ref_ = await api.post<{ operation_id: string }>(`/config/files/${file.value.id}/overwrite`, { confirm: name })
    const op = await track(ref_.operation_id)
    if (op.status === 'succeeded') toast.success(t('config.overwritten'))
    else toast.error(t('config.actionFailed'), op.error ?? undefined)
    await refreshAll()
  } catch (e) {
    toast.error(t('config.actionFailed'), (e as ApiError).message)
  } finally {
    busy.value = null
  }
}

// line numbers + error markers, rendered as plain text (never v-html)
const lines = computed(() => {
  const content = file.value?.content ?? ''
  const errLines = new Set((file.value?.parse_errors ?? []).map((e) => e.line))
  return content.split('\n').map((text, i) => ({ n: i + 1, text, error: errLines.has(i + 1) }))
})
</script>

<template>
  <BnModal v-model:open="open" :title="file?.path ?? $t('common.loading')" size="xl">
    <BnSkeleton v-if="loading && !file" :lines="8" />
    <BnErrorState v-else-if="error" :error="error" @retry="run" />
    <div v-else-if="file" class="space-y-4">
      <div class="flex flex-wrap items-center gap-2 text-xs">
        <BnBadge :tone="ownershipTone(file.ownership)">{{ $t('discovery.ownership.' + file.ownership) }}</BnBadge>
        <BnBadge>{{ $t('discovery.roles.' + file.role) }}</BnBadge>
        <BnBadge v-if="file.parse_status" :tone="confidenceTone(file.parse_status)">{{ $t('discovery.confidence.' + file.parse_status) }}</BnBadge>
        <BnBadge v-if="!file.is_enabled" tone="warning">{{ $t('discovery.notLoaded') }}</BnBadge>
        <span v-if="file.is_symlink && file.real_path" class="inline-flex items-center gap-1 text-slate-500" dir="ltr">
          <Link2 class="h-3.5 w-3.5" /> {{ file.real_path }}
        </span>
      </div>

      <!-- discovered: read only until adopted -->
      <div v-if="file.ownership === 'discovered'" class="flex flex-wrap items-start gap-3 rounded-lg bg-slate-50 p-3 text-xs text-slate-600 dark:bg-slate-800/60 dark:text-slate-300">
        <Lock class="mt-0.5 h-3.5 w-3.5 shrink-0" />
        <p class="min-w-0 flex-1">{{ $t('discovery.readOnlyExplain') }}</p>
        <BnButton v-if="file.exists_on_disk" size="sm" :icon="ShieldCheck" :loading="busy === 'adopt'" :disabled="!!busy || agentDown" @click="adopt">{{ $t('config.adopt') }}</BnButton>
      </div>

      <!-- external: changed outside the panel, deploys on it are blocked -->
      <div v-else-if="file.ownership === 'external'" class="space-y-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
        <div class="flex flex-wrap items-start gap-3">
          <AlertTriangle class="mt-0.5 h-3.5 w-3.5 shrink-0" />
          <p class="min-w-0 flex-1">{{ file.exists_on_disk ? $t('config.externalExplain') : $t('config.externalMissing') }}</p>
          <div class="flex gap-2">
            <BnButton v-if="file.exists_on_disk" size="sm" :icon="Check" :loading="busy === 'accept'" :disabled="!!busy || agentDown" @click="accept">{{ $t('config.accept') }}</BnButton>
            <BnButton size="sm" variant="danger" :icon="Undo2" :loading="busy === 'overwrite' || polling" :disabled="!!busy || agentDown" @click="overwrite">{{ $t('config.overwrite') }}</BnButton>
          </div>
        </div>
        <BnSkeleton v-if="diff.loading.value && !diff.data.value" :lines="3" />
        <DiffView v-else-if="diff.data.value" :hunks="diff.data.value.hunks" :old-label="$t('config.managedVersion')" :new-label="$t('config.diskVersion')" />
      </div>

      <div v-else class="flex flex-wrap items-start gap-3 rounded-lg bg-slate-50 p-3 text-xs text-slate-600 dark:bg-slate-800/60 dark:text-slate-300">
        <ShieldCheck class="mt-0.5 h-3.5 w-3.5 shrink-0" />
        <p class="min-w-0 flex-1">{{ file.edit_blocked ?? $t('config.managedExplain') }}</p>
        <BnButton v-if="!file.edit_blocked" size="sm" :icon="Pencil" @click="$router.push(`/config/files/${file.id}/edit`)">{{ $t('editor.open') }}</BnButton>
      </div>

      <ul v-if="file.parse_errors?.length" class="space-y-1 text-xs text-red-600">
        <li v-for="(e, i) in file.parse_errors" :key="i" dir="ltr">line {{ e.line }}:{{ e.column }} — {{ e.message }}</li>
      </ul>
      <ul v-if="file.analysis?.warnings?.length" class="space-y-1 text-xs text-amber-700 dark:text-amber-400">
        <li v-for="(w, i) in file.analysis.warnings" :key="i">{{ w }}</li>
      </ul>

      <p v-if="file.ownership === 'external'" class="text-xs font-medium text-slate-500">{{ $t('config.managedVersionCaption') }}</p>
      <div class="scrollbar-thin max-h-[60vh] overflow-auto rounded-lg border border-slate-200 bg-slate-50 font-mono text-xs dark:border-slate-800 dark:bg-slate-950" dir="ltr">
        <table class="w-full border-collapse">
          <tbody>
            <tr v-for="l in lines" :key="l.n" :class="l.error ? 'bg-red-50 dark:bg-red-950/40' : ''">
              <td class="w-10 select-none px-2 text-end align-top text-slate-400">{{ l.n }}</td>
              <td class="whitespace-pre px-2 text-slate-800 dark:text-slate-200">{{ l.text }}</td>
            </tr>
          </tbody>
        </table>
      </div>

      <p v-if="file.websites?.length" class="text-xs text-slate-500">
        {{ $t('discovery.usedBy') }}: {{ file.websites.map((w) => w.name).join(', ') }}
      </p>
    </div>
  </BnModal>
</template>
