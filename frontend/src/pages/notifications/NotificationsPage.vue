<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Bell, CheckCheck, Trash2, Check, ArrowUpRight } from 'lucide-vue-next'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnCard from '@/components/ui/BnCard.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnSelect from '@/components/ui/BnSelect.vue'
import BnTabs from '@/components/ui/BnTabs.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import BnEmptyState from '@/components/ui/BnEmptyState.vue'
import NotificationLevel from '@/components/notifications/NotificationLevel.vue'
import { api, ApiError } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { useToastStore } from '@/stores/toast'
import { useSystemStore } from '@/stores/system'
import type { NotificationList, PanelNotification } from '@/types/monitoring'

const { t } = useI18n()
const toast = useToastStore()
const system = useSystemStore()

const show = ref<'unread' | 'all'>('unread')
const level = ref<string>('')
const category = ref<string>('')
const page = ref(1)

const list = useAsync(() =>
  api.get<NotificationList>('/notifications', {
    page: page.value,
    unread: show.value === 'unread' ? 1 : undefined,
    level: level.value || undefined,
    category: category.value || undefined,
  }),
)
watch([show, level, category], () => {
  page.value = 1
  list.run()
})
watch(page, () => list.run())

const tabs = computed(() => [
  { key: 'unread', label: t('notifications.unread'), count: list.data.value?.unread },
  { key: 'all', label: t('common.all') },
])
const levels = computed(() => [{ value: '', label: t('notifications.anyLevel') }, ...['critical', 'error', 'warning', 'info'].map((l) => ({ value: l, label: t('notifications.levels.' + l) }))])
const categories = computed(() => [{ value: '', label: t('notifications.anyCategory') }, ...(list.data.value?.categories ?? []).map((c) => ({ value: c, label: c }))])

// where the thing the notification is about lives
function link(n: PanelNotification): string | null {
  const c = n.context as Record<string, number | string | undefined>
  if (c.certificate_id) return `/ssl/${c.certificate_id}`
  if (c.website_id) return `/websites/${c.website_id}`
  if (c.run_id) return '/discovery'
  if (c.deployment_id) return '/config?tab=deployments'
  if (c.backup_id) return '/backups'
  if (n.category === 'monitoring') return '/monitoring'
  if (n.category === 'updates') return '/updates'
  return null
}

const busy = ref<string | null>(null)
async function act(key: string, fn: () => Promise<unknown>) {
  busy.value = key
  try {
    await fn()
    await list.run()
    system.refresh()
  } catch (e) {
    toast.error(t('common.somethingWrong'), (e as ApiError).message)
  } finally {
    busy.value = null
  }
}
const markRead = (n: PanelNotification) => act(`read-${n.id}`, () => api.post('/notifications/read', { ids: [n.id] }))
const markAll = () => act('all', () => api.post('/notifications/read'))
const remove = (n: PanelNotification) => act(`del-${n.id}`, () => api.delete(`/notifications/${n.id}`))
const clearRead = () => act('clear', () => api.delete('/notifications/read'))
</script>

<template>
  <div>
    <BnPageHeader :title="$t('notifications.title')" :subtitle="$t('notifications.subtitle')" :crumbs="[{ label: $t('nav.dashboard'), to: '/' }, { label: $t('notifications.title') }]">
      <template #actions>
        <BnButton size="sm" :icon="CheckCheck" :loading="busy === 'all'" :disabled="!list.data.value?.unread" @click="markAll">{{ $t('notifications.markAll') }}</BnButton>
        <BnButton size="sm" variant="ghost" :icon="Trash2" :loading="busy === 'clear'" @click="clearRead">{{ $t('notifications.clearRead') }}</BnButton>
      </template>
    </BnPageHeader>

    <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
      <BnTabs v-model="show" :tabs="tabs" />
      <div class="flex gap-2">
        <div class="w-40"><BnSelect v-model="level" :options="levels" :aria-label="$t('notifications.level')" /></div>
        <div class="w-44"><BnSelect v-model="category" :options="categories" :aria-label="$t('notifications.category')" /></div>
      </div>
    </div>

    <BnErrorState v-if="list.error.value" :error="list.error.value" @retry="list.run()" />
    <BnSkeleton v-else-if="list.loading.value && !list.data.value" class="h-64" />
    <BnEmptyState
      v-else-if="list.data.value && !list.data.value.notifications.data.length"
      :icon="Bell"
      :title="show === 'unread' ? $t('notifications.noneUnread') : $t('notifications.none')"
      :text="$t('notifications.noneText')"
    />
    <BnCard v-else-if="list.data.value" :padded="false">
      <ul class="divide-y divide-slate-100 dark:divide-slate-800">
        <li v-for="n in list.data.value.notifications.data" :key="n.id" class="flex flex-wrap items-start gap-3 p-4" :class="n.read ? 'opacity-75' : ''">
          <span v-if="!n.read" class="mt-2 size-2 shrink-0 rounded-full bg-sky-500" :aria-label="$t('notifications.unreadDot')" />
          <span v-else class="mt-2 size-2 shrink-0" aria-hidden="true" />
          <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-center gap-2">
              <NotificationLevel :level="n.level" />
              <span v-if="n.category" class="text-xs text-slate-500">{{ n.category }}</span>
              <time class="text-xs text-slate-500" :datetime="n.created_at">{{ new Date(n.created_at).toLocaleString() }}</time>
            </div>
            <p class="mt-1 text-sm font-medium break-words">{{ n.title }}</p>
            <p v-if="n.message" class="mt-0.5 text-sm break-words whitespace-pre-line text-slate-600 dark:text-slate-400">{{ n.message }}</p>
          </div>
          <div class="flex shrink-0 items-center gap-1">
            <RouterLink v-if="link(n)" :to="link(n)!" class="inline-flex items-center gap-1 rounded-lg px-2 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800">
              {{ $t('notifications.open') }}<ArrowUpRight class="size-3.5 rtl:-scale-x-100" aria-hidden="true" />
            </RouterLink>
            <BnButton v-if="!n.read" size="sm" variant="ghost" :icon="Check" :loading="busy === `read-${n.id}`" @click="markRead(n)">{{ $t('notifications.markRead') }}</BnButton>
            <BnButton size="sm" variant="ghost" :icon="Trash2" :loading="busy === `del-${n.id}`" :aria-label="$t('common.delete')" @click="remove(n)" />
          </div>
        </li>
      </ul>
      <div v-if="list.data.value.notifications.last_page > 1" class="flex items-center justify-between border-t border-slate-100 p-4 text-sm dark:border-slate-800">
        <span class="text-slate-500">{{ $t('config.pageOf', { page: list.data.value.notifications.current_page, total: list.data.value.notifications.last_page }) }}</span>
        <div class="flex gap-2">
          <BnButton size="sm" :disabled="page <= 1" @click="page--">{{ $t('common.back') }}</BnButton>
          <BnButton size="sm" :disabled="page >= list.data.value.notifications.last_page" @click="page++">{{ $t('common.next') }}</BnButton>
        </div>
      </div>
    </BnCard>
  </div>
</template>
