<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import BnInput from '@/components/ui/BnInput.vue'
import BnSelect from '@/components/ui/BnSelect.vue'
import BnTextarea from '@/components/ui/BnTextarea.vue'
import BnToggle from '@/components/ui/BnToggle.vue'
import ProxyOptions from './ProxyOptions.vue'
import { useUiStore } from '@/stores/ui'
import type { WebsiteInput, WebsiteOptions, WebsiteTemplate } from '@/types/website'

/**
 * The fields of a website, shared by the create wizard and the edit tab.
 * Which ones show depends on the template (root / php / proxy).
 */
const props = defineProps<{
  template: WebsiteTemplate | null
  options: WebsiteOptions | null
  errors: Record<string, string>
  // the wizard asks for domains on its own step
  showDomains?: boolean
  section?: 'details' | 'options' | 'all'
}>()
const form = defineModel<WebsiteInput>({ required: true })
const { t } = useI18n()
const uiStore = useUiStore()
const advanced = computed(() => uiStore.isAdvanced)

const isCustom = computed(() => form.value.template === 'custom')
const needs = (f: 'root' | 'php' | 'proxy') => !!props.template?.fields.includes(f)
const show = (s: 'details' | 'options') => !props.section || props.section === 'all' || props.section === s

const domainsText = computed({
  get: () => form.value.domains.join('\n'),
  set: (v: string) => {
    form.value.domains = v.split(/[\s,]+/).map((d) => d.trim().toLowerCase()).filter(Boolean)
  },
})

const websocket = computed({
  get: () => !!form.value.websocket,
  set: (v: boolean) => {
    form.value.websocket = v
  },
})

const poolOptions = computed(() => [
  { value: null, label: t('websites.form.pickPool') },
  ...(props.options?.php ?? []).flatMap((v) =>
    v.pools.map((p) => ({
      value: p.id,
      label: `PHP ${v.version ?? v.branch} · ${p.name} (${p.listen})${p.listener_ok === false ? ' — ' + t('websites.form.poolDown') : ''}`,
    })),
  ),
])

const certOptions = computed(() => [
  { value: null, label: t('websites.form.noCertificate') },
  ...(props.options?.certificates ?? []).map((c) => ({
    value: c.id,
    label: `${c.name} (${c.domains.slice(0, 3).join(', ')})${c.status === 'expiring' ? ' — ' + t('websites.form.expiring') : ''}`,
  })),
])

const upstreamOptions = computed(() => [
  { value: null, label: t('websites.form.noUpstream') },
  ...(props.options?.upstreams ?? []).map((u) => ({ value: u.id, label: u.name })),
])

// a certificate that doesn't cover the domains is allowed (wildcards, SAN lists we can't see) but worth a hint
const certMismatch = computed(() => {
  const cert = props.options?.certificates.find((c) => c.id === form.value.certificate_id)
  if (!cert || !cert.domains.length) return []
  const covers = (d: string) => cert.domains.some((n) => n === d || (n.startsWith('*.') && d.endsWith(n.slice(1)) && d.split('.').length === n.split('.').length))
  return form.value.domains.filter((d) => !covers(d))
})
</script>

<template>
  <div class="space-y-5">
    <template v-if="show('details')">
      <BnInput v-model="form.name" :label="$t('websites.form.name')" :error="errors.name" :help="$t('websites.form.nameHelp')" required />

      <BnTextarea
        v-if="showDomains"
        v-model="domainsText"
        :label="$t('websites.form.domains')"
        :help="$t('websites.form.domainsHelp')"
        :error="errors.domains ?? Object.entries(errors).find(([k]) => k.startsWith('domains.'))?.[1]"
        :rows="3"
        mono
        dir="ltr"
      />

      <BnInput
        v-if="needs('root')"
        v-model="form.document_root"
        :label="$t('websites.form.documentRoot')"
        :help="form.template === 'laravel' ? $t('websites.form.laravelRootHelp') : $t('websites.form.documentRootHelp')"
        :error="errors.document_root"
        :placeholder="`${options?.web_root ?? '/var/www'}/example.com`"
        mono
        ltr
      />

      <template v-if="needs('php')">
        <BnSelect v-model="form.php_pool_id" :label="$t('websites.form.phpPool')" :options="poolOptions" :error="errors.php_pool_id" :help="$t('websites.form.phpPoolHelp')" />
        <p v-if="options && !options.php.length" class="text-xs text-amber-700 dark:text-amber-400">{{ $t('websites.form.noPhp') }}</p>
      </template>

      <template v-if="needs('proxy')">
        <BnInput
          v-model="form.proxy_target"
          :label="$t('websites.form.proxyTarget')"
          :help="$t('websites.form.proxyTargetHelp')"
          :error="errors.proxy_target"
          placeholder="http://127.0.0.1:3000"
          :disabled="!!form.upstream_id"
          mono
          ltr
        />
        <BnSelect v-if="options?.upstreams.length" v-model="form.upstream_id" :label="$t('websites.form.upstream')" :options="upstreamOptions" />
        <BnToggle v-if="template && !template.websocket" v-model="websocket" :label="$t('websites.form.websocket')" :description="$t('websites.form.websocketHelp')" />
      </template>

      <BnTextarea
        v-if="isCustom"
        v-model="form.custom_config"
        :label="$t('websites.form.customConfig')"
        :help="$t('websites.form.customConfigHelp')"
        :error="errors.custom_config"
        :rows="14"
        mono
        dir="ltr"
      />
    </template>

    <template v-if="show('options') && !isCustom">
      <div class="space-y-3">
        <BnSelect v-model="form.certificate_id" :label="$t('websites.form.certificate')" :options="certOptions" :error="errors.certificate_id" :help="options?.certificates.length ? undefined : $t('websites.form.noCertificatesHelp')" />
        <p v-if="certMismatch.length" class="text-xs text-amber-700 dark:text-amber-400">{{ $t('websites.form.certMismatch', { domains: certMismatch.join(', ') }) }}</p>
        <BnToggle
          v-model="form.https_redirect"
          :disabled="!form.certificate_id"
          :label="$t('websites.form.httpsRedirect')"
          :description="form.certificate_id ? $t('websites.form.httpsRedirectHelp') : $t('websites.form.httpsRedirectNeedsCert')"
        />
        <BnToggle v-if="form.certificate_id" v-model="form.http2" :disabled="options?.capabilities.http2 === 'unavailable'" :label="$t('websites.form.http2')" :description="options?.capabilities.http2 === 'unavailable' ? $t('websites.form.http2Unavailable') : undefined" />
      </div>

      <BnInput v-model="form.client_max_body_size" :label="$t('websites.form.maxBody')" :help="$t('websites.form.maxBodyHelp')" :error="errors.client_max_body_size" placeholder="1m" mono ltr class="max-w-xs" />

      <ProxyOptions v-if="needs('proxy') || advanced" v-model="form" :options="options" :errors="errors" :proxy="needs('proxy')" :routes="advanced" />

      <template v-if="advanced">
        <BnToggle v-model="form.ipv6" :label="$t('websites.form.ipv6')" :description="$t('websites.form.ipv6Help')" />
        <BnTextarea
          v-model="form.custom_directives"
          :label="$t('websites.form.customDirectives')"
          :help="$t('websites.form.customDirectivesHelp')"
          :error="errors.custom_directives"
          :rows="5"
          mono
          dir="ltr"
        />
      </template>
    </template>
  </div>
</template>
