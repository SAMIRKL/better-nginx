<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { onBeforeRouteLeave, useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Save, FlaskConical, History, SpellCheck, AlertTriangle, Lock } from 'lucide-vue-next'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnInput from '@/components/ui/BnInput.vue'
import BnModal from '@/components/ui/BnModal.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import BnCodeEditor from '@/components/config/BnCodeEditor.vue'
import DiffView from '@/components/config/DiffView.vue'
import { ownershipTone } from '@/components/config/tones'
import { api, ApiError } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { useOperation } from '@/composables/useOperation'
import { useToastStore } from '@/stores/toast'
import { useConfirmStore } from '@/stores/confirm'
import type { ConfigFile, DiffHunk, FileVersion } from '@/types/discovery'

type Problem = { line: number; column?: number; message: string }

const route = useRoute()
const { t } = useI18n()
const toast = useToastStore()
const confirm = useConfirmStore()
const { operation, polling, track } = useOperation()
const id = computed(() => Number(route.params.id))

const { data: file, loading, error, run } = useAsync(() => api.get<ConfigFile>(`/config/files/${id.value}`))
const text = ref('')
const baseSha = ref('')
const summary = ref('')
const problems = ref<Problem[]>([])
const testResult = ref<{ ok: boolean; output: string } | null>(null)
const busy = ref<string | null>(null)
const editorRef = ref<InstanceType<typeof BnCodeEditor> | null>(null)

watch(file, (f) => {
  if (!f) return
  text.value = f.content ?? ''
  baseSha.value = f.sha256 ?? ''
  problems.value = []
  testResult.value = null
})

const dirty = computed(() => !!file.value && text.value !== (file.value.content ?? ''))
const readOnly = computed(() => !!file.value?.edit_blocked)
const language = computed(() => (file.value?.role === 'php_pool' ? 'ini' : 'nginx'))
// adopted files live outside our folder: saving writes over the original in place
const outsideManaged = computed(() => !!file.value && !file.value.path.includes('/better-nginx/'))

// nginx / php-fpm say "in /path/file.conf:12", turn that into markers on our file
function linesFrom(output: string): Problem[] {
  if (!file.value) return []
  const out: Problem[] = []
  const re = new RegExp(file.value.path.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ':(\\d+)', 'g')
  for (const line of output.split('\n')) {
    const m = [...line.matchAll(re)][0]
    if (m) out.push({ line: Number(m[1]), message: line.trim() })
  }
  return out
}

async function check(realTest: boolean) {
  if (!file.value) return
  busy.value = realTest ? 'test' : 'check'
  testResult.value = null
  try {
    const res = await api.post<{ parse_errors: Problem[]; test: { ok: boolean; output: string } | null }>(
      `/config/files/${file.value.id}/${realTest ? 'validate' : 'check'}`,
      { content: text.value, test: realTest },
    )
    problems.value = res.parse_errors
    if (res.test) {
      testResult.value = res.test
      if (!res.test.ok) problems.value = linesFrom(res.test.output)
    }
    if (!res.parse_errors.length && (!res.test || res.test.ok)) toast.success(realTest ? t('editor.testOk') : t('editor.checkOk'))
  } catch (e) {
    toast.error(t('editor.checkFailed'), (e as ApiError).message)
  } finally {
    busy.value = null
  }
}

async function save() {
  if (!file.value || !dirty.value || readOnly.value || busy.value) return
  if (outsideManaged.value) {
    const ok = await confirm.ask({ title: t('editor.saveOutsideTitle'), message: t('editor.saveOutsideText', { path: file.value.path }), confirmLabel: t('editor.save') })
    if (!ok) return
  }
  busy.value = 'save'
  testResult.value = null
  try {
    const res = await api.put<{ operation_id: string }>(`/config/files/${file.value.id}`, { content: text.value, base_sha256: baseSha.value, summary: summary.value || undefined })
    const op = await track(res.operation_id)
    if (op.status === 'succeeded') {
      toast.success(t('editor.saved'))
      summary.value = ''
      await run()
    } else {
      // the pipeline put the old file back; keep the user's text so they can fix it
      const out = op.error ?? ''
      testResult.value = { ok: false, output: out }
      problems.value = linesFrom(out)
      toast.error(t('editor.saveFailed'), out)
    }
  } catch (e) {
    const err = e as ApiError
    toast.error(t('editor.saveFailed'), err.message)
  } finally {
    busy.value = null
  }
}

