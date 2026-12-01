<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RefreshCw, Play, Square, RotateCw, RefreshCcw, Server } from 'lucide-vue-next'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnCard from '@/components/ui/BnCard.vue'
import BnTable from '@/components/ui/BnTable.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnEmptyState from '@/components/ui/BnEmptyState.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import { api, ApiError } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { useNginxActions } from '@/composables/useNginxActions'
import { useToastStore } from '@/stores/toast'
import { useConfirmStore } from '@/stores/confirm'
import type { ServiceList, ServiceUnit } from '@/types/services'

const { t } = useI18n()
const toast = useToastStore()
const confirm = useConfirmStore()
const nginx = useNginxActions()
const { data, loading, error, run } = useAsync(() => api.get<ServiceList>('/services'))
const busy = ref<string | null>(null)

const icons = { start: Play, stop: Square, restart: RotateCw, reload: RefreshCcw }

function tone(u: ServiceUnit) {
  if (u.active_state === 'active') return 'success'
  if (u.active_state === 'failed') return 'danger'
  if (u.active_state === 'activating' || u.active_state === 'reloading') return 'info'
  return 'neutral'
}

async function act(u: ServiceUnit, action: ServiceUnit['actions'][number]) {
  if (action === 'stop' || action === 'restart') {
    const message = u.websites ? t('services.affects', { n: u.websites }) : t('services.confirmText')
    const ok = await confirm.ask({ title: t('services.confirmTitle', { action: t('services.actions.' + action), unit: u.unit }), message, danger: action === 'stop', confirmLabel: t('services.actions.' + action) })
    if (!ok) return
  }
  busy.value = u.unit + action
  try {
    const res = await api.post<{ state: string }>(`/services/${encodeURIComponent(u.unit)}/${action}`)
    toast.success(t('services.done', { unit: u.unit, state: res.state }))
  } catch (e) {
    const err = e as ApiError
    const out = (err.errors as { details?: { output?: string } })?.details?.output
    toast.error(t('services.failed', { unit: u.unit }), out || err.message)
  } finally {
    busy.value = null
    run()
  }
}
</script>

<template>
  <div>
    <BnPageHeader :title="$t('nav.services')" :subtitle="$t('services.subtitle')">
      <template #actions>
        <BnButton :icon="RefreshCw" :loading="loading" @click="run">{{ $t('common.refresh') }}</BnButton>
      </template>
    </BnPageHeader>

    <BnSkeleton v-if="loading && !data" :lines="6" />
    <BnErrorState v-else-if="error" :error="error" @retry="run" />
    <template v-else-if="data">
      <BnCard v-if="!data.available">
        <BnEmptyState :icon="Server" :title="$t('services.noSystemdTitle')" :text="$t('services.noSystemdText')">
          <BnButton @click="$router.push('/php')">{{ $t('nav.php') }}</BnButton>
        </BnEmptyState>
      </BnCard>
      <BnCard v-else :padded="false">
        <p v-if="!data.units.length" class="p-5 text-sm text-slate-500">{{ $t('services.none') }}</p>
        <BnTable v-else>
          <thead><tr><th>{{ $t('services.unit') }}</th><th>{{ $t('common.status') }}</th><th>{{ $t('services.usedBy') }}</th><th class="text-end">{{ $t('common.actions') }}</th></tr></thead>
          <tbody>
            <tr v-for="u in data.units" :key="u.unit">
              <td>
                <div class="font-mono text-sm font-medium" dir="ltr">{{ u.unit }}</div>
                <div class="text-xs text-slate-500">{{ $t('services.kinds.' + u.kind) }}<span v-if="u.main_pid"> · PID {{ u.main_pid }}</span><span v-if="u.unit_file_state"> · {{ u.unit_file_state }}</span></div>
              </td>
              <td><BnBadge :tone="tone(u)" dot>{{ u.active_state }}<span v-if="u.sub_state && u.sub_state !== u.active_state"> ({{ u.sub_state }})</span></BnBadge></td>
              <td class="text-sm text-slate-600 dark:text-slate-400">
                <template v-if="u.php_version">PHP {{ u.php_version.branch }} · {{ $t('ssl.sitesCount', { n: u.websites }) }}</template>
                <template v-else-if="u.kind === 'nginx'">{{ $t('services.allSites') }}</template>
                <template v-else>—</template>
              </td>
              <td class="whitespace-nowrap text-end">
                <template v-if="u.kind === 'nginx'">
                  <BnButton size="sm" variant="ghost" :icon="RefreshCcw" :loading="nginx.busy.value === 'reload'" @click="nginx.run('reload').then(run)">{{ $t('nginx.reload') }}</BnButton>
                  <BnButton size="sm" variant="ghost" :icon="RotateCw" :loading="nginx.busy.value === 'restart'" @click="nginx.run('restart').then(run)">{{ $t('nginx.restart') }}</BnButton>
                </template>
                <template v-else-if="u.actions.length">
                  <BnButton v-for="a in u.actions.filter((x) => (u.active_state === 'active' ? x !== 'start' : x === 'start' || x === 'restart'))" :key="a" size="sm" variant="ghost"
                    :icon="icons[a]" :loading="busy === u.unit + a" :disabled="!!busy" @click="act(u, a)">{{ $t('services.actions.' + a) }}</BnButton>
                </template>
                <span v-else class="text-xs text-slate-500" :title="u.note ?? undefined">{{ u.note }}</span>
              </td>
            </tr>
          </tbody>
        </BnTable>
      </BnCard>
    </template>
  </div>
</template>
