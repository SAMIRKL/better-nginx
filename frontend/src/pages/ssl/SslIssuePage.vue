<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { CheckCircle2, XCircle, ShieldPlus, Search } from 'lucide-vue-next'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnCard from '@/components/ui/BnCard.vue'
import BnInput from '@/components/ui/BnInput.vue'
import BnTextarea from '@/components/ui/BnTextarea.vue'
import BnSelect from '@/components/ui/BnSelect.vue'
import BnToggle from '@/components/ui/BnToggle.vue'
import BnCheckbox from '@/components/ui/BnCheckbox.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import { api, ApiError } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { useOperation } from '@/composables/useOperation'
import { useToastStore } from '@/stores/toast'
import type { Certificate, DomainCheck, SslOptions } from '@/types/ssl'

const route = useRoute()
const router = useRouter()
const { t } = useI18n()
const toast = useToastStore()
const { data: options, loading, error, run } = useAsync(() => api.get<SslOptions>('/ssl/options'))
const { operation, polling, track } = useOperation()

const form = reactive({
  domainsText: '',
  challenge: 'http-01' as 'http-01' | 'dns-01',
  dns_provider_id: null as number | null,
  directory: '',
  email: '',
  key_type: 'ecdsa',
  auto_renew: true,
  website_ids: [] as number[],
  https_redirect: true,
})
const errors = ref<Record<string, string>>({})
const checks = ref<DomainCheck[] | null>(null)
const checking = ref(false)
const issuing = ref(false)

const domains = computed(() => [...new Set(form.domainsText.split(/[\s,]+/).map((d) => d.trim().toLowerCase()).filter(Boolean))])
const hasWildcard = computed(() => domains.value.some((d) => d.startsWith('*.')))
const allReachable = computed(() => !!checks.value?.length && checks.value.every((c) => c.http_reached))
// http-01 only goes to the CA after a clean precheck of exactly these names
const checkedFor = ref('')
const precheckFresh = computed(() => checkedFor.value === domains.value.join(','))
const canIssue = computed(() => domains.value.length > 0 && (form.challenge === 'dns-01' ? !!form.dns_provider_id : precheckFresh.value && allReachable.value))

watch(options, (o) => {
  if (!o) return
  form.directory = o.default_directory
  form.email = o.email ?? ''
  form.key_type = o.key_types[0] ?? 'ecdsa'
  const pre = Number(route.query.website)
  if (pre) toggleWebsite(pre, true)
})
watch(hasWildcard, (w) => {
  if (w) form.challenge = 'dns-01'
})

const directoryOptions = computed(() => (options.value?.directories ?? []).map((d) => ({ value: d.key, label: t('ssl.directories.' + d.key) })))
const challengeOptions = computed(() => [
  { value: 'http-01', label: t('ssl.http01'), disabled: hasWildcard.value },
  { value: 'dns-01', label: t('ssl.dns01'), disabled: !options.value?.dns_providers.length },
])
const providerOptions = computed(() => (options.value?.dns_providers ?? []).map((p) => ({ value: p.id, label: p.name })))
const keyTypeOptions = computed(() => (options.value?.key_types ?? []).map((k) => ({ value: k, label: t('ssl.keyTypes.' + k) })))

function toggleWebsite(id: number, on: boolean) {
  const site = options.value?.websites.find((w) => w.id === id)
  if (!site) return
  if (on) {
    if (!form.website_ids.includes(id)) form.website_ids.push(id)
    // the certificate has to cover every name the site answers for
    const missing = site.domains.filter((d) => !domains.value.includes(d))
    if (missing.length) form.domainsText = [...domains.value, ...missing].join('\n')
  } else {
    form.website_ids = form.website_ids.filter((x) => x !== id)
  }
}

async function precheck() {
  checking.value = true
  errors.value = {}
  try {
    checks.value = await api.post<DomainCheck[]>('/ssl/precheck', { domains: domains.value })
    checkedFor.value = domains.value.join(',')
  } catch (e) {
    const err = e as ApiError
    errors.value = err.status === 400 ? err.fieldErrors : { domains: err.message }
  } finally {
    checking.value = false
  }
}

async function issue() {
  issuing.value = true
  errors.value = {}
  try {
    const res = await api.post<{ certificate: Certificate; operation_id: string }>('/ssl/issue', {
      domains: domains.value,
      challenge: form.challenge,
      dns_provider_id: form.challenge === 'dns-01' ? form.dns_provider_id : undefined,
      directory: form.directory,
      email: form.email || undefined,
      key_type: form.key_type,
      auto_renew: form.auto_renew,
      website_ids: form.website_ids,
      https_redirect: form.website_ids.length ? form.https_redirect : false,
    })
    const op = await track(res.operation_id)
    if (op.status === 'succeeded') toast.success(t('ssl.issued', { name: domains.value[0] }))
    else toast.error(t('ssl.issueFailed'), op.error ?? undefined)
    router.push(`/ssl/${res.certificate.id}`)
  } catch (e) {
    const err = e as ApiError
    if (err.status === 400) errors.value = err.fieldErrors
    else toast.error(t('ssl.issueFailed'), err.message)
  } finally {
    issuing.value = false
  }
}

const domainError = computed(() => errors.value.domains ?? Object.entries(errors.value).find(([k]) => k.startsWith('domains.'))?.[1])
</script>

