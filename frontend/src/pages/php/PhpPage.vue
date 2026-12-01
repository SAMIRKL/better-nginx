<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Code2, Plus, Pencil, Trash2, RefreshCcw, RefreshCw, CircleAlert } from 'lucide-vue-next'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnCard from '@/components/ui/BnCard.vue'
import BnTable from '@/components/ui/BnTable.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnEmptyState from '@/components/ui/BnEmptyState.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import PoolEditor from '@/components/php/PoolEditor.vue'
import { api, ApiError } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { useOperation } from '@/composables/useOperation'
import { useToastStore } from '@/stores/toast'
import { useConfirmStore } from '@/stores/confirm'
import type { PhpPool, PhpVersion } from '@/types/php'

const { t } = useI18n()
const toast = useToastStore()
const confirm = useConfirmStore()
const { track } = useOperation()
const { data, loading, error, run } = useAsync(() => api.get<PhpVersion[]>('/php'))
const editorOpen = ref(false)
const editVersion = ref<PhpVersion | null>(null)
const editPool = ref<PhpPool | null>(null)
const busy = ref<string | null>(null)

function edit(v: PhpVersion, p: PhpPool | null) {
  editVersion.value = v
  editPool.value = p
  editorOpen.value = true
}

async function reload(v: PhpVersion) {
  busy.value = 'reload' + v.id
  try {
    const res = await api.post<{ output: string }>(`/php/versions/${v.id}/reload`)
    toast.success(t('php.reloaded', { branch: v.branch }), res.output)
  } catch (e) {
    const err = e as ApiError
    const out = (err.errors as { details?: { output?: string } })?.details?.output
    toast.error(t('php.reloadFailed', { branch: v.branch }), out || err.message)
  } finally {
    busy.value = null
    run()
  }
}

async function refresh() {
  busy.value = 'refresh'
  try {
    await api.post('/php/refresh')
    await run()
  } catch (e) {
    toast.error(t('php.refreshFailed'), (e as ApiError).message)
  } finally {
    busy.value = null
  }
}

async function remove(p: PhpPool) {
  if (!(await confirm.ask({ title: t('php.deleteTitle', { name: p.name }), message: t('php.deleteText'), danger: true, confirmLabel: t('common.delete') }))) return
  try {
    const res = await api.delete<{ operation_id: string | null }>(`/php/pools/${p.id}`)
    if (res.operation_id) {
      const op = await track(res.operation_id)
      if (op.status !== 'succeeded') toast.error(t('php.deleteFailed'), op.error ?? undefined)
    }
  } catch (e) {
    toast.error(t('php.deleteFailed'), (e as ApiError).message)
  }
  run()
}

function pmSummary(p: PhpPool) {
  if (!p.pm) return '—'
  if (p.pm === 'dynamic') return `dynamic ${p.pm_min_spare_servers ?? '?'}–${p.pm_max_spare_servers ?? '?'} / ${p.pm_max_children ?? '?'}`
  return `${p.pm} / ${p.pm_max_children ?? '?'}`
}
</script>

