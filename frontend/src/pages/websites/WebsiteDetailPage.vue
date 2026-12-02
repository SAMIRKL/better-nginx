<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Power, PowerOff, Copy, Trash2, FileText, AlertTriangle, Save, Eye, Lock } from 'lucide-vue-next'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnCard from '@/components/ui/BnCard.vue'
import BnTabs from '@/components/ui/BnTabs.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnInput from '@/components/ui/BnInput.vue'
import BnTextarea from '@/components/ui/BnTextarea.vue'
import BnModal from '@/components/ui/BnModal.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import BnEmptyState from '@/components/ui/BnEmptyState.vue'
import BnTable from '@/components/ui/BnTable.vue'
import DiffView from '@/components/config/DiffView.vue'
import ConfigFileViewer from '@/components/config/ConfigFileViewer.vue'
import DeploymentDetail from '@/components/config/DeploymentDetail.vue'
import WebsiteForm from '@/components/websites/WebsiteForm.vue'
import WebsiteSecurity from '@/components/websites/WebsiteSecurity.vue'
import ImportedSiteConfig from '@/components/websites/ImportedSiteConfig.vue'
import { deploymentTone } from '@/components/config/deploymentTone'
import { websiteTone } from './websiteTone'
import { api, ApiError } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { useOperation } from '@/composables/useOperation'
import { useToastStore } from '@/stores/toast'
import { useConfirmStore } from '@/stores/confirm'
import { useSystemStore } from '@/stores/system'
import type { WebsiteActionResult, WebsiteDetail, WebsiteInput, WebsiteOptions, WebsitePreview, WebsiteTemplate } from '@/types/website'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToastStore()
const confirm = useConfirmStore()
const system = useSystemStore()
const { operation, polling, track } = useOperation()

const id = computed(() => Number(route.params.id))
const site = useAsync(() => api.get<WebsiteDetail>(`/websites/${id.value}`))
const templates = useAsync(() => api.get<WebsiteTemplate[]>('/websites/templates'))
const options = useAsync(() => api.get<WebsiteOptions>('/websites/options'))
watch(id, () => site.run())

const w = computed(() => site.data.value)
// ?tab=security comes from the security audit's "fix" links
const tab = ref(typeof route.query.tab === 'string' ? route.query.tab : 'overview')
const tabs = computed(() => [
  { key: 'overview', label: t('websites.tabs.overview') },
  ...(w.value?.managed ? [{ key: 'settings', label: t('websites.tabs.settings') }] : []),
  ...(w.value?.managed && w.value.type !== 'custom' ? [{ key: 'security', label: t('websites.tabs.security') }] : []),
  // imported sites are edited in place, in their own file
  ...(w.value?.source === 'imported' ? [{ key: 'config', label: t('websites.tabs.config') }] : []),
  { key: 'deployments', label: t('websites.tabs.deployments'), count: w.value?.deployments.length },
])

const agentDown = computed(() => system.health !== null && !system.health.agent.available)
const busy = ref<string | null>(null)

/** Every action answers with an operation; wait for it, then show the real state. */
async function act(name: string, call: () => Promise<WebsiteActionResult>, okMessage: string) {
  busy.value = name
  try {
    const res = await call()
    if (res.operation_id) {
      const op = await track(res.operation_id)
      if (op.status === 'succeeded') toast.success(okMessage)
      else toast.error(t('websites.actionFailed'), op.error ?? undefined)
    }
    return res
  } catch (e) {
    const err = e as ApiError
    toast.error(t('websites.actionFailed'), err.message)
    return null
  } finally {
    busy.value = null
    await site.run()
  }
}

async function toggle() {
  if (!w.value) return
  const enabling = w.value.status !== 'enabled'
  if (!enabling) {
    const ok = await confirm.ask({ title: t('websites.disableTitle', { domain: w.value.primary_domain }), message: t('websites.disableText'), confirmLabel: t('websites.disable') })
    if (!ok) return
  }
  await act(enabling ? 'enable' : 'disable', () => api.post(`/websites/${id.value}/${enabling ? 'enable' : 'disable'}`), enabling ? t('websites.enabled') : t('websites.disabledMsg'))
}

