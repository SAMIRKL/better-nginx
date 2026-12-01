<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import { ScanSearch, Info, AlertTriangle, FilePlus2 } from 'lucide-vue-next'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnCard from '@/components/ui/BnCard.vue'
import BnTabs from '@/components/ui/BnTabs.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnModal from '@/components/ui/BnModal.vue'
import BnInput from '@/components/ui/BnInput.vue'
import BnCodeEditor from '@/components/config/BnCodeEditor.vue'
import { useOperation } from '@/composables/useOperation'
import ConfigFilesList from './ConfigFilesList.vue'
import DeploymentsList from './DeploymentsList.vue'
import { api, ApiError } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { useToastStore } from '@/stores/toast'
import { useSystemStore } from '@/stores/system'
import type { Integration } from '@/types/discovery'

const { t } = useI18n()
const toast = useToastStore()
const system = useSystemStore()
// ?tab=deployments from notifications and the dashboard
const tab = ref(useRoute().query.tab === 'deployments' ? 'deployments' : 'files')
const checking = ref(false)
const filesList = ref<InstanceType<typeof ConfigFilesList> | null>(null)

const agentDown = computed(() => system.health !== null && !system.health.agent.available)
// banner only, a failure here must not break the page
const { data: integration } = useAsync(() => api.get<Integration>('/config/integration').catch(() => null))

const tabs = computed(() => [
  { key: 'files', label: t('config.tabs.files') },
  { key: 'deployments', label: t('config.tabs.deployments') },
])

// snippets: include-able files in <managed>/snippets, nothing loads them until included
const snippetOpen = ref(false)
const snippet = ref({ name: '', content: '# included with: include <managed dir>/snippets/<name>.conf;\n' })
const snippetError = ref<string | null>(null)
const { track } = useOperation()
const creating = ref(false)

async function createSnippet() {
  creating.value = true
  snippetError.value = null
  try {
    const res = await api.post<{ operation_id: string }>('/config/snippets', snippet.value)
    const op = await track(res.operation_id)
    if (op.status !== 'succeeded') {
      snippetError.value = op.error ?? t('editor.saveFailed')
      return
    }
    toast.success(t('editor.snippetCreated', { name: snippet.value.name }))
    snippetOpen.value = false
    snippet.value = { name: '', content: '' }
    filesList.value?.reload()
  } catch (e) {
    const err = e as ApiError
    snippetError.value = err.message
  } finally {
    creating.value = false
  }
}

async function checkDrift() {
  checking.value = true
  try {
    const r = await api.post<{ checked: number; changed: string[]; missing: string[] }>('/config/drift')
    const n = r.changed.length + r.missing.length
    if (n) toast.warning(t('config.driftFound', { n }), [...r.changed, ...r.missing].slice(0, 3).join(', '))
    else toast.success(t('config.driftNone', { n: r.checked }))
    filesList.value?.reload()
  } catch (e) {
    toast.error(t('config.driftFailed'), (e as ApiError).message)
  } finally {
    checking.value = false
  }
}
</script>

<template>
  <div>
    <BnPageHeader :title="$t('nav.config')" :subtitle="$t('config.subtitle')">
      <template #actions>
        <BnButton :icon="FilePlus2" :disabled="agentDown" @click="snippetOpen = true">{{ $t('editor.newSnippet') }}</BnButton>
        <BnButton :icon="ScanSearch" :loading="checking" :disabled="checking || agentDown" @click="checkDrift">{{ $t('config.checkDrift') }}</BnButton>
      </template>
    </BnPageHeader>

    <!-- how managed config is plugged into nginx -->
    <div v-if="integration && integration.status !== 'present'" class="mb-6 flex items-start gap-3 rounded-2xl border p-4 text-sm"
      :class="integration.status === 'manual'
        ? 'border-amber-200 bg-amber-50 text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200'
        : 'border-slate-200 bg-white text-slate-700 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300'">
      <AlertTriangle v-if="integration.status === 'manual'" class="mt-0.5 h-4 w-4 shrink-0" />
      <Info v-else class="mt-0.5 h-4 w-4 shrink-0" />
      <div class="min-w-0">
        <p class="font-medium">{{ $t('config.integration.' + integration.status + 'Title') }}</p>
        <p class="mt-1">
          {{ $t('config.integration.' + integration.status + 'Text', { hook: integration.hook_path ?? '', dir: integration.managed_dir ?? '' }) }}
        </p>
        <p v-if="integration.reason && integration.status !== 'needed'" class="mt-1 text-xs opacity-80">{{ integration.reason }}</p>
        <pre v-if="integration.suggested_line" class="mt-2 rounded-lg bg-white/70 p-2 font-mono text-xs dark:bg-slate-950" dir="ltr">{{ integration.suggested_line }}</pre>
      </div>
    </div>

    <BnTabs v-model="tab" :tabs="tabs" class="mb-4" />
    <BnCard :padded="false">
      <ConfigFilesList v-if="tab === 'files'" ref="filesList" />
      <DeploymentsList v-else />
    </BnCard>

    <BnModal v-model:open="snippetOpen" :title="$t('editor.newSnippet')" size="lg">
      <div class="space-y-4">
        <p class="text-sm text-slate-600 dark:text-slate-400">{{ $t('editor.snippetExplain', { dir: integration?.managed_dir ?? '' }) }}</p>
        <BnInput v-model="snippet.name" :label="$t('common.name')" placeholder="gzip" mono ltr />
        <BnCodeEditor v-if="snippetOpen" v-model="snippet.content" height="16rem" :aria-label="$t('editor.snippetContent')" />
        <p v-if="snippetError" class="whitespace-pre-wrap text-sm text-red-600" role="alert">{{ snippetError }}</p>
      </div>
      <template #footer>
        <BnButton variant="ghost" @click="snippetOpen = false">{{ $t('common.cancel') }}</BnButton>
        <BnButton variant="primary" :loading="creating" :disabled="!snippet.name || creating" @click="createSnippet">{{ $t('common.create') }}</BnButton>
      </template>
    </BnModal>
  </div>
</template>