<template>
  <div>
    <BnPageHeader :title="$t('nav.php')" :subtitle="$t('php.subtitle')">
      <template #actions>
        <BnButton :icon="RefreshCw" :loading="busy === 'refresh'" @click="refresh">{{ $t('php.redetect') }}</BnButton>
      </template>
    </BnPageHeader>

    <BnSkeleton v-if="loading && !data" :lines="6" />
    <BnErrorState v-else-if="error" :error="error" @retry="run" />
    <BnCard v-else-if="!data?.length">
      <BnEmptyState :icon="Code2" :title="$t('php.emptyTitle')" :text="$t('php.emptyText')" />
    </BnCard>
    <div v-else class="space-y-6">
      <BnCard v-for="v in data" :key="v.id" :padded="false">
        <div class="flex flex-wrap items-start justify-between gap-3 border-b border-slate-100 p-5 dark:border-slate-800">
          <div>
            <h2 class="text-base font-semibold text-slate-900 dark:text-slate-100">PHP {{ v.branch }} <span class="text-sm font-normal text-slate-500">{{ v.version ?? v.cli_version }}</span></h2>
            <p class="mt-1 font-mono text-xs text-slate-500" dir="ltr">{{ v.fpm_binary ?? v.cli_binary }}<span v-if="v.fpm_service"> · {{ v.fpm_service }}</span></p>
            <div class="mt-2 flex flex-wrap gap-2">
              <BnBadge v-if="!v.fpm_available" tone="neutral">{{ $t('php.cliOnly') }}</BnBadge>
              <BnBadge v-else :tone="v.fpm_status === 'active' ? 'success' : 'warning'" dot>php-fpm {{ v.fpm_status ?? $t('common.unknown') }}</BnBadge>
              <BnBadge tone="neutral">{{ $t('ssl.sitesCount', { n: v.websites_count }) }}</BnBadge>
              <BnBadge tone="neutral">{{ $t('php.extensions', { n: v.extensions.length }) }}</BnBadge>
            </div>
          </div>
          <div v-if="v.fpm_available" class="flex gap-2">
            <BnButton :icon="RefreshCcw" :loading="busy === 'reload' + v.id" :disabled="!!busy" @click="reload(v)">{{ $t('php.reload') }}</BnButton>
            <BnButton variant="primary" :icon="Plus" :disabled="!v.pool_dirs.length" :title="v.pool_dirs.length ? undefined : $t('php.noPoolDir')" @click="edit(v, null)">{{ $t('php.addPool') }}</BnButton>
          </div>
        </div>
        <p v-if="v.fpm_available && !v.pools.length" class="p-5 text-sm text-slate-500">{{ $t('php.noPools') }}</p>
        <BnTable v-else-if="v.pools.length">
          <thead><tr><th>{{ $t('php.pool') }}</th><th>{{ $t('php.listen') }}</th><th>{{ $t('php.pmLabel') }}</th><th>{{ $t('php.runs') }}</th><th></th></tr></thead>
          <tbody>
            <tr v-for="p in v.pools" :key="p.id">
              <td>
                <span class="font-mono text-sm font-medium" dir="ltr">{{ p.name }}</span>
                <BnBadge v-if="!p.managed" tone="neutral" class="ms-2">{{ $t('proxy.discovered') }}</BnBadge>
                <div class="text-xs text-slate-500" dir="ltr">{{ p.user }}:{{ p.group }}</div>
              </td>
              <td class="font-mono text-xs" dir="ltr">
                <span class="inline-flex items-center gap-1">
                  <CircleAlert v-if="p.listener_ok === false" class="h-3.5 w-3.5 text-red-600" :aria-label="$t('websites.form.poolDown')" />{{ p.listen }}
                </span>
                <div v-if="p.listen_type === 'unix'" class="text-slate-500">{{ p.listen_owner }}:{{ p.listen_group }} {{ p.listen_mode }}</div>
              </td>
              <td class="font-mono text-xs" dir="ltr">{{ pmSummary(p) }}</td>
              <td class="text-sm text-slate-600 dark:text-slate-400" dir="ltr">
                <RouterLink v-for="w in p.websites ?? []" :key="w.id" :to="`/websites/${w.id}`" class="me-2 hover:underline">{{ w.primary_domain ?? w.name }}</RouterLink>
                <span v-if="!p.websites?.length">—</span>
              </td>
              <td class="whitespace-nowrap text-end">
                <template v-if="p.managed">
                  <BnButton size="sm" variant="ghost" :icon="Pencil" :aria-label="$t('common.edit')" @click="edit(v, p)" />
                  <BnButton size="sm" variant="ghost" :icon="Trash2" :aria-label="$t('common.delete')" :disabled="!!p.websites?.length" :title="p.websites?.length ? $t('php.inUse') : undefined" @click="remove(p)" />
                </template>
                <RouterLink v-else-if="p.file_id" :to="`/config?file=${p.file_id}`" class="text-xs underline">{{ $t('proxy.openFile') }}</RouterLink>
              </td>
            </tr>
          </tbody>
        </BnTable>
      </BnCard>
    </div>

    <PoolEditor v-model:open="editorOpen" :version="editVersion" :pool="editPool" @saved="run" />
  </div>
</template>