<template>
  <div class="mx-auto max-w-3xl">
    <BnPageHeader :title="$t('ssl.issue')" :subtitle="$t('ssl.issueSubtitle')" :crumbs="[{ label: $t('nav.ssl'), to: '/ssl' }]" />
    <BnSkeleton v-if="loading" :lines="8" />
    <BnErrorState v-else-if="error" :error="error" @retry="run" />
    <div v-else-if="options" class="space-y-6">
      <p v-if="options.ssl === 'unavailable'" class="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200" role="alert">{{ $t('ssl.noSslModule') }}</p>

      <BnCard :title="$t('ssl.steps.domains')">
        <div class="space-y-4">
          <div v-if="options.websites.length">
            <p class="text-sm font-medium text-slate-700 dark:text-slate-300">{{ $t('ssl.forWebsites') }}</p>
            <p class="mb-2 text-xs text-slate-500">{{ $t('ssl.forWebsitesHelp') }}</p>
            <div class="grid gap-2 sm:grid-cols-2">
              <BnCheckbox v-for="w in options.websites" :key="w.id" :model-value="form.website_ids.includes(w.id)" :label="(w.primary_domain ?? w.name) + (w.certificate ? ` · ${w.certificate}` : '')" @update:model-value="(v: boolean) => toggleWebsite(w.id, v)" />
            </div>
          </div>
          <BnTextarea v-model="form.domainsText" :label="$t('ssl.domains')" :help="$t('ssl.domainsHelp')" :error="domainError ?? errors.website_ids" :rows="3" mono placeholder="example.com&#10;www.example.com" />
          <BnToggle v-if="form.website_ids.length" v-model="form.https_redirect" :label="$t('websites.form.httpsRedirect')" :description="$t('ssl.redirectHelp')" />
        </div>
      </BnCard>

      <BnCard :title="$t('ssl.steps.validation')">
        <div class="space-y-4">
          <BnSelect v-model="form.challenge" :label="$t('ssl.challenge')" :options="challengeOptions" :error="errors.challenge" />
          <p class="-mt-2 text-xs text-slate-500">{{ form.challenge === 'http-01' ? $t('ssl.http01Help', { path: options.acme_webroot ?? '' }) : $t('ssl.dns01Help') }}</p>
          <template v-if="form.challenge === 'dns-01'">
            <BnSelect v-if="providerOptions.length" v-model="form.dns_provider_id" :label="$t('ssl.dns.provider')" :options="providerOptions" :placeholder="$t('ssl.dns.pick')" :error="errors.dns_provider_id" />
            <p v-else class="text-sm text-amber-700 dark:text-amber-400">
              {{ $t('ssl.dns.none') }} <RouterLink to="/ssl?tab=dns" class="underline">{{ $t('ssl.dns.add') }}</RouterLink>
            </p>
          </template>
          <template v-else>
            <BnButton :icon="Search" :loading="checking" :disabled="!domains.length || checking" @click="precheck">{{ $t('ssl.precheck') }}</BnButton>
            <ul v-if="checks && precheckFresh" class="divide-y divide-slate-100 rounded-xl border border-slate-200 text-sm dark:divide-slate-800 dark:border-slate-800">
              <li v-for="c in checks" :key="c.domain" class="flex items-start gap-3 px-3 py-2">
                <CheckCircle2 v-if="c.http_reached" class="mt-0.5 h-4 w-4 shrink-0 text-emerald-600" :aria-label="$t('ssl.ready')" />
                <XCircle v-else class="mt-0.5 h-4 w-4 shrink-0 text-red-600" :aria-label="$t('ssl.notReady')" />
                <div class="min-w-0">
                  <div class="font-mono text-xs" dir="ltr">{{ c.domain }} <span v-if="c.addresses.length" class="text-slate-500">→ {{ c.addresses.join(', ') }}</span></div>
                  <div v-if="c.http_error" class="text-xs text-red-600">{{ c.http_error }}</div>
                  <div v-else-if="c.points_here === false" class="text-xs text-amber-700 dark:text-amber-400">{{ $t('ssl.notThisServer') }}</div>
                </div>
              </li>
            </ul>
            <p v-if="checks && precheckFresh && !allReachable" class="text-xs text-slate-600 dark:text-slate-400">{{ $t('ssl.fixFirst') }}</p>
          </template>
        </div>
      </BnCard>

      <BnCard :title="$t('ssl.steps.account')">
        <div class="grid gap-4 sm:grid-cols-2">
          <BnSelect v-model="form.directory" :label="$t('ssl.ca')" :options="directoryOptions" :error="errors.directory" />
          <BnInput v-model="form.email" type="email" :label="$t('ssl.email')" :help="$t('ssl.emailHelp')" :error="errors.email" ltr />
          <BnSelect v-model="form.key_type" :label="$t('ssl.keyType')" :options="keyTypeOptions" :error="errors.key_type" />
          <div class="pt-6"><BnToggle v-model="form.auto_renew" :label="$t('ssl.autoRenew')" :description="$t('ssl.autoRenewDays', { n: options.renew_days })" /></div>
        </div>
      </BnCard>

      <div v-if="polling && operation" class="rounded-xl border border-sky-200 bg-sky-50 p-3 text-sm text-sky-900 dark:border-sky-900 dark:bg-sky-950 dark:text-sky-200" role="status">
        {{ operation.log[operation.log.length - 1]?.message ?? $t('ssl.issuing') }}
      </div>
      <div class="flex items-center justify-end gap-3">
        <span v-if="!canIssue && form.challenge === 'http-01' && domains.length" class="text-xs text-slate-500">{{ $t('ssl.precheckFirst') }}</span>
        <BnButton variant="primary" :icon="ShieldPlus" :loading="issuing" :disabled="!canIssue || issuing || options.ssl === 'unavailable'" @click="issue">{{ $t('ssl.issueNow') }}</BnButton>
      </div>
    </div>
  </div>
</template>
