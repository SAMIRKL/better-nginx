<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { RefreshCw, RotateCw, Trash2, ChevronDown } from 'lucide-vue-next'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnCard from '@/components/ui/BnCard.vue'
import BnBadge from '@/components/ui/BnBadge.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnToggle from '@/components/ui/BnToggle.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import { certificateTone } from '@/components/ssl/sslTone'
import { api, ApiError } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { useOperation } from '@/composables/useOperation'
import { useToastStore } from '@/stores/toast'
import { useConfirmStore } from '@/stores/confirm'
import type { CertificateDetail } from '@/types/ssl'

const route = useRoute()
const router = useRouter()
const { t } = useI18n()
const toast = useToastStore()
const confirm = useConfirmStore()
const id = computed(() => Number(route.params.id))
const { data: c, loading, error, run } = useAsync(() => api.get<CertificateDetail>(`/ssl/certificates/${id.value}`))
const { operation, polling, track } = useOperation()
const busy = ref<string | null>(null)
const openEvent = ref<number | null>(null)

const title = computed(() => c.value?.domains[0] ?? c.value?.name ?? '')
const sourceLabel = computed(() => (c.value?.certbot ? 'certbot' : c.value ? t('ssl.source.' + c.value.source) : ''))

async function renew() {
  busy.value = 'renew'
  try {
    const res = await api.post<{ operation_id: string }>(`/ssl/certificates/${id.value}/renew`)
    const op = await track(res.operation_id)
    if (op.status === 'succeeded') toast.success(t('ssl.renewed'))
    else toast.error(t('ssl.renewFailed'), op.error ?? undefined)
  } catch (e) {
    toast.error(t('ssl.renewFailed'), (e as ApiError).message)
  } finally {
    busy.value = null
    run()
  }
}

async function recheck() {
  busy.value = 'recheck'
  try {
    await api.post(`/ssl/certificates/${id.value}/recheck`)
    await run()
  } catch (e) {
    toast.error(t('ssl.recheckFailed'), (e as ApiError).message)
  } finally {
    busy.value = null
  }
}

async function setAutoRenew(v: boolean) {
  try {
    await api.put(`/ssl/certificates/${id.value}`, { auto_renew: v })
    run()
  } catch (e) {
    toast.error(t('ssl.updateFailed'), (e as ApiError).message)
  }
}

async function remove() {
  if (!c.value) return
  const ok = await confirm.ask({
    title: t('ssl.deleteTitle', { name: title.value }),
    message: c.value.managed ? t('ssl.deleteManaged') : t('ssl.deleteListed'),
    danger: true,
    confirmLabel: t('common.delete'),
    requireText: c.value.managed ? title.value : undefined,
  })
  if (!ok) return
  try {
    await api.delete(`/ssl/certificates/${id.value}`)
    toast.success(t('ssl.deleted'))
    router.push('/ssl')
  } catch (e) {
    toast.error(t('ssl.deleteFailed'), (e as ApiError).message)
  }
}

const fmt = (d: string | null) => (d ? new Date(d).toLocaleString() : '—')
</script>

