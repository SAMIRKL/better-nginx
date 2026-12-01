<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RotateCcw, AlertTriangle } from 'lucide-vue-next'
import BnModal from '@/components/ui/BnModal.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import DiffView from './DiffView.vue'
import { api, ApiError } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { useOperation } from '@/composables/useOperation'
import { useToastStore } from '@/stores/toast'
import { useConfirmStore } from '@/stores/confirm'
import { deploymentTone } from './deploymentTone'
import type { DeploymentDetail } from '@/types/discovery'

const props = defineProps<{ deploymentId: number | null }>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ changed: [] }>()

const { t } = useI18n()
const toast = useToastStore()
const confirm = useConfirmStore()
const { polling, track } = useOperation()
const rollingBack = ref(false)

const { data: d, loading, error, run } = useAsync(
  () => api.get<DeploymentDetail>(`/config/deployments/${props.deploymentId}`),
  { immediate: false },
)

watch(
  () => [open.value, props.deploymentId],
  () => {
    if (open.value && props.deploymentId) run()
  },
  { immediate: true },
)

const restoreBad = computed(() => d.value && ['restored_but_invalid', 'restore_failed'].includes(d.value.restore_status ?? ''))

async function rollback() {
  if (!d.value) return
  const ok = await confirm.ask({
    title: t('config.rollbackTitle', { id: d.value.id }),
    message: t('config.rollbackText', { n: d.value.changes.length }),
    confirmLabel: t('config.rollback'),
    danger: true,
  })
  if (!ok) return
  rollingBack.value = true
  try {
    const ref_ = await api.post<{ operation_id: string; deployment_id: number }>(`/config/deployments/${d.value.id}/rollback`)
    const op = await track(ref_.operation_id)
    if (op.status === 'succeeded') toast.success(t('config.rolledBack'))
    else toast.error(t('config.rollbackFailed'), op.error ?? undefined)
    emit('changed')
  } catch (e) {
    // conflict / nothing to roll back: the api says exactly why, nothing was written
    toast.error(t('config.rollbackFailed'), (e as ApiError).message)
  } finally {
    rollingBack.value = false
  }
}
</script>

<template>
  <BnModal v-model:open="open" :title="d ? `#${d.id} · ${d.summary ?? ''}` : $t('common.loading')" size="xl">
    <BnSkeleton v-if="loading && !d" :lines="8" />
    <BnErrorState v-else-if="error" :error="error" @retry="run" />
    <div v-else-if="d" class="space-y-5 text-sm">
      <div class="flex flex-wrap items-center gap-2">
        <BnBadge :tone="deploymentTone(d.status)" dot>{{ $t('config.status.' + d.status) }}</BnBadge>
        <BnBadge v-if="d.test_only">{{ $t('config.dryRun') }}</BnBadge>
        <BnBadge v-if="d.restore_status && d.restore_status !== 'not_needed'" :tone="restoreBad ? 'danger' : 'warning'">
          {{ $t('config.restore.' + d.restore_status) }}
        </BnBadge>
        <span class="text-xs text-slate-500">
          {{ $t('config.trigger.' + d.trigger) }} · {{ d.user?.name ?? $t('config.system') }} · {{ new Date(d.created_at).toLocaleString() }}
        </span>
        <BnButton
          v-if="d.can_rollback"
          class="ms-auto"
          size="sm"
          :icon="RotateCcw"
          :loading="rollingBack || polling"
          :disabled="rollingBack || polling"
          @click="rollback"
        >
          {{ $t('config.rollback') }}
        </BnButton>
      </div>

      <div v-if="restoreBad" class="flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 p-3 text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300">
        <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
        <p>{{ $t('config.restoreBadExplain.' + d.restore_status) }}</p>
      </div>

      <ul v-if="d.errors.length" class="space-y-1 text-red-700 dark:text-red-400">
        <li v-for="(e, i) in d.errors" :key="i" class="font-mono text-xs" dir="ltr">{{ e }}</li>
      </ul>
      <div v-if="d.conflicts.length">
        <p class="mb-1 font-medium">{{ $t('config.conflictsTitle') }}</p>
        <ul class="font-mono text-xs" dir="ltr"><li v-for="c in d.conflicts" :key="c">{{ c }}</li></ul>
      </div>

      <div v-if="d.test_output">
        <p class="mb-1 text-xs font-medium uppercase tracking-wide text-slate-500">nginx -t</p>
        <pre class="whitespace-pre-wrap rounded-lg bg-slate-50 p-3 font-mono text-xs dark:bg-slate-950" dir="ltr">{{ d.test_output }}</pre>
      </div>
      <div v-if="d.reload_output || d.warnings.length">
        <p class="mb-1 text-xs font-medium uppercase tracking-wide text-slate-500">{{ $t('config.reloadOutput') }}</p>
        <pre class="whitespace-pre-wrap rounded-lg bg-slate-50 p-3 font-mono text-xs dark:bg-slate-950" dir="ltr">{{ [d.reload_output, ...d.warnings].filter(Boolean).join('\n') }}</pre>
      </div>

      <div v-for="c in d.changes" :key="c.path">
        <div class="mb-1.5 flex flex-wrap items-center gap-2">
          <span class="font-mono text-xs font-medium text-slate-900 dark:text-slate-100" dir="ltr">{{ c.path }}</span>
          <BnBadge v-if="!c.existed_before" tone="success">{{ $t('config.newFile') }}</BnBadge>
          <BnBadge v-else-if="!c.exists_after" tone="danger">{{ $t('config.deletedFile') }}</BnBadge>
          <span class="text-xs"><span class="text-green-600">+{{ c.stats.added }}</span> <span class="text-red-600">−{{ c.stats.removed }}</span></span>
        </div>
        <DiffView :hunks="c.hunks" />
      </div>
    </div>
  </BnModal>
</template>