// ---- history
const historyOpen = ref(false)
const versions = ref<FileVersion[] | null>(null)
const picked = ref<{ id: number; content: string; hunks: DiffHunk[] } | null>(null)

async function openHistory() {
  historyOpen.value = true
  picked.value = null
  versions.value = await api.get<FileVersion[]>(`/config/files/${id.value}/history`)
}

async function pick(v: FileVersion) {
  picked.value = await api.get(`/config/files/${id.value}/history/${v.id}`)
}

async function restore() {
  if (!picked.value || !file.value) return
  busy.value = 'restore'
  try {
    const res = await api.post<{ operation_id: string }>(`/config/files/${file.value.id}/restore`, { version_id: picked.value.id, base_sha256: baseSha.value })
    const op = await track(res.operation_id)
    if (op.status === 'succeeded') toast.success(t('editor.restored'))
    else toast.error(t('editor.saveFailed'), op.error ?? undefined)
    historyOpen.value = false
    await run()
  } catch (e) {
    toast.error(t('editor.saveFailed'), (e as ApiError).message)
  } finally {
    busy.value = null
  }
}

// ---- don't lose edits
onBeforeRouteLeave(async () => {
  if (!dirty.value || busy.value === 'save') return true
  return confirm.ask({ title: t('editor.leaveTitle'), message: t('editor.leaveText'), danger: true, confirmLabel: t('editor.discard') })
})
function beforeUnload(e: BeforeUnloadEvent) {
  if (dirty.value) e.preventDefault()
}
onMounted(() => window.addEventListener('beforeunload', beforeUnload))
onBeforeUnmount(() => window.removeEventListener('beforeunload', beforeUnload))
</script>

