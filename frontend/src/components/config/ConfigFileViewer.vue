<script setup lang="ts">
import { computed, watch } from 'vue'
import { Lock, Link2 } from 'lucide-vue-next'
import BnModal from '@/components/ui/BnModal.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import { api } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import type { ConfigFile } from '@/types/discovery'
import { confidenceTone, ownershipTone } from './tones'

const props = defineProps<{ fileId: number | null }>()
const open = defineModel<boolean>('open', { default: false })

const { data: file, loading, error, run } = useAsync(
  () => api.get<ConfigFile>(`/config/files/${props.fileId}`),
  { immediate: false },
)

watch(
  () => [open.value, props.fileId],
  () => {
    if (open.value && props.fileId) run()
  },
  { immediate: true },
)

// line numbers + error markers, rendered as plain text (never v-html)
const lines = computed(() => {
  const content = file.value?.content ?? ''
  const errLines = new Set((file.value?.parse_errors ?? []).map((e) => e.line))
  return content.split('\n').map((text, i) => ({ n: i + 1, text, error: errLines.has(i + 1) }))
})
</script>

<template>
  <BnModal v-model:open="open" :title="file?.path ?? $t('common.loading')" size="xl">
    <BnSkeleton v-if="loading && !file" :lines="8" />
    <BnErrorState v-else-if="error" :error="error" @retry="run" />
    <div v-else-if="file" class="space-y-4">
      <div class="flex flex-wrap items-center gap-2 text-xs">
        <BnBadge :tone="ownershipTone(file.ownership)">{{ $t('discovery.ownership.' + file.ownership) }}</BnBadge>
        <BnBadge>{{ $t('discovery.roles.' + file.role) }}</BnBadge>
        <BnBadge v-if="file.parse_status" :tone="confidenceTone(file.parse_status)">{{ $t('discovery.confidence.' + file.parse_status) }}</BnBadge>
        <BnBadge v-if="!file.is_enabled" tone="warning">{{ $t('discovery.notLoaded') }}</BnBadge>
        <span v-if="file.is_symlink && file.real_path" class="inline-flex items-center gap-1 text-slate-500" dir="ltr">
          <Link2 class="h-3.5 w-3.5" /> {{ file.real_path }}
        </span>
      </div>

      <p v-if="!file.writable" class="flex items-start gap-2 rounded-lg bg-slate-50 p-3 text-xs text-slate-600 dark:bg-slate-800/60 dark:text-slate-300">
        <Lock class="mt-0.5 h-3.5 w-3.5 shrink-0" />
        {{ $t('discovery.readOnlyExplain') }}
      </p>

      <ul v-if="file.parse_errors?.length" class="space-y-1 text-xs text-red-600">
        <li v-for="(e, i) in file.parse_errors" :key="i" dir="ltr">line {{ e.line }}:{{ e.column }} — {{ e.message }}</li>
      </ul>
      <ul v-if="file.analysis?.warnings?.length" class="space-y-1 text-xs text-amber-700 dark:text-amber-400">
        <li v-for="(w, i) in file.analysis.warnings" :key="i">{{ w }}</li>
      </ul>

      <div class="scrollbar-thin max-h-[60vh] overflow-auto rounded-lg border border-slate-200 bg-slate-50 font-mono text-xs dark:border-slate-800 dark:bg-slate-950" dir="ltr">
        <table class="w-full border-collapse">
          <tbody>
            <tr v-for="l in lines" :key="l.n" :class="l.error ? 'bg-red-50 dark:bg-red-950/40' : ''">
              <td class="w-10 select-none px-2 text-end align-top text-slate-400">{{ l.n }}</td>
              <td class="whitespace-pre px-2 text-slate-800 dark:text-slate-200">{{ l.text }}</td>
            </tr>
          </tbody>
        </table>
      </div>

      <p v-if="file.websites?.length" class="text-xs text-slate-500">
        {{ $t('discovery.usedBy') }}: {{ file.websites.map((w) => w.name).join(', ') }}
      </p>
    </div>
  </BnModal>
</template>
