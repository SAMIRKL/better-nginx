<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { ArrowLeftRight, Plus, Pencil, Trash2, Server, Lock } from 'lucide-vue-next'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnCard from '@/components/ui/BnCard.vue'
import BnTabs from '@/components/ui/BnTabs.vue'
import BnTable from '@/components/ui/BnTable.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnEmptyState from '@/components/ui/BnEmptyState.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import UpstreamEditor from '@/components/proxy/UpstreamEditor.vue'
import { websiteTone } from '@/pages/websites/websiteTone'
import { api, ApiError } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { useOperation } from '@/composables/useOperation'
import { useToastStore } from '@/stores/toast'
import { useConfirmStore } from '@/stores/confirm'
import type { Paginated } from '@/types/api'
import type { Website } from '@/types/website'
import type { Upstream, UpstreamList } from '@/types/proxy'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToastStore()
const confirm = useConfirmStore()
const { track } = useOperation()
const tab = ref(route.query.tab === 'upstreams' ? 'upstreams' : 'hosts')
watch(tab, (v) => router.replace({ query: v === 'upstreams' ? { tab: v } : {} }))

const hosts = useAsync(() => api.get<Paginated<Website>>('/websites', { type: 'proxy', per_page: 100 }))
const ups = useAsync(() => api.get<UpstreamList>('/proxy/upstreams'))
const editorOpen = ref(false)
const editing = ref<Upstream | null>(null)

const tabs = computed(() => [
  { key: 'hosts', label: t('proxy.tabs.hosts') },
  { key: 'upstreams', label: t('proxy.tabs.upstreams') },
])

function edit(u: Upstream | null) {
  editing.value = u
  editorOpen.value = true
}

async function remove(u: Upstream) {
  if (!(await confirm.ask({ title: t('proxy.deleteTitle', { name: u.name }), message: t('proxy.deleteText'), danger: true, confirmLabel: t('common.delete') }))) return
  try {
    const res = await api.delete<{ operation_id: string | null }>(`/proxy/upstreams/${u.id}`)
    if (res.operation_id) {
      const op = await track(res.operation_id)
      if (op.status !== 'succeeded') toast.error(t('proxy.deleteFailed'), op.error ?? undefined)
    }
  } catch (e) {
    toast.error(t('proxy.deleteFailed'), (e as ApiError).message)
  }
  ups.run()
}

function target(w: Website) {
  return w.proxy_target ?? '—'
}
</script>

