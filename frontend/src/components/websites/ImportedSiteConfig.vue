<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Eye, FileText, Info, Save, FlaskConical, RotateCcw } from 'lucide-vue-next'
import BnCard from '@/components/ui/BnCard.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnInput from '@/components/ui/BnInput.vue'
import BnSelect from '@/components/ui/BnSelect.vue'
import BnCheckbox from '@/components/ui/BnCheckbox.vue'
import BnModal from '@/components/ui/BnModal.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import BnCodeEditor from '@/components/config/BnCodeEditor.vue'
import DiffView from '@/components/config/DiffView.vue'
import { api, ApiError } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { useOperation } from '@/composables/useOperation'
import { useToastStore } from '@/stores/toast'
import type { ImportedConfig, ImportedConfigPreview, WebsiteActionResult, WebsiteOptions } from '@/types/website'

/**
 * Configuration tab of an imported website. Only this site's server block(s) in
 * its file are changed; the rest of the file (other sites, maps, comments) is
 * shown for context and never rewritten.
 */
const props = defineProps<{ websiteId: number; certificates: WebsiteOptions['certificates'] }>()
const emit = defineEmits<{ saved: [] }>()

const { t } = useI18n()
const toast = useToastStore()
const { operation, polling, track } = useOperation()
const config = useAsync(() => api.get<ImportedConfig>(`/websites/${props.websiteId}/config`))

// quick settings, as strings so an emptied field is easy to spot
type LocationForm = { line: number; proxy_pass: string; proxy_read_timeout: string; proxy_connect_timeout: string; proxy_send_timeout: string }
const bodySize = ref('')
const certificateId = ref<number | null>(null)
const locations = ref<LocationForm[]>([])
const texts = ref<Record<number, string>>({})

function reset() {
  const c = config.data.value
  if (!c) return
  bodySize.value = c.settings.client_max_body_size ?? ''
  certificateId.value = c.settings.certificate.certificate_id
  locations.value = c.settings.locations.filter((l) => l.proxy_pass).map((l) => ({
    line: l.line,
    proxy_pass: l.proxy_pass ?? '',
    proxy_read_timeout: l.proxy_read_timeout ?? '',
    proxy_connect_timeout: l.proxy_connect_timeout ?? '',
    proxy_send_timeout: l.proxy_send_timeout ?? '',
  }))
  texts.value = Object.fromEntries(c.blocks.map((b) => [b.line, b.text]))
}
watch(() => config.data.value, reset, { immediate: true })

const certOptions = computed(() => [
  ...(certificateId.value === null ? [{ value: null as number | null, label: config.data.value?.settings.certificate.path ?? t('websites.edit.noCertificate') }] : []),
  ...props.certificates.filter((c) => c.status === 'valid').map((c) => ({ value: c.id as number | null, label: `${c.name} (${c.domains.join(', ')})` })),
])

const TIMEOUTS = ['proxy_read_timeout', 'proxy_connect_timeout', 'proxy_send_timeout'] as const

/** Only what changed goes to the server; an untouched field is no edit at all. */
const settingsChanges = computed(() => {
  const c = config.data.value
  if (!c) return null
  const out: Record<string, unknown> = {}
  if (bodySize.value.trim() && bodySize.value.trim() !== (c.settings.client_max_body_size ?? '')) out.client_max_body_size = bodySize.value.trim()
  if (certificateId.value !== null && certificateId.value !== c.settings.certificate.certificate_id) out.certificate_id = certificateId.value
  const locs = locations.value.flatMap((f) => {
    const orig = c.settings.locations.find((l) => l.line === f.line)!
    const diff: Record<string, unknown> = {}
    if (f.proxy_pass.trim() && f.proxy_pass.trim() !== orig.proxy_pass) diff.proxy_pass = f.proxy_pass.trim()
    for (const k of TIMEOUTS) {
      if (f[k].trim() && f[k].trim() !== (orig[k] ?? '')) diff[k] = f[k].trim()
    }
    return Object.keys(diff).length ? [{ line: f.line, ...diff }] : []
  })
  if (locs.length) out.locations = locs
  return Object.keys(out).length ? out : null
})

const blockChanges = computed(() => {
  const c = config.data.value
  if (!c) return []
  return c.blocks.filter((b) => (texts.value[b.line] ?? b.text) !== b.text).map((b) => ({ line: b.line, text: texts.value[b.line] }))
})

function locationOf(line: number) {
  return config.data.value?.settings.locations.find((l) => l.line === line)
}

// review: diff, optional nginx -t, then save
const reviewOpen = ref(false)
const reviewMode = ref<'settings' | 'blocks'>('settings')
const preview = ref<ImportedConfigPreview | null>(null)
const adopt = ref(false)
const testResult = ref<{ ok: boolean; output: string } | null>(null)
const busy = ref<string | null>(null)
const error = ref<string | null>(null)

function body() {
  const c = config.data.value!
  return reviewMode.value === 'settings'
    ? { base_sha256: c.sha256, mode: 'settings', settings: settingsChanges.value, adopt: adopt.value }
    : { base_sha256: c.sha256, mode: 'blocks', blocks: blockChanges.value, adopt: adopt.value }
}