async function remove() {
  if (!w.value) return
  const ok = await confirm.ask({
    title: t('websites.deleteTitle', { domain: w.value.primary_domain }),
    message: w.value.managed ? t('websites.deleteText', { root: w.value.document_root ?? '—' }) : t('websites.deleteImportedText'),
    confirmLabel: t('common.delete'),
    danger: true,
    requireText: w.value.managed ? (w.value.primary_domain ?? w.value.name) : undefined,
  })
  if (!ok) return
  busy.value = 'delete'
  try {
    const res = await api.delete<WebsiteActionResult>(`/websites/${id.value}`)
    if (res.operation_id) {
      const op = await track(res.operation_id)
      if (op.status !== 'succeeded') {
        toast.error(t('websites.actionFailed'), op.error ?? undefined)
        await site.run()
        return
      }
    }
    toast.success(t('websites.deleted'))
    router.push('/websites')
  } catch (e) {
    toast.error(t('websites.actionFailed'), (e as ApiError).message)
  } finally {
    busy.value = null
  }
}

// clone
const cloneOpen = ref(false)
const cloneName = ref('')
const cloneDomains = ref('')
const cloneErrors = ref<Record<string, string>>({})
async function doClone() {
  cloneErrors.value = {}
  busy.value = 'clone'
  try {
    const res = await api.post<WebsiteActionResult>(`/websites/${id.value}/clone`, {
      name: cloneName.value,
      domains: cloneDomains.value.split(/[\s,]+/).filter(Boolean),
    })
    cloneOpen.value = false
    if (res.operation_id) {
      const op = await track(res.operation_id)
      if (op.status === 'succeeded') toast.success(t('websites.cloned'))
      else toast.error(t('websites.actionFailed'), op.error ?? undefined)
    }
    if (res.website) router.push(`/websites/${res.website.id}`)
  } catch (e) {
    const err = e as ApiError
    if (err.status === 400) cloneErrors.value = err.fieldErrors
    else cloneErrors.value = { domains: err.message }
  } finally {
    busy.value = null
  }
}

// settings tab: edit form + diff against what is deployed
const form = ref<WebsiteInput | null>(null)
const errors = ref<Record<string, string>>({})
const preview = ref<WebsitePreview | null>(null)
const previewing = ref(false)
const template = computed(() => templates.data.value?.find((x) => x.name === w.value?.template) ?? null)

function fromSite(s: WebsiteDetail): WebsiteInput {
  return {
    name: s.name, template: s.template ?? 'custom', domains: [...s.domains], document_root: s.document_root,
    php_pool_id: s.php_pool_id, proxy_target: s.settings.proxy_target, upstream_id: s.upstream_id,
    certificate_id: s.certificate_id, https_redirect: s.https_redirect, http2: s.http2, ipv6: s.settings.ipv6,
    websocket: s.settings.websocket, client_max_body_size: s.settings.client_max_body_size,
    custom_directives: s.custom_directives, custom_config: s.custom_config,
    proxy_connect_timeout: s.settings.proxy_connect_timeout, proxy_read_timeout: s.settings.proxy_read_timeout,
    proxy_send_timeout: s.settings.proxy_send_timeout, proxy_buffering: s.settings.proxy_buffering,
    proxy_cache: s.settings.proxy_cache, proxy_cache_valid: s.settings.proxy_cache_valid,
    proxy_headers: s.settings.proxy_headers.map((h) => ({ ...h })),
    // upstream is the display name the API adds, not something we send back
    routes: s.routes.map((r) => ({ path: r.path, match: r.match, target: r.target, upstream_id: r.upstream_id, websocket: r.websocket, strip_prefix: r.strip_prefix })),
  }
}

function resetForm() {
  if (!w.value) return
  form.value = fromSite(w.value)
  preview.value = null
  errors.value = {}
}
watch(w, resetForm, { immediate: true })

const dirty = computed(() => !!w.value && !!form.value && JSON.stringify(form.value) !== JSON.stringify(fromSite(w.value)))

function payload() {
  return { ...form.value, websocket: form.value?.websocket ?? undefined }
}

async function loadPreview() {
  previewing.value = true
  try {
    preview.value = await api.post<WebsitePreview>(`/websites/${id.value}/preview`, payload())
    errors.value = {}
  } catch (e) {
    const err = e as ApiError
    preview.value = null
    if (err.status === 400) errors.value = err.fieldErrors
    else toast.error(t('websites.previewFailed'), err.message)
  } finally {
    previewing.value = false
  }
}