<template>
  <div>
    <BnPageHeader :title="title || $t('nav.ssl')" :crumbs="[{ label: $t('nav.ssl'), to: '/ssl' }]">
      <template v-if="c" #actions>
        <BnButton :icon="RefreshCw" :loading="busy === 'recheck'" :disabled="!!busy || !c.cert_path" @click="recheck">{{ $t('ssl.recheck') }}</BnButton>
        <BnButton v-if="c.can_renew" variant="primary" :icon="RotateCw" :loading="busy === 'renew'" :disabled="!!busy" @click="renew">{{ $t('ssl.renewNow') }}</BnButton>
        <BnButton variant="danger" :icon="Trash2" :disabled="!!busy || c.websites.length > 0" :title="c.websites.length ? $t('ssl.inUse') : undefined" @click="remove">{{ $t('common.delete') }}</BnButton>
      </template>
    </BnPageHeader>

    <BnSkeleton v-if="loading && !c" :lines="8" />
    <BnErrorState v-else-if="error" :error="error" @retry="run" />
    <div v-else-if="c" class="space-y-6">
      <div v-if="polling && operation" class="rounded-xl border border-sky-200 bg-sky-50 p-3 text-sm text-sky-900 dark:border-sky-900 dark:bg-sky-950 dark:text-sky-200" role="status">
        {{ operation.log[operation.log.length - 1]?.message ?? $t('ssl.renewing') }}
      </div>
      <div v-if="c.last_error" class="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200" role="alert">{{ c.last_error }}</div>
      <p v-if="c.certbot" class="rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm text-slate-700 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300">{{ $t('ssl.certbotNote') }}</p>

      <div class="grid gap-6 lg:grid-cols-2">
        <BnCard :title="$t('ssl.certificate')">
          <dl class="grid gap-3 text-sm">
            <div><dt class="text-xs text-slate-500">{{ $t('common.status') }}</dt><dd><BnBadge :tone="certificateTone(c.status)" dot>{{ $t('ssl.status.' + c.status) }}</BnBadge></dd></div>
            <div><dt class="text-xs text-slate-500">{{ $t('ssl.domains') }}</dt><dd dir="ltr" class="flex flex-wrap gap-1"><span v-for="d in c.domains" :key="d" class="font-mono text-xs">{{ d }}</span></dd></div>
            <div><dt class="text-xs text-slate-500">{{ $t('ssl.validity') }}</dt>
              <dd>{{ fmt(c.not_before) }} → {{ fmt(c.not_after) }}<span v-if="c.days_left !== null" class="ms-1 text-xs text-slate-500">· {{ $t('ssl.daysLeft', { n: c.days_left }) }}</span></dd></div>
            <div><dt class="text-xs text-slate-500">{{ $t('ssl.issuer') }}</dt><dd dir="ltr" class="text-start">{{ c.issuer ?? '—' }}</dd></div>
            <div><dt class="text-xs text-slate-500">{{ $t('ssl.keyType') }}</dt><dd>{{ c.key_type ?? '—' }}</dd></div>
            <div v-if="c.serial"><dt class="text-xs text-slate-500">{{ $t('ssl.serial') }}</dt><dd class="break-all font-mono text-xs" dir="ltr">{{ c.serial }}</dd></div>
            <div v-if="c.fingerprint_sha256"><dt class="text-xs text-slate-500">SHA-256</dt><dd class="break-all font-mono text-xs" dir="ltr">{{ c.fingerprint_sha256 }}</dd></div>
          </dl>
        </BnCard>

        <BnCard :title="$t('ssl.management')">
          <dl class="grid gap-3 text-sm">
            <div><dt class="text-xs text-slate-500">{{ $t('ssl.sourceLabel') }}</dt><dd>{{ sourceLabel }}</dd></div>
            <div v-if="c.can_renew">
              <BnToggle :model-value="c.auto_renew" :label="$t('ssl.autoRenew')" :description="$t('ssl.autoRenewHelp')" @update:model-value="setAutoRenew" />
            </div>
            <div v-if="c.challenge"><dt class="text-xs text-slate-500">{{ $t('ssl.challenge') }}</dt><dd>{{ c.challenge }}<span v-if="c.dns_provider"> · {{ c.dns_provider.name }}</span></dd></div>
            <div v-if="c.acme_directory"><dt class="text-xs text-slate-500">{{ $t('ssl.ca') }}</dt><dd class="break-all font-mono text-xs" dir="ltr">{{ c.acme_directory }}</dd></div>
            <div v-if="c.acme_email"><dt class="text-xs text-slate-500">{{ $t('ssl.email') }}</dt><dd dir="ltr" class="text-start">{{ c.acme_email }}</dd></div>
            <div><dt class="text-xs text-slate-500">{{ $t('ssl.lastRenewed') }}</dt><dd>{{ fmt(c.last_renewed_at) }}</dd></div>
            <div v-if="c.cert_path"><dt class="text-xs text-slate-500">{{ $t('ssl.files') }}</dt>
              <dd class="space-y-0.5 font-mono text-xs" dir="ltr"><div>{{ c.cert_path }}</div><div>{{ c.key_path }}</div><div v-if="c.chain_path">{{ c.chain_path }}</div></dd></div>
          </dl>
        </BnCard>
      </div>

      <BnCard :title="$t('ssl.usedBy')" :padded="false">
        <p v-if="!c.websites.length" class="p-5 text-sm text-slate-500">{{ $t('ssl.notUsed') }}</p>
        <ul v-else class="divide-y divide-slate-100 dark:divide-slate-800">
          <li v-for="w in c.websites" :key="w.id" class="flex items-center justify-between gap-3 px-5 py-3 text-sm">
            <RouterLink :to="`/websites/${w.id}`" class="font-medium hover:underline" dir="ltr">{{ w.primary_domain ?? w.name }}</RouterLink>
            <span class="text-xs text-slate-500">{{ w.https_redirect ? $t('ssl.redirecting') : $t('ssl.httpAndHttps') }}</span>
          </li>
        </ul>
      </BnCard>

      <BnCard :title="$t('ssl.history')" :padded="false">
        <p v-if="!c.events.length" class="p-5 text-sm text-slate-500">{{ $t('ssl.noHistory') }}</p>
        <ul v-else class="divide-y divide-slate-100 dark:divide-slate-800">
          <li v-for="e in c.events" :key="e.id" class="px-5 py-3 text-sm">
            <button type="button" class="flex w-full items-center gap-3 text-start" :aria-expanded="openEvent === e.id" :disabled="!e.log.length" @click="openEvent = openEvent === e.id ? null : e.id">
              <BnBadge :tone="e.status === 'success' ? 'success' : 'danger'">{{ $t('ssl.action.' + e.action) }}</BnBadge>
              <span class="min-w-0 flex-1 truncate">{{ e.message }}</span>
              <span class="shrink-0 text-xs text-slate-500">{{ fmt(e.created_at) }}</span>
              <ChevronDown v-if="e.log.length" class="h-4 w-4 shrink-0 transition-transform" :class="openEvent === e.id ? 'rotate-180' : ''" />
            </button>
            <pre v-if="openEvent === e.id" class="mt-2 max-h-64 overflow-auto rounded-lg bg-slate-950 p-3 text-xs text-slate-100" dir="ltr">{{ e.log.join('\n') }}</pre>
          </li>
        </ul>
      </BnCard>
    </div>
  </div>
</template>