async function review(mode: 'settings' | 'blocks') {
  reviewMode.value = mode
  preview.value = null
  testResult.value = null
  error.value = null
  adopt.value = false
  busy.value = 'preview'
  try {
    preview.value = await api.post<ImportedConfigPreview>(`/websites/${props.websiteId}/config/preview`, body())
    reviewOpen.value = true
  } catch (e) {
    toast.error(t('websites.edit.cannotApply'), (e as ApiError).message)
  } finally {
    busy.value = null
  }
}

async function runTest() {
  busy.value = 'test'
  error.value = null
  try {
    testResult.value = await api.post<{ ok: boolean; output: string }>(`/websites/${props.websiteId}/config/test`, body())
  } catch (e) {
    error.value = (e as ApiError).message
  } finally {
    busy.value = null
  }
}

async function save() {
  busy.value = 'save'
  error.value = null
  try {
    const res = await api.put<WebsiteActionResult>(`/websites/${props.websiteId}/config`, body())
    reviewOpen.value = false
    if (res.operation_id) {
      const op = await track(res.operation_id)
      if (op.status === 'succeeded') toast.success(t('websites.edit.saved'))
      else toast.error(t('websites.actionFailed'), op.error ?? undefined)
    }
  } catch (e) {
    error.value = (e as ApiError).message
    return
  } finally {
    busy.value = null
  }
  await config.run()
  emit('saved')
}

const needsAdopt = computed(() => config.data.value?.adopt_required ?? false)
const kindTone = (k: string): 'success' | 'neutral' | 'info' => (k === 'https' ? 'success' : k === 'redirect' ? 'neutral' : 'info')
</script>

