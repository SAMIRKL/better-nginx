<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Check, AlertTriangle, ArrowLeft, ArrowRight, Globe, Code2, Server, FileCode2 } from 'lucide-vue-next'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnCard from '@/components/ui/BnCard.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnCode from '@/components/ui/BnCode.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import WebsiteForm from '@/components/websites/WebsiteForm.vue'
import { api, ApiError } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { useOperation } from '@/composables/useOperation'
import { useToastStore } from '@/stores/toast'
import { useSystemStore } from '@/stores/system'
import { useUiStore } from '@/stores/ui'
import type { WebsiteActionResult, WebsiteInput, WebsiteOptions, WebsitePreview, WebsiteTemplate } from '@/types/website'

const { t } = useI18n()
const router = useRouter()
const route = useRoute()
const toast = useToastStore()
const system = useSystemStore()
const uiStore = useUiStore()
const { operation, polling, track } = useOperation()

const templates = useAsync(() => api.get<WebsiteTemplate[]>('/websites/templates'))
const options = useAsync(() => api.get<WebsiteOptions>('/websites/options'))

const steps = ['template', 'domains', 'details', 'options', 'review'] as const
type Step = (typeof steps)[number]
const step = ref<Step>('template')
const stepIndex = computed(() => steps.indexOf(step.value))

const form = reactive<WebsiteInput>({
  name: '', template: '', domains: [], document_root: null, php_pool_id: null, proxy_target: null, upstream_id: null,
  certificate_id: null, https_redirect: false, http2: true, ipv6: false, websocket: null, client_max_body_size: null,
  custom_directives: null, custom_config: null,
  proxy_connect_timeout: null, proxy_read_timeout: null, proxy_send_timeout: null, proxy_buffering: null,
  proxy_cache: false, proxy_cache_valid: null, proxy_headers: [], routes: [],
})
const errors = ref<Record<string, string>>({})
const creating = ref(false)

const template = computed(() => templates.data.value?.find((x) => x.name === form.template) ?? null)
const agentDown = computed(() => system.health !== null && !system.health.agent.available)
const blocked = computed(() => ['manual', 'unknown'].includes(options.data.value?.integration.status ?? ''))

const icons: Record<string, unknown> = { php: Code2, proxy: Server, static: Globe, custom: FileCode2 }
const choices = computed(() => {
  const list = (templates.data.value ?? []).map((x) => ({ ...x }))
  // a raw server block is an expert thing, only offered in advanced mode
  if (uiStore.isAdvanced) {
    list.push({ name: 'custom', version: 0, type: 'custom', label: t('websites.custom.label'), description: t('websites.custom.description'), fields: [], websocket: false })
  }
  return list
})

function pickTemplate(name: string) {
  form.template = name
  step.value = 'domains'
}

// "Create reverse proxy" lands here with ?template=proxy
watch(
  () => templates.data.value,
  (list) => {
    const wanted = String(route.query.template ?? '')
    if (list?.some((x) => x.name === wanted) && !form.template) pickTemplate(wanted)
  },
)

// first domain fills in the obvious defaults, the admin can still change them
watch(
  () => form.domains[0],
  (d, old) => {
    if (!d) return
    const root = options.data.value?.web_root ?? '/var/www'
    if (!form.name || form.name === old) form.name = d
    const suffix = form.template === 'laravel' ? '/public' : ''
    if (!form.document_root || (old && form.document_root.startsWith(`${root}/${old}`))) form.document_root = `${root}/${d}${suffix}`
    if (!form.php_pool_id) form.php_pool_id = options.data.value?.php[0]?.pools.find((p) => p.name === 'www')?.id ?? options.data.value?.php[0]?.pools[0]?.id ?? null
  },
)

// live domain conflict check
const conflicts = ref<WebsitePreview['conflicts']>([])
let conflictTimer: ReturnType<typeof setTimeout> | null = null
watch(
  () => form.domains.join(','),
  () => {
    if (conflictTimer) clearTimeout(conflictTimer)
    if (!form.domains.length) {
      conflicts.value = []
      return
    }
    conflictTimer = setTimeout(async () => {
      conflicts.value = await api.post<WebsitePreview['conflicts']>('/websites/conflicts', { domains: form.domains }).catch(() => [])
    }, 300)
  },
)
const blockingConflicts = computed(() => conflicts.value.filter((c) => c.blocking))

const preview = ref<WebsitePreview | null>(null)
const previewError = ref<ApiError | null>(null)
const previewing = ref(false)

function payload() {
  return { ...form, websocket: form.websocket ?? undefined }
}

