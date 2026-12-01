<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RefreshCw, ShieldCheck, Info } from 'lucide-vue-next'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnCard from '@/components/ui/BnCard.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnToggle from '@/components/ui/BnToggle.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import BnEmptyState from '@/components/ui/BnEmptyState.vue'
import { api, ApiError } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { useToastStore } from '@/stores/toast'
import { useSystemStore } from '@/stores/system'
import type { AuditResult, Finding, Severity } from '@/types/security'

const { t } = useI18n()
const toast = useToastStore()
const system = useSystemStore()
const agentDown = computed(() => system.health !== null && !system.health.agent.available)

const audit = useAsync(() => api.get<AuditResult>('/security/audit'))
const settings = useAsync(() => api.get<{ server_tokens_off: boolean; server_tokens_set_in: string | null }>('/security/settings'))

const severityTone = (s: Severity) => ({ high: 'danger', medium: 'warning', low: 'neutral', info: 'info' } as const)[s]
const filter = ref<Severity | 'all'>('all')
const shown = computed(() => (audit.data.value?.findings ?? []).filter((f) => filter.value === 'all' || f.severity === filter.value))

// the website's own tab fixes most findings
function fixLink(f: Finding): string | null {
  if (f.website && f.fixable) {
    return ['plain_http', 'no_https_redirect'].includes(f.code) ? `/ssl/issue?website=${f.website.id}` : `/websites/${f.website.id}?tab=security`
  }
  if (f.params.file_id) return `/config?file=${f.params.file_id}`
  return null
}

const savingTokens = ref(false)
async function setServerTokens(off: boolean) {
  savingTokens.value = true
  try {
    await api.put('/security/settings', { server_tokens_off: off })
    toast.success(off ? t('security.versionHidden') : t('security.versionShown'))
    await Promise.all([settings.run(), audit.run()])
  } catch (e) {
    toast.error(t('security.notApplied'), (e as ApiError).message)
  } finally {
    savingTokens.value = false
  }
}
</script>

<template>
  <div>
    <BnPageHeader :title="$t('nav.security')" :subtitle="$t('security.subtitle')">
      <template #actions>
        <BnButton :icon="RefreshCw" :loading="audit.loading.value" @click="audit.run">{{ $t('security.rerun') }}</BnButton>
      </template>
    </BnPageHeader>

    <!-- what this page is and isn't -->
    <p class="mb-6 flex items-start gap-2 rounded-2xl border border-slate-200 bg-white p-4 text-sm text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300">
      <Info class="mt-0.5 h-4 w-4 shrink-0" />{{ $t('security.notWaf') }}
    </p>

    <div class="grid gap-6 lg:grid-cols-[1fr_20rem]">
      <BnCard :padded="false">
        <div class="flex flex-wrap items-center gap-2 border-b border-slate-100 p-4 dark:border-slate-800">
          <h2 class="me-auto text-sm font-semibold">{{ $t('security.audit') }}</h2>
          <button v-for="s in (['all', 'high', 'medium', 'low', 'info'] as const)" :key="s" type="button"
            class="rounded-full px-3 py-1 text-xs font-medium"
            :class="filter === s ? 'bg-slate-900 text-white dark:bg-slate-100 dark:text-slate-900' : 'bg-slate-100 text-slate-600 hover:bg-slate-200 dark:bg-slate-800 dark:text-slate-300'"
            :aria-pressed="filter === s" @click="filter = s">
            {{ $t('security.severity.' + s) }}<span v-if="s !== 'all' && audit.data.value"> · {{ audit.data.value.counts[s] }}</span>
          </button>
        </div>
        <div class="p-4">
          <BnSkeleton v-if="audit.loading.value && !audit.data.value" :lines="6" />
          <BnErrorState v-else-if="audit.error.value" :error="audit.error.value" @retry="audit.run" />
          <BnEmptyState v-else-if="!shown.length" :icon="ShieldCheck" :title="$t('security.noFindings')" />
          <ul v-else class="divide-y divide-slate-100 dark:divide-slate-800">
            <li v-for="(f, i) in shown" :key="i" class="flex flex-wrap items-start gap-3 py-3">
              <BnBadge :tone="severityTone(f.severity)" class="mt-0.5 w-16 justify-center">{{ $t('security.severity.' + f.severity) }}</BnBadge>
              <div class="min-w-0 flex-1">
                <p class="text-sm font-medium text-slate-900 dark:text-slate-100">
                  <span v-if="f.website" class="text-slate-500">{{ f.website.domain }} · </span>{{ $t('security.findings.' + f.code + '.title', f.params) }}
                </p>
                <p class="mt-0.5 text-xs text-slate-500">{{ $t('security.findings.' + f.code + '.text', f.params) }}</p>
                <p v-if="f.params.path" class="mt-0.5 font-mono text-xs text-slate-500" dir="ltr">{{ f.params.path }}</p>
              </div>
              <RouterLink v-if="fixLink(f)" :to="fixLink(f)!" class="text-xs font-medium text-slate-900 underline dark:text-slate-100">{{ $t('security.fix') }}</RouterLink>
            </li>
          </ul>
          <p v-if="audit.data.value" class="mt-3 text-xs text-slate-500">{{ $t('security.checked', { n: audit.data.value.checked_websites, at: new Date(audit.data.value.at).toLocaleString() }) }}</p>
        </div>
      </BnCard>

      <BnCard :title="$t('security.serverWide')">
        <BnSkeleton v-if="!settings.data.value" :lines="2" />
        <div v-else class="space-y-2">
          <BnToggle :model-value="settings.data.value.server_tokens_off" :label="$t('security.hideVersion')" :description="$t('security.hideVersionHelp')"
            :disabled="savingTokens || agentDown" @update:model-value="setServerTokens" />
          <p v-if="settings.data.value.server_tokens_set_in" class="text-xs text-amber-700 dark:text-amber-400">{{ $t('security.tokensSetIn', { path: settings.data.value.server_tokens_set_in }) }}</p>
        </div>
      </BnCard>
    </div>
  </div>
</template>