<template>
  <div>
    <BnSkeleton v-if="config.loading.value && !config.data.value" class="h-64" />
    <BnErrorState v-else-if="config.error.value" :error="config.error.value" @retry="config.run()" />

    <div v-else-if="config.data.value" class="grid gap-4">
      <div v-if="polling && operation" class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-2 text-sm text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-400" role="status">
        {{ operation.log[operation.log.length - 1]?.message ?? $t('common.running') }}
      </div>

      <!-- where it lives and what else shares the file -->
      <div class="flex items-start gap-3 rounded-2xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-700 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300">
        <Info class="mt-0.5 h-4 w-4 shrink-0 text-slate-500" />
        <div class="min-w-0">
          <p>
            {{ $t('websites.edit.intro') }}
            <span class="font-mono text-xs" dir="ltr">{{ config.data.value.path }}</span>
          </p>
          <div v-if="config.data.value.others.length" class="mt-2 text-xs text-slate-500">
            {{ $t('websites.edit.alsoInFile') }}
            <!-- one item per row, labels isolated: mixed with Persian they reorder otherwise -->
            <ul class="mt-1 space-y-0.5">
              <li v-for="o in config.data.value.others" :key="o.line">
                <bdi class="font-mono" dir="ltr">{{ o.label }}</bdi> ({{ $t('websites.edit.line', { line: o.line }) }})
              </li>
            </ul>
          </div>
          <p v-if="needsAdopt" class="mt-2 text-xs text-slate-500">{{ $t('websites.edit.adoptNote') }}</p>
        </div>
      </div>

      <!-- quick settings -->
      <BnCard :title="$t('websites.edit.quickTitle')">
        <p class="mb-4 text-sm text-slate-500">{{ $t('websites.edit.quickHelp') }}</p>
        <div class="grid gap-4 sm:grid-cols-2">
          <BnInput v-model="bodySize" :label="$t('websites.edit.bodySize')" mono :placeholder="$t('websites.edit.notSet')" :help="$t('websites.edit.bodySizeHelp')" />
          <BnSelect v-if="config.data.value.settings.ssl" v-model="certificateId" :label="$t('websites.edit.certificate')" :options="certOptions"
            :help="config.data.value.settings.certificate.certificate_id === null ? $t('websites.edit.certificateOutside') : undefined" />
        </div>

        <div v-if="config.data.value.settings.locations.length" class="mt-6">
          <h3 class="text-sm font-medium text-slate-900 dark:text-slate-100">{{ $t('websites.edit.locations') }}</h3>
          <div class="mt-2 divide-y divide-slate-200 rounded-xl border border-slate-200 dark:divide-slate-800 dark:border-slate-800">
            <div v-for="l in config.data.value.settings.locations" :key="l.line" class="p-3">
              <p class="flex flex-wrap items-center gap-2 text-sm">
                <span class="font-mono font-medium text-slate-900 dark:text-slate-100" dir="ltr">location {{ l.match }}</span>
                <span class="text-xs text-slate-500">{{ $t('websites.edit.line', { line: l.line }) }}</span>
              </p>
              <template v-for="f in locations.filter((x) => x.line === l.line)" :key="f.line">
                <div class="mt-2 grid gap-3 sm:grid-cols-4">
                  <BnInput v-model="f.proxy_pass" :label="$t('websites.edit.proxyPass')" mono class="sm:col-span-4 lg:col-span-1" />
                  <BnInput v-model="f.proxy_read_timeout" :label="$t('websites.edit.readTimeout')" mono :placeholder="$t('websites.edit.notSet')" />
                  <BnInput v-model="f.proxy_connect_timeout" :label="$t('websites.edit.connectTimeout')" mono :placeholder="$t('websites.edit.notSet')" />
                  <BnInput v-model="f.proxy_send_timeout" :label="$t('websites.edit.sendTimeout')" mono :placeholder="$t('websites.edit.notSet')" />
                </div>
              </template>
              <p v-if="!locationOf(l.line)?.proxy_pass" class="mt-1 font-mono text-xs text-slate-500" dir="ltr">{{ l.summary ?? $t('websites.edit.editBelow') }}</p>
            </div>
          </div>
        </div>

        <div class="mt-4 flex flex-wrap gap-2">
          <BnButton variant="primary" :icon="Eye" :disabled="!settingsChanges || !!busy" :loading="busy === 'preview' && reviewMode === 'settings'" @click="review('settings')">{{ $t('websites.edit.review') }}</BnButton>
          <BnButton variant="ghost" :icon="RotateCcw" :disabled="!settingsChanges || !!busy" @click="reset">{{ $t('websites.edit.discard') }}</BnButton>
        </div>
      </BnCard>

      <!-- the blocks themselves -->
      <BnCard :title="$t('websites.edit.blocksTitle')">
        <p class="mb-4 text-sm text-slate-500">{{ $t('websites.edit.blocksHelp') }}</p>
        <div v-for="b in config.data.value.blocks" :key="b.line" class="mb-4">
          <p class="mb-2 flex flex-wrap items-center gap-2 text-sm">
            <FileText class="h-4 w-4 text-slate-400" />
            <BnBadge :tone="kindTone(b.kind)">{{ $t('websites.edit.kind.' + b.kind) }}</BnBadge>
            <span class="font-mono text-xs" dir="ltr">{{ b.server_names.join(' ') }}</span>
            <span class="text-xs text-slate-500">{{ $t('websites.edit.lines', { from: b.line, to: b.end_line }) }}</span>
          </p>
          <BnCodeEditor v-model="texts[b.line]" :height="b.kind === 'redirect' ? '10rem' : '28rem'" :aria-label="$t('websites.edit.blockAria', { names: b.server_names.join(' ') })" />
        </div>
        <div class="flex flex-wrap gap-2">
          <BnButton variant="primary" :icon="Eye" :disabled="!blockChanges.length || !!busy" :loading="busy === 'preview' && reviewMode === 'blocks'" @click="review('blocks')">{{ $t('websites.edit.review') }}</BnButton>
          <BnButton variant="ghost" :icon="RotateCcw" :disabled="!blockChanges.length || !!busy" @click="reset">{{ $t('websites.edit.discard') }}</BnButton>
        </div>
      </BnCard>
    </div>

    <BnModal v-model:open="reviewOpen" :title="$t('websites.edit.reviewTitle')" size="xl">
      <template v-if="preview">
        <p class="mb-3 text-sm text-slate-600 dark:text-slate-400">
          <span class="font-mono text-xs" dir="ltr">{{ preview.path }}</span>
          · <span class="text-emerald-700 dark:text-emerald-400">+{{ preview.stats.added }}</span>
          <span class="text-red-700 dark:text-red-400"> −{{ preview.stats.removed }}</span>
        </p>
        <DiffView :hunks="preview.hunks" />
        <div v-if="needsAdopt" class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-3 dark:border-amber-900 dark:bg-amber-950/40">
          <BnCheckbox v-model="adopt" :label="$t('websites.edit.adoptConfirm')" />
        </div>
        <div v-if="testResult" class="mt-4 rounded-xl border p-3 text-sm" :class="testResult.ok ? 'border-emerald-200 bg-emerald-50 text-emerald-900 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200' : 'border-red-200 bg-red-50 text-red-900 dark:border-red-900 dark:bg-red-950/40 dark:text-red-200'" role="status">
          <p class="font-medium">{{ testResult.ok ? $t('websites.edit.testOk') : $t('websites.edit.testFailed') }}</p>
          <pre class="mt-1 whitespace-pre-wrap font-mono text-xs" dir="ltr">{{ testResult.output }}</pre>
        </div>
        <p v-if="error" class="mt-4 rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-900 dark:border-red-900 dark:bg-red-950/40 dark:text-red-200" role="alert">{{ error }}</p>
      </template>
      <template #footer>
        <BnButton variant="ghost" @click="reviewOpen = false">{{ $t('common.cancel') }}</BnButton>
        <BnButton :icon="FlaskConical" :disabled="(needsAdopt && !adopt) || !!busy" :loading="busy === 'test'" @click="runTest">{{ $t('websites.edit.test') }}</BnButton>
        <BnButton variant="primary" :icon="Save" :disabled="(needsAdopt && !adopt) || !!busy" :loading="busy === 'save'" @click="save">{{ $t('websites.edit.save') }}</BnButton>
      </template>
    </BnModal>
  </div>
</template>
