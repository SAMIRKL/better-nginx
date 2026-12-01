<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, X, Save, ShieldAlert } from 'lucide-vue-next'
import BnCard from '@/components/ui/BnCard.vue'
import BnInput from '@/components/ui/BnInput.vue'
import BnSelect from '@/components/ui/BnSelect.vue'
import BnToggle from '@/components/ui/BnToggle.vue'
import BnCheckbox from '@/components/ui/BnCheckbox.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnTextarea from '@/components/ui/BnTextarea.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import { api, ApiError } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { useOperation } from '@/composables/useOperation'
import { useToastStore } from '@/stores/toast'
import type { SecuritySettings, WebsiteSecurity } from '@/types/security'

/**
 * Security tab of a website. Everything here becomes nginx directives in the
 * site's file (and zones in the common file), deployed like any other change.
 */
const props = defineProps<{ websiteId: number; disabled?: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const toast = useToastStore()
const { operation, polling, track } = useOperation()

const { data, loading, error, run } = useAsync(() => api.get<WebsiteSecurity>(`/websites/${props.websiteId}/security`))
const form = ref<SecuritySettings | null>(null)
const saved = ref('')
const errors = ref<Record<string, string>>({})
const saving = ref(false)
// path rule ips are edited as one line of text
const ruleIps = ref<string[]>([])

watch(data, (d) => {
  if (!d) return
  form.value = JSON.parse(JSON.stringify(d.settings)) as SecuritySettings
  ruleIps.value = d.settings.path_rules.map((r) => r.ips.join(', '))
  saved.value = JSON.stringify(d.settings)
  errors.value = {}
})

const dirty = computed(() => !!form.value && (JSON.stringify(form.value) !== saved.value || ruleIps.value.join('|') !== (data.value?.settings.path_rules.map((r) => r.ips.join(', ')).join('|') ?? '')))
const can = (c: keyof WebsiteSecurity['capabilities']) => data.value?.capabilities[c] !== 'unavailable'
const err = (k: string) => errors.value[k]
const firstErr = (prefix: string) => Object.entries(errors.value).find(([k]) => k.startsWith(prefix))?.[1]

const actionOptions = computed(() => [{ value: 'allow', label: t('security.allow') }, { value: 'deny', label: t('security.deny') }])
const defaultOptions = computed(() => [{ value: 'allow', label: t('security.defaultAllow') }, { value: 'deny', label: t('security.defaultDeny') }])
const frameOptions = computed(() => [{ value: null, label: t('security.notSent') }, { value: 'SAMEORIGIN', label: 'SAMEORIGIN' }, { value: 'DENY', label: 'DENY' }])
const referrerOptions = computed(() => [{ value: null, label: t('security.notSent') }, ...['strict-origin-when-cross-origin', 'same-origin', 'no-referrer', 'origin', 'strict-origin', 'no-referrer-when-downgrade', 'origin-when-cross-origin', 'unsafe-url'].map((v) => ({ value: v, label: v }))])
const tlsOptions = computed(() => [{ value: 'intermediate', label: t('security.tlsIntermediate') }, { value: 'modern', label: t('security.tlsModern') }])
const pathActionOptions = computed(() => [{ value: 'deny', label: t('security.pathDeny') }, { value: 'allow_ips', label: t('security.pathAllowIps') }])

// nullable text fields: an empty input means "don't send the header"
const textOrNull = (key: 'csp' | 'permissions_policy') => computed({
  get: () => form.value?.headers[key] ?? '',
  set: (v: string) => { if (form.value) form.value.headers[key] = v.trim() === '' ? null : v },
})
const csp = textOrNull('csp')
const permissions = textOrNull('permissions_policy')

function addPathRule() {
  form.value!.path_rules.push({ path: '/admin/', action: 'deny', ips: [] })
  ruleIps.value.push('')
}
function removePathRule(i: number) {
  form.value!.path_rules.splice(i, 1)
  ruleIps.value.splice(i, 1)
}

async function save() {
  if (!form.value) return
  saving.value = true
  errors.value = {}
  const body = JSON.parse(JSON.stringify(form.value)) as SecuritySettings
  body.path_rules = body.path_rules.map((r, i) => ({ ...r, ips: r.action === 'allow_ips' ? (ruleIps.value[i] ?? '').split(/[\s,]+/).filter(Boolean) : [] }))
  try {
    const res = await api.put<{ operation_id: string }>(`/websites/${props.websiteId}/security`, body)
    const op = await track(res.operation_id)
    if (op.status === 'succeeded') toast.success(t('security.saved'))
    else toast.error(t('security.notApplied'), op.error ?? undefined)
    await run()
    emit('changed')
  } catch (e) {
    const ex = e as ApiError
    errors.value = ex.fieldErrors ?? {}
    toast.error(t('security.notApplied'), ex.message)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <BnSkeleton v-if="loading && !data" :lines="8" />
  <BnErrorState v-else-if="error" :error="error" @retry="run" />
  <div v-else-if="data && form" class="space-y-4">
    <p v-if="!data.editable" class="rounded-xl bg-slate-50 p-3 text-sm text-slate-600 dark:bg-slate-800/60 dark:text-slate-300">{{ $t('security.notEditable') }}</p>

    <fieldset :disabled="!data.editable || disabled" class="space-y-4">
      <!-- who may connect -->
      <BnCard :title="$t('security.access')" :subtitle="$t('security.accessHelp')">
        <div class="space-y-3">
          <div v-for="(r, i) in form.ip_rules" :key="i" class="flex items-start gap-2">
            <BnSelect v-model="r.action" :options="actionOptions" :aria-label="$t('security.action')" class="w-28" />
            <BnInput v-model="r.source" :aria-label="$t('security.ipOrRange')" placeholder="203.0.113.0/24" :error="err(`ip_rules.${i}.source`)" mono ltr class="flex-1" />
            <BnButton size="sm" variant="ghost" :icon="X" :aria-label="$t('common.delete')" @click="form.ip_rules.splice(i, 1)" />
          </div>
          <div class="flex flex-wrap items-center justify-between gap-3">
            <BnButton size="sm" variant="ghost" :icon="Plus" :disabled="!can('access')" @click="form.ip_rules.push({ action: 'allow', source: '' })">{{ $t('security.addIpRule') }}</BnButton>
            <BnSelect v-model="form.ip_default" :options="defaultOptions" :aria-label="$t('security.everyoneElse')" class="w-64" />
          </div>
          <p v-if="form.ip_default === 'deny' && !form.ip_rules.some((r) => r.action === 'allow')" class="flex items-start gap-2 text-xs text-amber-700 dark:text-amber-400" role="alert">
            <ShieldAlert class="mt-0.5 h-3.5 w-3.5 shrink-0" />{{ $t('security.lockoutWarning') }}
          </p>
          <p v-if="err('ip_rules')" class="text-xs text-red-600">{{ err('ip_rules') }}</p>
        </div>
      </BnCard>

      <!-- basic auth -->
      <BnCard :title="$t('security.basicAuth')">
        <div class="space-y-3">
          <BnToggle v-model="form.basic_auth.enabled" :label="$t('security.basicAuthOn')" :description="$t('security.basicAuthHelp')" :disabled="!can('auth_basic')" />
          <p v-if="!can('auth_basic')" class="text-xs text-slate-500">{{ $t('security.notInBuild', { module: 'auth_basic' }) }}</p>
          <p v-if="form.basic_auth.enabled && !data.ssl" class="flex items-start gap-2 text-xs text-red-700 dark:text-red-400" role="alert">
            <ShieldAlert class="mt-0.5 h-3.5 w-3.5 shrink-0" />{{ $t('security.authOverHttp') }}
          </p>
          <template v-if="form.basic_auth.enabled">
            <BnInput v-model="form.basic_auth.realm" :label="$t('security.realm')" :error="err('basic_auth.realm')" class="max-w-sm" />
            <div v-for="(u, i) in form.basic_auth.users" :key="i" class="flex items-start gap-2">
              <BnInput v-model="u.username" :aria-label="$t('security.username')" :placeholder="$t('security.username')" :error="err(`basic_auth.users.${i}.username`)" mono ltr class="w-48" />
              <BnInput v-model="u.password" type="password" autocomplete="new-password" :aria-label="$t('security.password')" :placeholder="data.settings.basic_auth.users.some((s) => s.username === u.username) ? $t('security.keepPassword') : $t('security.password')" :error="err(`basic_auth.users.${i}.password`)" ltr class="flex-1" />
              <BnButton size="sm" variant="ghost" :icon="X" :aria-label="$t('common.delete')" @click="form.basic_auth.users.splice(i, 1)" />
            </div>
            <BnButton size="sm" variant="ghost" :icon="Plus" @click="form.basic_auth.users.push({ username: '', password: '' })">{{ $t('security.addUser') }}</BnButton>
            <p class="text-xs text-slate-500" dir="auto">{{ $t('security.authFile', { path: data.auth_file }) }}</p>
          </template>
        </div>
      </BnCard>

      <!-- limits -->
      <BnCard :title="$t('security.limits')">
        <div class="space-y-4">
          <BnToggle v-model="form.rate_limit.enabled" :label="$t('security.rateLimit')" :description="$t('security.rateLimitHelp')" :disabled="!can('limit_req')" />
          <div v-if="form.rate_limit.enabled" class="grid gap-3 sm:grid-cols-3">
            <BnInput v-model="form.rate_limit.rate" :label="$t('security.rate')" placeholder="10r/s" :error="err('rate_limit.rate')" mono ltr />
            <BnInput v-model.number="form.rate_limit.burst" type="number" :label="$t('security.burst')" :error="err('rate_limit.burst')" ltr />
            <div class="pt-7"><BnCheckbox v-model="form.rate_limit.nodelay" :label="$t('security.nodelay')" /></div>
          </div>
          <BnToggle v-model="form.conn_limit.enabled" :label="$t('security.connLimit')" :description="$t('security.connLimitHelp')" :disabled="!can('limit_conn')" />
          <p v-if="!can('limit_conn')" class="text-xs text-slate-500">{{ $t('security.notInBuild', { module: 'limit_conn' }) }}</p>
          <BnInput v-if="form.conn_limit.enabled" v-model.number="form.conn_limit.per_ip" type="number" :label="$t('security.perIp')" :error="err('conn_limit.per_ip')" ltr class="max-w-xs" />
        </div>
      </BnCard>

      <!-- files -->
      <BnCard :title="$t('security.files')">
        <div class="space-y-3">
          <BnToggle v-model="form.block_hidden" :label="$t('security.blockHidden')" :description="$t('security.blockHiddenHelp')" />
          <BnToggle v-model="form.block_sensitive" :label="$t('security.blockSensitive')" :description="$t('security.blockSensitiveHelp')" />
        </div>
      </BnCard>

      <!-- path rules -->
      <BnCard :title="$t('security.pathRules')" :subtitle="$t('security.pathRulesHelp')">
        <div class="space-y-3">
          <div v-for="(r, i) in form.path_rules" :key="i" class="space-y-2 rounded-xl border border-slate-200 p-3 dark:border-slate-800">
            <div class="flex flex-wrap items-start gap-2">
              <BnInput v-model="r.path" :aria-label="$t('common.path')" placeholder="/admin/" :error="err(`path_rules.${i}.path`)" mono ltr class="w-48" />
              <BnSelect v-model="r.action" :options="pathActionOptions" :aria-label="$t('security.action')" class="w-56" />
              <BnButton size="sm" variant="ghost" :icon="X" :aria-label="$t('common.delete')" @click="removePathRule(i)" />
            </div>
            <BnInput v-if="r.action === 'allow_ips'" v-model="ruleIps[i]" :label="$t('security.allowedIps')" placeholder="10.0.0.0/8, 203.0.113.7" :error="firstErr(`path_rules.${i}.ips`)" mono ltr />
          </div>
          <BnButton size="sm" variant="ghost" :icon="Plus" :disabled="!can('geo') || !can('map')" @click="addPathRule">{{ $t('security.addPathRule') }}</BnButton>
        </div>
      </BnCard>

      <!-- headers + tls -->
      <BnCard :title="$t('security.headers')" :subtitle="$t('security.headersHelp')">
        <div class="space-y-4">
          <div class="grid gap-3 sm:grid-cols-2">
            <BnSelect v-model="form.headers.frame_options" :label="'X-Frame-Options'" :options="frameOptions" />
            <BnSelect v-model="form.headers.referrer_policy" :label="'Referrer-Policy'" :options="referrerOptions" />
          </div>
          <BnCheckbox v-model="form.headers.nosniff" label="X-Content-Type-Options: nosniff" />
          <BnTextarea v-model="csp" label="Content-Security-Policy" :help="$t('security.cspHelp')" :error="err('headers.csp')" :rows="2" mono dir="ltr" />
          <BnInput v-model="permissions" label="Permissions-Policy" placeholder="camera=(), microphone=(), geolocation=()" :error="err('headers.permissions_policy')" mono ltr />
          <div class="space-y-2 border-t border-slate-100 pt-4 dark:border-slate-800">
            <BnToggle v-model="form.headers.hsts.enabled" label="Strict-Transport-Security (HSTS)" :description="data.ssl ? $t('security.hstsHelp') : $t('security.hstsNeedsSsl')" :disabled="!data.ssl" />
            <div v-if="form.headers.hsts.enabled" class="grid gap-3 sm:grid-cols-3">
              <BnInput v-model.number="form.headers.hsts.max_age" type="number" :label="$t('security.maxAge')" :error="err('headers.hsts.max_age')" ltr />
              <div class="pt-7"><BnCheckbox v-model="form.headers.hsts.include_subdomains" label="includeSubDomains" /></div>
              <div class="pt-7"><BnCheckbox v-model="form.headers.hsts.preload" label="preload" /></div>
            </div>
            <p v-if="err('headers.hsts.preload')" class="text-xs text-red-600">{{ err('headers.hsts.preload') }}</p>
          </div>
          <BnSelect v-model="form.tls_profile" :label="$t('security.tlsProfile')" :options="tlsOptions" :help="data.ssl ? $t('security.tlsHelp') : $t('security.hstsNeedsSsl')" :disabled="!data.ssl" class="max-w-sm" />
        </div>
      </BnCard>
    </fieldset>

    <div v-if="data.editable" class="flex flex-wrap items-center justify-end gap-3">
      <span v-if="polling && operation" class="text-sm text-slate-500" role="status">{{ operation.log[operation.log.length - 1]?.message ?? $t('common.running') }}</span>
      <BnButton variant="ghost" :disabled="!dirty || saving" @click="run">{{ $t('common.cancel') }}</BnButton>
      <BnButton variant="primary" :icon="Save" :loading="saving" :disabled="!dirty || saving || disabled" @click="save">{{ $t('websites.saveAndDeploy') }}</BnButton>
    </div>
  </div>
</template>