async function save() {
  busy.value = 'save'
  try {
    const res = await api.put<WebsiteActionResult>(`/websites/${id.value}`, payload())
    if (res.operation_id) {
      const op = await track(res.operation_id)
      if (op.status === 'succeeded') toast.success(t('websites.saved'))
      else toast.error(t('websites.saveFailed'), op.error ?? undefined)
    }
    await site.run()
  } catch (e) {
    const err = e as ApiError
    if (err.status === 400) errors.value = err.fieldErrors
    else toast.error(t('websites.saveFailed'), err.message)
  } finally {
    busy.value = null
  }
}

const fileOpen = ref(false)
const deploymentOpen = ref(false)
const deploymentId = ref<number | null>(null)
function openDeployment(depId: number) {
  deploymentId.value = depId
  deploymentOpen.value = true
}
</script>

<template>
  <div>
    <BnSkeleton v-if="site.loading.value && !w" :lines="8" />
    <BnErrorState v-else-if="site.error.value && !w" :error="site.error.value" @retry="site.run" />

    <template v-else-if="w">
      <BnPageHeader :title="w.primary_domain ?? w.name" :subtitle="w.name !== w.primary_domain ? w.name : undefined" :crumbs="[{ label: $t('nav.websites'), to: '/websites' }]">
        <template #actions>
          <BnBadge :tone="websiteTone(w.status)" dot>{{ $t('websites.status.' + w.status) }}</BnBadge>
          <template v-if="w.managed">
            <BnButton
              v-if="w.status !== 'error'"
              :icon="w.status === 'enabled' ? PowerOff : Power"
              :loading="busy === 'enable' || busy === 'disable'"
              :disabled="!!busy || agentDown"
              @click="toggle"
            >
              {{ w.status === 'enabled' ? $t('websites.disable') : $t('websites.enable') }}
            </BnButton>
            <BnButton :icon="Copy" :disabled="!!busy || agentDown" @click="cloneOpen = true; cloneName = w.name + ' copy'; cloneDomains = ''">{{ $t('websites.clone') }}</BnButton>
          </template>
          <BnButton variant="danger" :icon="Trash2" :loading="busy === 'delete'" :disabled="!!busy || (w.managed && agentDown)" @click="remove">{{ $t('common.delete') }}</BnButton>
        </template>
      </BnPageHeader>

      <div v-if="polling && operation" class="mb-4 rounded-xl border border-slate-200 bg-slate-50 px-4 py-2 text-sm text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-400" role="status">
        {{ operation.log[operation.log.length - 1]?.message ?? $t('common.running') }}
      </div>

      <div v-if="w.last_error" class="mb-4 flex items-start gap-3 rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-900 dark:border-red-900 dark:bg-red-950/40 dark:text-red-200">
        <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
        <div>
          <p class="font-medium">{{ w.status === 'error' ? $t('websites.neverDeployed') : $t('websites.lastChangeFailed') }}</p>
          <p class="mt-1">
            {{ $t('config.status.' + w.last_error.status) }} ·
            <button type="button" class="underline" @click="openDeployment(w.last_error.deployment_id)">{{ $t('websites.seeDeployment') }}</button>
          </p>
        </div>
      </div>

      <div v-if="!w.managed && tab !== 'config'" class="mb-4 rounded-2xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-700 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300">
        {{ $t('websites.importedNote') }}
        <button type="button" class="underline" @click="tab = 'config'">{{ $t('websites.editHere') }}</button>
      </div>

      <BnTabs v-model="tab" :tabs="tabs" />

      <!-- overview -->
      <div v-if="tab === 'overview'" class="grid gap-4 lg:grid-cols-2">
        <BnCard :title="$t('websites.summary')">
          <dl class="grid gap-3 text-sm">
            <div><dt class="text-xs text-slate-500">{{ $t('websites.form.domains') }}</dt>
              <dd dir="ltr" class="flex flex-wrap gap-1"><a v-for="d in w.domains" :key="d" :href="(w.ssl ? 'https://' : 'http://') + d" target="_blank" rel="noopener" class="font-mono text-xs hover:underline">{{ d }}</a></dd></div>
            <div><dt class="text-xs text-slate-500">{{ $t('websites.template') }}</dt><dd>{{ w.template ? ($te('websites.templates.' + w.template) ? $t('websites.templates.' + w.template) : w.template) : w.type }}<span v-if="w.template_version" class="text-xs text-slate-500"> v{{ w.template_version }}</span></dd></div>
            <div v-if="w.document_root"><dt class="text-xs text-slate-500">{{ $t('websites.form.documentRoot') }}</dt><dd class="font-mono text-xs" dir="ltr">{{ w.document_root }}</dd></div>
            <div v-if="w.php_pool"><dt class="text-xs text-slate-500">PHP</dt>
              <dd class="text-sm">{{ w.php }} · <span class="font-mono text-xs" dir="ltr">{{ w.php_pool.listen }}</span>
                <BnBadge v-if="w.php_pool.listener_ok === false" tone="danger" class="ms-1">{{ $t('websites.form.poolDown') }}</BnBadge></dd></div>
            <div v-if="w.proxy_target"><dt class="text-xs text-slate-500">{{ $t('websites.form.proxyTarget') }}</dt><dd class="font-mono text-xs" dir="ltr">{{ w.proxy_target }}</dd></div>
            <div><dt class="text-xs text-slate-500">{{ $t('websites.lastDeployed') }}</dt><dd>{{ w.last_deployed_at ? new Date(w.last_deployed_at).toLocaleString() : $t('common.never') }}</dd></div>
          </dl>
        </BnCard>

        <BnCard :title="$t('websites.httpsCard')">
          <dl class="grid gap-3 text-sm">
            <div><dt class="text-xs text-slate-500">{{ $t('websites.form.certificate') }}</dt>
              <dd v-if="w.certificate" class="flex items-center gap-2"><Lock class="h-3.5 w-3.5 text-emerald-600" /><RouterLink :to="`/ssl/${w.certificate_id}`" class="hover:underline">{{ w.certificate.name }}</RouterLink>
                <span v-if="w.certificate.not_after" class="text-xs text-slate-500">· {{ $t('websites.expires', { date: new Date(w.certificate.not_after).toLocaleDateString() }) }}</span></dd>
              <dd v-else class="flex flex-wrap items-center gap-2 text-slate-500">{{ $t('websites.httpOnly') }}
                <RouterLink v-if="w.managed" :to="`/ssl/issue?website=${w.id}`" class="text-xs font-medium text-slate-900 underline dark:text-slate-100">{{ $t('ssl.issue') }}</RouterLink></dd></div>
            <div v-if="w.certificate"><dt class="text-xs text-slate-500">{{ $t('websites.form.httpsRedirect') }}</dt><dd>{{ w.https_redirect ? $t('common.yes') : $t('common.no') }}</dd></div>
            <div v-if="w.access_log"><dt class="text-xs text-slate-500">{{ $t('websites.logs') }}</dt>
              <dd class="font-mono text-xs" dir="ltr">{{ w.access_log }}<br />{{ w.error_log }}</dd></div>
            <div v-if="w.file"><dt class="text-xs text-slate-500">{{ $t('websites.configFile') }}</dt>
              <dd class="flex items-center gap-2"><span class="truncate font-mono text-xs" dir="ltr">{{ w.file.path }}</span>
                <BnButton size="sm" variant="ghost" :icon="FileText" @click="fileOpen = true">{{ $t('common.view') }}</BnButton></dd></div>
          </dl>
        </BnCard>

        <BnCard v-if="w.virtual_hosts.length" :title="$t('websites.serverBlocks')" class="lg:col-span-2" :padded="false">
          <BnTable>
            <thead><tr><th>{{ $t('common.path') }}</th><th>listen</th><th>server_name</th></tr></thead>
            <tbody>
              <tr v-for="(v, i) in w.virtual_hosts" :key="i">
                <td class="font-mono text-xs" dir="ltr">{{ v.file }}<span v-if="v.line">:{{ v.line }}</span></td>
                <td class="font-mono text-xs" dir="ltr">{{ v.listen.join(', ') }}</td>
                <td class="font-mono text-xs" dir="ltr">{{ v.server_names.join(' ') }}</td>
              </tr>
            </tbody>
          </BnTable>
        </BnCard>
      </div>

      <!-- settings -->
      <BnCard v-else-if="tab === 'settings' && form">
        <BnSkeleton v-if="templates.loading.value || options.loading.value" :lines="6" />
        <template v-else>
          <WebsiteForm v-model="form" :template="template" :options="options.data.value" :errors="errors" show-domains section="all" />
          <div v-if="preview" class="mt-6 space-y-2">
            <p class="text-sm font-medium">{{ $t('websites.changesToFile', { added: preview.stats.added, removed: preview.stats.removed }) }}</p>
            <p v-if="!preview.hunks.length" class="text-sm text-slate-500">{{ $t('websites.noFileChanges') }}</p>
            <DiffView v-else :hunks="preview.hunks" :old-label="$t('websites.deployedNow')" :new-label="$t('websites.afterSave')" />
            <ul v-if="preview.conflicts.length" class="space-y-1 text-xs">
              <li v-for="c in preview.conflicts" :key="c.domain" :class="c.blocking ? 'text-red-600' : 'text-amber-700 dark:text-amber-400'">
                {{ c.blocking ? $t('websites.conflictBlocking', { domain: c.domain, where: c.website ?? c.file }) : $t('websites.conflictUnloaded', { domain: c.domain, where: c.file }) }}
              </li>
            </ul>
          </div>
          <div class="mt-6 flex flex-wrap justify-end gap-2 border-t border-slate-100 pt-4 dark:border-slate-800">
            <BnButton variant="ghost" :disabled="!dirty || !!busy" @click="resetForm">{{ $t('common.cancel') }}</BnButton>
            <BnButton :icon="Eye" :loading="previewing" :disabled="!dirty || !!busy" @click="loadPreview">{{ $t('websites.previewChanges') }}</BnButton>
            <BnButton variant="primary" :icon="Save" :loading="busy === 'save'" :disabled="!dirty || !!busy || agentDown || !preview || preview.conflicts.some((c) => c.blocking)" @click="save">
              {{ $t('websites.saveAndDeploy') }}
            </BnButton>
          </div>
          <p v-if="dirty && !preview" class="mt-2 text-end text-xs text-slate-500">{{ $t('websites.previewFirst') }}</p>
        </template>
      </BnCard>

      <WebsiteSecurity v-else-if="tab === 'security'" :website-id="w.id" :disabled="agentDown" @changed="site.run" />

      <ImportedSiteConfig v-else-if="tab === 'config' && w.source === 'imported'" :website-id="w.id" :certificates="options.data.value?.certificates ?? []" @saved="site.run" />

      <!-- deployments -->
      <BnCard v-else-if="tab === 'deployments'" :padded="false">
        <div v-if="!w.deployments.length" class="p-5"><BnEmptyState :title="$t('config.noDeploymentsTitle')" /></div>
        <BnTable v-else>
          <thead><tr><th>#</th><th>{{ $t('config.change') }}</th><th>{{ $t('common.status') }}</th><th>{{ $t('config.when') }}</th></tr></thead>
          <tbody>
            <tr v-for="d in w.deployments" :key="d.id" class="cursor-pointer" @click="openDeployment(d.id)">
              <td class="text-xs text-slate-500">{{ d.id }}</td>
              <td><button type="button" class="text-start hover:underline" @click.stop="openDeployment(d.id)">{{ d.summary }}</button></td>
              <td><BnBadge :tone="deploymentTone(d.status)" dot>{{ $t('config.status.' + d.status) }}</BnBadge></td>
              <td class="whitespace-nowrap text-xs text-slate-500">{{ new Date(d.created_at).toLocaleString() }}</td>
            </tr>
          </tbody>
        </BnTable>
      </BnCard>

      <BnModal v-model:open="cloneOpen" :title="$t('websites.cloneTitle')" size="md">
        <div class="space-y-4">
          <p class="text-sm text-slate-600 dark:text-slate-400">{{ $t('websites.cloneText') }}</p>
          <BnInput v-model="cloneName" :label="$t('websites.form.name')" :error="cloneErrors.name" />
          <BnTextarea v-model="cloneDomains" :label="$t('websites.form.domains')" :help="$t('websites.form.domainsHelp')" :error="cloneErrors.domains ?? Object.entries(cloneErrors).find(([k]) => k.startsWith('domains.'))?.[1]" :rows="2" mono dir="ltr" />
        </div>
        <template #footer>
          <BnButton variant="ghost" @click="cloneOpen = false">{{ $t('common.cancel') }}</BnButton>
          <BnButton variant="primary" :loading="busy === 'clone'" :disabled="!cloneDomains.trim() || !!busy" @click="doClone">{{ $t('websites.clone') }}</BnButton>
        </template>
      </BnModal>

      <ConfigFileViewer v-model:open="fileOpen" :file-id="w.file?.id ?? null" @changed="site.run" />
      <DeploymentDetail v-model:open="deploymentOpen" :deployment-id="deploymentId" @changed="site.run" />
    </template>
  </div>
</template>
