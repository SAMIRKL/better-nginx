<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, X } from 'lucide-vue-next'
import BnInput from '@/components/ui/BnInput.vue'
import BnSelect from '@/components/ui/BnSelect.vue'
import BnToggle from '@/components/ui/BnToggle.vue'
import BnCheckbox from '@/components/ui/BnCheckbox.vue'
import BnButton from '@/components/ui/BnButton.vue'
import type { WebsiteInput, WebsiteOptions } from '@/types/website'

/**
 * Reverse proxy knobs (proxy templates) and path routes (any template).
 * Empty fields keep what the template does, so the defaults stay sane.
 */
const props = defineProps<{ options: WebsiteOptions | null; errors: Record<string, string>; proxy: boolean; routes: boolean }>()
const form = defineModel<WebsiteInput>({ required: true })
const { t } = useI18n()

const buffering = computed({
  get: () => (form.value.proxy_buffering === null ? 'default' : form.value.proxy_buffering ? 'on' : 'off'),
  set: (v: string | number | null) => {
    form.value.proxy_buffering = v === 'default' ? null : v === 'on'
  },
})
const bufferingOptions = computed(() => [
  { value: 'default', label: t('websites.proxy.templateDefault') },
  { value: 'on', label: t('common.enabled') },
  { value: 'off', label: t('common.disabled') },
])
const matchOptions = computed(() => [
  { value: 'prefix', label: t('websites.proxy.prefix') },
  { value: 'exact', label: t('websites.proxy.exact') },
])
const upstreamOptions = computed(() => [{ value: null, label: t('websites.proxy.address') }, ...(props.options?.upstreams ?? []).map((u) => ({ value: u.id, label: `upstream ${u.name}` }))])

// a literal http:// inside the template trips vue-tsc's parser, keep it in script
const targetPlaceholder = 'http://127.0.0.1:4000'
const err = (key: string) => props.errors[key]
const rowErr = (list: string, i: number, field: string) => props.errors[`${list}.${i}.${field}`]

function addHeader() {
  form.value.proxy_headers.push({ name: '', value: '' })
}
function addRoute() {
  form.value.routes.push({ path: '/api/', match: 'prefix', target: '', upstream_id: null, websocket: false, strip_prefix: false })
}
</script>

<template>
  <div class="space-y-6">
    <section v-if="proxy" class="space-y-4">
      <h3 class="text-sm font-semibold text-slate-900 dark:text-slate-100">{{ $t('websites.proxy.title') }}</h3>
      <div class="grid gap-3 sm:grid-cols-3">
        <BnInput v-model="form.proxy_connect_timeout" :label="$t('websites.proxy.connectTimeout')" :error="err('proxy_connect_timeout')" :placeholder="$t('websites.proxy.default')" mono ltr />
        <BnInput v-model="form.proxy_read_timeout" :label="$t('websites.proxy.readTimeout')" :error="err('proxy_read_timeout')" :placeholder="$t('websites.proxy.default')" mono ltr />
        <BnInput v-model="form.proxy_send_timeout" :label="$t('websites.proxy.sendTimeout')" :error="err('proxy_send_timeout')" :placeholder="$t('websites.proxy.default')" mono ltr />
      </div>
      <p class="-mt-2 text-xs text-slate-500">{{ $t('websites.proxy.timeoutHelp') }}</p>
      <BnSelect v-model="buffering" :label="$t('websites.proxy.buffering')" :options="bufferingOptions" :help="$t('websites.proxy.bufferingHelp')" class="max-w-xs" />

      <div class="space-y-2">
        <BnToggle v-model="form.proxy_cache" :label="$t('websites.proxy.cache')" :description="$t('websites.proxy.cacheHelp')" />
        <BnInput v-if="form.proxy_cache" v-model="form.proxy_cache_valid" :label="$t('websites.proxy.cacheValid')" :error="err('proxy_cache_valid')" placeholder="10m" mono ltr class="max-w-xs" />
      </div>

      <div class="space-y-2">
        <div class="flex items-center justify-between">
          <span class="text-sm font-medium text-slate-700 dark:text-slate-300">{{ $t('websites.proxy.headers') }}</span>
          <BnButton size="sm" variant="ghost" :icon="Plus" @click="addHeader">{{ $t('websites.proxy.addHeader') }}</BnButton>
        </div>
        <p class="text-xs text-slate-500">{{ $t('websites.proxy.headersHelp') }}</p>
        <div v-for="(h, i) in form.proxy_headers" :key="i" class="flex items-start gap-2">
          <BnInput v-model="h.name" :aria-label="$t('websites.proxy.headerName')" placeholder="X-Tenant" :error="rowErr('proxy_headers', i, 'name')" mono ltr class="w-48" />
          <BnInput v-model="h.value" :aria-label="$t('websites.proxy.headerValue')" placeholder="$host" :error="rowErr('proxy_headers', i, 'value')" mono ltr class="flex-1" />
          <BnButton size="sm" variant="ghost" :icon="X" :aria-label="$t('common.delete')" @click="form.proxy_headers.splice(i, 1)" />
        </div>
      </div>
    </section>

    <section v-if="routes" class="space-y-3">
      <div class="flex items-center justify-between">
        <h3 class="text-sm font-semibold text-slate-900 dark:text-slate-100">{{ $t('websites.proxy.routes') }}</h3>
        <BnButton size="sm" variant="ghost" :icon="Plus" @click="addRoute">{{ $t('websites.proxy.addRoute') }}</BnButton>
      </div>
      <p class="text-xs text-slate-500">{{ $t('websites.proxy.routesHelp') }}</p>
      <div v-for="(r, i) in form.routes" :key="i" class="space-y-2 rounded-xl border border-slate-200 p-3 dark:border-slate-800">
        <div class="flex flex-wrap items-start gap-2">
          <BnSelect v-model="r.match" :options="matchOptions" :aria-label="$t('websites.proxy.match')" class="w-32" />
          <BnInput v-model="r.path" :aria-label="$t('websites.proxy.path')" placeholder="/api/" :error="rowErr('routes', i, 'path')" mono ltr class="w-40" />
          <span class="pt-2 text-slate-400 rtl:rotate-180" aria-hidden="true">&rarr;</span>
          <BnSelect v-if="options?.upstreams.length" v-model="r.upstream_id" :options="upstreamOptions" :aria-label="$t('websites.form.upstream')" class="w-44" />
          <BnInput v-if="!r.upstream_id" v-model="r.target" :aria-label="$t('websites.proxy.address')" :placeholder="targetPlaceholder" :error="rowErr('routes', i, 'target')" mono ltr class="min-w-48 flex-1" />
          <BnButton size="sm" variant="ghost" :icon="X" :aria-label="$t('common.delete')" @click="form.routes.splice(i, 1)" />
        </div>
        <div class="flex flex-wrap gap-4">
          <BnCheckbox v-model="r.websocket" :label="$t('websites.form.websocket')" />
          <BnCheckbox v-if="r.match === 'prefix'" v-model="r.strip_prefix" :label="$t('websites.proxy.stripPrefix', { path: r.path || '/api/' })" />
        </div>
        <p v-if="rowErr('routes', i, 'strip_prefix')" class="text-xs text-red-600">{{ rowErr('routes', i, 'strip_prefix') }}</p>
      </div>
    </section>
  </div>
</template>