<template>
  <div>
    <BnPageHeader :title="$t('nav.proxy')" :subtitle="$t('proxy.subtitle')">
      <template #actions>
        <BnButton :icon="Server" @click="edit(null)">{{ $t('proxy.newUpstream') }}</BnButton>
        <BnButton variant="primary" :icon="Plus" @click="$router.push('/websites/new?template=proxy')">{{ $t('proxy.create') }}</BnButton>
      </template>
    </BnPageHeader>

    <BnTabs v-model="tab" :tabs="tabs" />

    <BnCard v-if="tab === 'hosts'" :padded="false">
      <div v-if="hosts.loading.value && !hosts.data.value" class="p-5"><BnSkeleton :lines="5" /></div>
      <div v-else-if="hosts.error.value" class="p-5"><BnErrorState :error="hosts.error.value" @retry="hosts.run" /></div>
      <div v-else-if="!hosts.data.value?.data.length" class="p-5">
        <BnEmptyState :icon="ArrowLeftRight" :title="$t('proxy.emptyTitle')" :text="$t('proxy.emptyText')">
          <BnButton variant="primary" :icon="Plus" @click="$router.push('/websites/new?template=proxy')">{{ $t('proxy.create') }}</BnButton>
        </BnEmptyState>
      </div>
      <BnTable v-else>
        <thead><tr><th>{{ $t('websites.domain') }}</th><th>{{ $t('proxy.target') }}</th><th>{{ $t('common.status') }}</th><th>{{ $t('websites.template') }}</th></tr></thead>
        <tbody>
          <tr v-for="w in hosts.data.value.data" :key="w.id" class="cursor-pointer" @click="$router.push(`/websites/${w.id}`)">
            <td>
              <RouterLink :to="`/websites/${w.id}`" class="inline-flex items-center gap-1.5 font-medium hover:underline focus-visible:underline focus-visible:outline-none" dir="ltr" @click.stop>
                <Lock v-if="w.ssl" class="h-3.5 w-3.5 text-emerald-600" :aria-label="$t('websites.httpsOn')" />{{ w.primary_domain ?? w.name }}
              </RouterLink>
            </td>
            <td class="font-mono text-xs" dir="ltr">{{ target(w) }}</td>
            <td><BnBadge :tone="websiteTone(w.status)" dot>{{ $t('websites.status.' + w.status) }}</BnBadge></td>
            <td class="text-sm text-slate-500">{{ w.template ?? $t('websites.source.imported') }}</td>
          </tr>
        </tbody>
      </BnTable>
    </BnCard>

    <template v-else>
      <BnCard :padded="false">
        <div v-if="ups.loading.value && !ups.data.value" class="p-5"><BnSkeleton :lines="5" /></div>
        <div v-else-if="ups.error.value" class="p-5"><BnErrorState :error="ups.error.value" @retry="ups.run" /></div>
        <div v-else-if="!ups.data.value?.upstreams.length" class="p-5">
          <BnEmptyState :icon="Server" :title="$t('proxy.noUpstreams')" :text="$t('proxy.noUpstreamsText')">
            <BnButton variant="primary" :icon="Plus" @click="edit(null)">{{ $t('proxy.newUpstream') }}</BnButton>
          </BnEmptyState>
        </div>
        <BnTable v-else>
          <thead><tr><th>{{ $t('common.name') }}</th><th>{{ $t('proxy.method') }}</th><th>{{ $t('proxy.servers') }}</th><th>{{ $t('proxy.usedBy') }}</th><th></th></tr></thead>
          <tbody>
            <tr v-for="u in ups.data.value.upstreams" :key="u.id">
              <td>
                <span class="font-mono text-sm font-medium" dir="ltr">{{ u.name }}</span>
                <BnBadge v-if="u.source === 'discovered'" tone="neutral" class="ms-2">{{ $t('proxy.discovered') }}</BnBadge>
              </td>
              <td class="text-sm">{{ $t('proxy.methods.' + u.method) }}</td>
              <td class="font-mono text-xs" dir="ltr">
                <div v-for="s in u.servers" :key="s.address" :class="s.down ? 'text-slate-400 line-through' : ''">
                  {{ s.address }}<span v-if="s.backup" class="text-slate-500"> backup</span><span v-if="s.weight" class="text-slate-500"> ×{{ s.weight }}</span>
                </div>
              </td>
              <td class="text-sm text-slate-500" dir="ltr">{{ u.used_by.join(', ') || '—' }}</td>
              <td class="whitespace-nowrap text-end">
                <template v-if="u.source === 'managed'">
                  <BnButton size="sm" variant="ghost" :icon="Pencil" :aria-label="$t('common.edit')" @click="edit(u)" />
                  <BnButton size="sm" variant="ghost" :icon="Trash2" :aria-label="$t('common.delete')" :disabled="u.used_by.length > 0" :title="u.used_by.length ? $t('proxy.inUse') : undefined" @click="remove(u)" />
                </template>
                <RouterLink v-else-if="u.file" :to="`/config?file=${u.file.id}`" class="text-xs underline">{{ $t('proxy.openFile') }}</RouterLink>
              </td>
            </tr>
          </tbody>
        </BnTable>
      </BnCard>
      <p class="mt-3 text-xs text-slate-500">{{ ups.data.value?.active_health_checks ? $t('proxy.activeChecks') : $t('proxy.passiveOnly') }}</p>
    </template>

    <UpstreamEditor v-model:open="editorOpen" :upstream="editing" :meta="ups.data.value" @saved="ups.run" />
  </div>
</template>