const fieldStep: Record<string, Step> = {
  template: 'template', domains: 'domains', name: 'details', document_root: 'details', php_pool_id: 'details',
  proxy_target: 'details', upstream_id: 'details', custom_config: 'details', certificate_id: 'options',
  https_redirect: 'options', client_max_body_size: 'options', custom_directives: 'options',
  proxy_connect_timeout: 'options', proxy_read_timeout: 'options', proxy_send_timeout: 'options', proxy_buffering: 'options',
  proxy_cache: 'options', proxy_cache_valid: 'options', proxy_headers: 'options', routes: 'options',
}

function showErrors(e: ApiError) {
  errors.value = e.fieldErrors
  const first = Object.keys(errors.value)[0]
  if (first) step.value = fieldStep[first.split('.')[0]!] ?? step.value
}

async function loadPreview() {
  previewing.value = true
  previewError.value = null
  preview.value = null
  try {
    preview.value = await api.post<WebsitePreview>('/websites/preview', payload())
    errors.value = {}
  } catch (e) {
    const err = e as ApiError
    if (err.status === 400) showErrors(err)
    else previewError.value = err
  } finally {
    previewing.value = false
  }
}

function next() {
  if (step.value === 'domains' && !form.domains.length) {
    errors.value = { domains: t('websites.form.domainsRequired') }
    return
  }
  errors.value = {}
  step.value = steps[stepIndex.value + 1]!
  if (step.value === 'review') loadPreview()
}

function back() {
  step.value = steps[Math.max(0, stepIndex.value - 1)]!
}

async function create() {
  creating.value = true
  try {
    const res = await api.post<WebsiteActionResult>('/websites', payload())
    if (res.operation_id) {
      const op = await track(res.operation_id)
      if (op.status === 'succeeded') toast.success(t('websites.created', { name: form.domains[0] }))
      else toast.error(t('websites.createFailed'), op.error ?? undefined)
    }
    // the detail page shows exactly what happened, including a failed deploy
    if (res.website) router.push(`/websites/${res.website.id}`)
  } catch (e) {
    const err = e as ApiError
    if (err.status === 400) showErrors(err)
    else toast.error(t('websites.createFailed'), err.message)
  } finally {
    creating.value = false
  }
}
</script>