<template>
  <div>
    <BnPageHeader :title="file ? file.path.split('/').pop()! : $t('editor.title')" :crumbs="[{ label: $t('nav.config'), to: '/config' }]">
      <template v-if="file" #actions>
        <BnButton :icon="History" @click="openHistory">{{ $t('editor.history') }}</BnButton>
        <template v-if="!readOnly">
          <BnButton :icon="SpellCheck" :loading="busy === 'check'" :disabled="!!busy" @click="check(false)">{{ $t('editor.check') }}</BnButton>
          <BnButton :icon="FlaskConical" :loading="busy === 'test'" :disabled="!!busy" @click="check(true)">{{ file.role === 'php_pool' ? $t('editor.testFpm') : $t('editor.testNginx') }}</BnButton>
          <BnButton variant="primary" :icon="Save" :loading="busy === 'save'" :disabled="!dirty || !!busy" @click="save">{{ $t('editor.save') }}</BnButton>
        </template>
      </template>
    </BnPageHeader>

    <BnSkeleton v-if="loading && !file" :lines="10" />
    <BnErrorState v-else-if="error" :error="error" @retry="run" />
    <div v-else-if="file" class="space-y-4">
      <div class="flex flex-wrap items-center gap-2 text-xs">
        <span class="font-mono text-slate-600 dark:text-slate-400" dir="ltr">{{ file.path }}</span>
        <BnBadge :tone="ownershipTone(file.ownership)">{{ $t('discovery.ownership.' + file.ownership) }}</BnBadge>
        <BnBadge tone="neutral">{{ $t('discovery.roles.' + file.role) }}</BnBadge>
        <BnBadge v-if="dirty" tone="warning">{{ $t('editor.unsaved') }}</BnBadge>
      </div>

      <p v-if="readOnly" class="flex items-start gap-2 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm text-slate-700 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300">
        <Lock class="mt-0.5 h-4 w-4 shrink-0" />{{ file.edit_blocked }}
      </p>
      <p v-else-if="outsideManaged" class="flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200" role="note">
        <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />{{ $t('editor.outsideWarning') }}
      </p>

      <BnCodeEditor ref="editorRef" v-model="text" :language="language" :read-only="readOnly" :markers="problems" :aria-label="file.path" @save="save" />

      <ul v-if="problems.length" class="space-y-1 rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-200" role="alert">
        <li v-for="(p, i) in problems" :key="i">
          <button type="button" class="text-start font-mono hover:underline" dir="ltr" @click="editorRef?.revealLine(p.line)">{{ $t('editor.line', { n: p.line }) }}: {{ p.message }}</button>
        </li>
      </ul>
      <pre v-else-if="testResult" class="whitespace-pre-wrap rounded-xl p-3 font-mono text-xs" dir="ltr"
        :class="testResult.ok ? 'bg-emerald-50 text-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200' : 'bg-red-50 text-red-800 dark:bg-red-950/40 dark:text-red-200'">{{ testResult.output }}</pre>
      <div v-if="polling && operation" class="text-sm text-slate-600 dark:text-slate-400" role="status">{{ operation.log[operation.log.length - 1]?.message ?? $t('common.running') }}</div>

      <BnInput v-if="!readOnly && dirty" v-model="summary" :label="$t('editor.summary')" :placeholder="$t('editor.summaryPlaceholder')" class="max-w-xl" />
    </div>

    <BnModal v-model:open="historyOpen" :title="$t('editor.history')" size="xl">
      <p v-if="versions && !versions.length" class="text-sm text-slate-500">{{ $t('editor.noHistory') }}</p>
      <BnSkeleton v-else-if="!versions" :lines="4" />
      <div v-else class="grid gap-4 lg:grid-cols-[16rem_1fr]">
        <ul class="max-h-[60vh] space-y-1 overflow-auto">
          <li v-for="v in versions" :key="v.id">
            <button type="button" class="w-full rounded-lg px-3 py-2 text-start text-sm hover:bg-slate-100 dark:hover:bg-slate-800" :class="picked?.id === v.id ? 'bg-slate-100 dark:bg-slate-800' : ''" @click="pick(v)">
              <div class="truncate font-medium">{{ v.summary }}</div>
              <div class="text-xs text-slate-500">{{ new Date(v.at).toLocaleString() }}<span v-if="v.user"> · {{ v.user }}</span> · <span class="text-emerald-700 dark:text-emerald-400">+{{ v.stats.added }}</span> <span class="text-red-600">−{{ v.stats.removed }}</span></div>
              <BnBadge v-if="v.current" tone="success" class="mt-1">{{ $t('editor.current') }}</BnBadge>
            </button>
          </li>
        </ul>
        <div>
          <p v-if="!picked" class="text-sm text-slate-500">{{ $t('editor.pickVersion') }}</p>
          <template v-else>
            <p class="mb-2 text-xs text-slate-500">{{ $t('editor.diffExplain') }}</p>
            <DiffView :hunks="picked.hunks" :old-label="$t('editor.now')" :new-label="$t('editor.thatVersion')" />
          </template>
        </div>
      </div>
      <template #footer>
        <BnButton variant="ghost" @click="historyOpen = false">{{ $t('common.close') }}</BnButton>
        <BnButton v-if="!readOnly" variant="primary" :loading="busy === 'restore'" :disabled="!picked || !picked.hunks.length || !!busy" @click="restore">{{ $t('editor.restore') }}</BnButton>
      </template>
    </BnModal>
  </div>
</template>
