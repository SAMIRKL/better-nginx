<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Download } from 'lucide-vue-next'
import BnButton from '@/components/ui/BnButton.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnCheckbox from '@/components/ui/BnCheckbox.vue'
import BnTable from '@/components/ui/BnTable.vue'
import BnEmptyState from '@/components/ui/BnEmptyState.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import { api, ApiError } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { useToastStore } from '@/stores/toast'
import { confidenceTone } from '@/components/config/tones'
import type { ImportCandidate } from '@/types/discovery'

const emit = defineEmits<{ imported: [] }>()
const { t } = useI18n()
const toast = useToastStore()

const { data: candidates, loading, error, run } = useAsync(() => api.get<ImportCandidate[]>('/discovery/servers'))
const selected = ref<Set<string>>(new Set())
const importing = ref(false)

const importable = computed(() => (candidates.value ?? []).filter((c) => c.importable))
const allSelected = computed({
  get: () => importable.value.length > 0 && importable.value.every((c) => selected.value.has(c.key)),
  set: (v: boolean) => {
    selected.value = new Set(v ? importable.value.map((c) => c.key) : [])
  },
})

function toggle(key: string, v: boolean) {
  const next = new Set(selected.value)
  if (v) next.add(key)
  else next.delete(key)
  selected.value = next
}

async function doImport(all: boolean) {
  importing.value = true
  try {
    const res = await api.post<{ imported: unknown[]; skipped: { key: string; reason: string }[] }>(
      '/discovery/import',
      all ? { all: true } : { servers: [...selected.value] },
    )
    toast.success(t('discovery.import.done', { n: res.imported.length }), res.skipped.length ? t('discovery.import.skipped', { n: res.skipped.length }) : undefined)
    selected.value = new Set()
    await run()
    emit('imported')
  } catch (e) {
    toast.error(t('discovery.import.failed'), (e as ApiError).message)
  } finally {
    importing.value = false
  }
}

const name = (c: ImportCandidate) => c.server_names.filter((n) => n && n !== '_').join(', ') || c.file.split('/').pop()
</script>

<template>
  <div>
    <BnSkeleton v-if="loading && !candidates" :lines="5" />
    <BnErrorState v-else-if="error" :error="error" @retry="run" />
    <BnEmptyState v-else-if="!candidates?.length" :title="$t('discovery.import.emptyTitle')" :text="$t('discovery.import.emptyText')" />
    <template v-else>
      <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <p class="max-w-2xl text-sm text-slate-600 dark:text-slate-400">{{ $t('discovery.import.explain') }}</p>
        <div class="flex gap-2">
          <BnButton :disabled="!selected.size || importing" :loading="importing && selected.size > 0" @click="doImport(false)">
            {{ $t('discovery.import.selected', { n: selected.size }) }}
          </BnButton>
          <BnButton variant="primary" :icon="Download" :disabled="!importable.length || importing" :loading="importing && !selected.size" @click="doImport(true)">
            {{ $t('discovery.import.all', { n: importable.length }) }}
          </BnButton>
        </div>
      </div>

      <BnTable>
        <thead>
          <tr>
            <th class="w-8"><BnCheckbox v-model="allSelected" :disabled="!importable.length" :aria-label="$t('common.all')" /></th>
            <th>{{ $t('discovery.import.site') }}</th>
            <th>{{ $t('common.type') }}</th>
            <th>{{ $t('discovery.listen') }}</th>
            <th>{{ $t('discovery.file') }}</th>
            <th>{{ $t('common.status') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="c in candidates" :key="c.key">
            <td>
              <BnCheckbox :model-value="selected.has(c.key)" :disabled="!c.importable" @update:model-value="(v: boolean) => toggle(c.key, v)" />
            </td>
            <td>
              <div class="font-medium text-slate-900 dark:text-slate-100" dir="ltr">{{ name(c) }}</div>
              <div v-if="c.root" class="text-xs text-slate-500" dir="ltr">{{ c.root }}</div>
            </td>
            <td><BnBadge>{{ $t('discovery.types.' + c.type) }}</BnBadge> <BnBadge v-if="c.ssl" tone="info">SSL</BnBadge></td>
            <td class="font-mono text-xs" dir="ltr">{{ c.listen.join(', ') }}</td>
            <td class="font-mono text-xs text-slate-500" dir="ltr">{{ c.file }}:{{ c.line }}</td>
            <td>
              <BnBadge v-if="c.imported_website_id" tone="success">{{ $t('discovery.status.imported') }}</BnBadge>
              <span v-else-if="!c.importable" class="text-xs text-slate-500">{{ c.reason }}</span>
              <span v-else class="flex flex-wrap gap-1">
                <BnBadge v-if="c.confidence" :tone="confidenceTone(c.confidence)">{{ $t('discovery.confidence.' + c.confidence) }}</BnBadge>
                <BnBadge v-if="!c.loaded" tone="warning">{{ $t('discovery.notLoaded') }}</BnBadge>
              </span>
            </td>
          </tr>
        </tbody>
      </BnTable>
    </template>
  </div>
</template>