<template>
  <div class="mx-auto max-w-3xl">
    <BnPageHeader :title="$t('websites.create')" :subtitle="$t('websites.createSubtitle')" :crumbs="[{ label: $t('nav.websites'), to: '/websites' }]" />

    <BnSkeleton v-if="templates.loading.value || options.loading.value" :lines="6" />
    <BnErrorState v-else-if="templates.error.value || options.error.value" :error="(templates.error.value ?? options.error.value)!" @retry="() => { templates.run(); options.run() }" />

    <template v-else>
      <div v-if="blocked" class="mb-6 flex items-start gap-3 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
        <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
        <div>
          <p class="font-medium">{{ $t('websites.integrationBlocked') }}</p>
          <p class="mt-1">{{ options.data.value?.integration.reason }}</p>
          <pre v-if="options.data.value?.integration.suggested_line" class="mt-2 rounded-lg bg-white/70 p-2 font-mono text-xs dark:bg-slate-950" dir="ltr">{{ options.data.value?.integration.suggested_line }}</pre>
        </div>
      </div>

      <!-- steps -->
      <ol class="mb-6 flex flex-wrap gap-x-6 gap-y-2 text-sm" :aria-label="$t('websites.steps.label')">
        <li v-for="(s, i) in steps" :key="s" class="flex items-center gap-2" :aria-current="s === step ? 'step' : undefined">
          <span
            class="flex h-6 w-6 items-center justify-center rounded-full text-xs font-medium"
            :class="i < stepIndex ? 'bg-slate-900 text-white dark:bg-slate-100 dark:text-slate-900' : i === stepIndex ? 'border border-slate-900 text-slate-900 dark:border-slate-100 dark:text-slate-100' : 'border border-slate-300 text-slate-400 dark:border-slate-700'"
          >
            <Check v-if="i < stepIndex" class="h-3.5 w-3.5" />
            <template v-else>{{ i + 1 }}</template>
          </span>
          <span :class="i === stepIndex ? 'font-medium text-slate-900 dark:text-slate-100' : 'text-slate-500'">{{ $t('websites.steps.' + s) }}</span>
        </li>
      </ol>

      <!-- 1. template -->
      <div v-if="step === 'template'" class="grid gap-3 sm:grid-cols-2">
        <button
          v-for="c in choices"
          :key="c.name"
          type="button"
          class="flex items-start gap-3 rounded-2xl border bg-white p-4 text-start transition hover:border-slate-900 focus-visible:border-slate-900 focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-slate-900 dark:bg-slate-900 dark:hover:border-slate-100"
          :class="form.template === c.name ? 'border-slate-900 dark:border-slate-100' : 'border-slate-200 dark:border-slate-800'"
          :disabled="blocked"
          @click="pickTemplate(c.name)"
        >
          <component :is="icons[c.type] ?? Globe" class="mt-0.5 h-5 w-5 shrink-0 text-slate-500" />
          <span>
            <span class="block font-medium text-slate-900 dark:text-slate-100">{{ $te('websites.templates.' + c.name) ? $t('websites.templates.' + c.name) : c.label }}</span>
            <span class="mt-0.5 block text-xs text-slate-500">{{ $te('websites.templateDescriptions.' + c.name) ? $t('websites.templateDescriptions.' + c.name) : c.description }}</span>
          </span>
        </button>
      </div>

      <BnCard v-else>
        <!-- 2. domains -->
        <div v-if="step === 'domains'" class="space-y-4">
          <WebsiteForm v-model="form" :template="template" :options="options.data.value" :errors="errors" show-domains section="details" class="[&>*:not(:nth-child(2))]:hidden" />
          <ul v-if="conflicts.length" class="space-y-1 text-xs">
            <li v-for="c in conflicts" :key="c.domain" :class="c.blocking ? 'text-red-600' : 'text-amber-700 dark:text-amber-400'">
              {{ c.blocking ? $t('websites.conflictBlocking', { domain: c.domain, where: c.website ?? c.file }) : $t('websites.conflictUnloaded', { domain: c.domain, where: c.file }) }}
            </li>
          </ul>
        </div>

        <!-- 3. details / 4. options -->
        <WebsiteForm v-else-if="step === 'details'" v-model="form" :template="template" :options="options.data.value" :errors="errors" section="details" />
        <WebsiteForm v-else-if="step === 'options'" v-model="form" :template="template" :options="options.data.value" :errors="errors" section="options" />

        <!-- 5. review -->
        <div v-else-if="step === 'review'" class="space-y-4">
          <BnSkeleton v-if="previewing" :lines="8" />
          <BnErrorState v-else-if="previewError" :error="previewError" @retry="loadPreview" />
          <template v-else-if="preview">
            <dl class="grid gap-3 text-sm sm:grid-cols-2">
              <div><dt class="text-xs text-slate-500">{{ $t('websites.form.domains') }}</dt><dd dir="ltr">{{ form.domains.join(', ') }}</dd></div>
              <div><dt class="text-xs text-slate-500">{{ $t('websites.template') }}</dt><dd>{{ $t('websites.templates.' + (form.template || 'custom')) }}</dd></div>
              <div><dt class="text-xs text-slate-500">{{ $t('websites.configFile') }}</dt><dd class="font-mono text-xs" dir="ltr">{{ preview.path }}</dd></div>
              <div><dt class="text-xs text-slate-500">HTTPS</dt><dd>{{ form.certificate_id ? (form.https_redirect ? $t('websites.httpsRedirected') : $t('websites.httpsBoth')) : $t('websites.httpOnly') }}</dd></div>
            </dl>
            <p class="text-xs text-slate-500">{{ $t('websites.reviewExplain') }}</p>
            <BnCode :code="preview.content" max-height="420px" />
            <ul v-if="preview.conflicts.length" class="space-y-1 text-xs">
              <li v-for="c in preview.conflicts" :key="c.domain" :class="c.blocking ? 'text-red-600' : 'text-amber-700 dark:text-amber-400'">
                {{ c.blocking ? $t('websites.conflictBlocking', { domain: c.domain, where: c.website ?? c.file }) : $t('websites.conflictUnloaded', { domain: c.domain, where: c.file }) }}
              </li>
            </ul>
          </template>
          <div v-if="polling && operation" class="text-sm text-slate-600 dark:text-slate-400">
            {{ operation.log[operation.log.length - 1]?.message ?? $t('common.running') }}
          </div>
        </div>

        <div class="mt-6 flex items-center justify-between gap-3 border-t border-slate-100 pt-4 dark:border-slate-800">
          <BnButton variant="ghost" :icon="ArrowLeft" :disabled="creating" @click="back">{{ $t('common.back') }}</BnButton>
          <BnButton v-if="step !== 'review'" variant="primary" :icon="ArrowRight" :disabled="step === 'domains' && blockingConflicts.length > 0" @click="next">{{ $t('common.next') }}</BnButton>
          <BnButton
            v-else
            variant="primary"
            :icon="Check"
            :loading="creating"
            :disabled="creating || !preview || agentDown || blocked || preview.conflicts.some((c) => c.blocking)"
            @click="create"
          >
            {{ creating ? $t('websites.creating') : $t('websites.createAndDeploy') }}
          </BnButton>
        </div>
      </BnCard>
      <p v-if="step !== 'template'" class="mt-3 text-xs text-slate-500">
        <BnBadge>{{ $t('websites.templates.' + (form.template || 'custom')) }}</BnBadge>
        <button type="button" class="ms-2 underline hover:text-slate-900 dark:hover:text-slate-100" @click="step = 'template'">{{ $t('websites.changeTemplate') }}</button>
      </p>
    </template>
  </div>
</template>
