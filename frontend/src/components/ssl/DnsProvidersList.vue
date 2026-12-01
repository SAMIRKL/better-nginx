<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, Trash2, Cloud } from 'lucide-vue-next'
import BnCard from '@/components/ui/BnCard.vue'
import BnTable from '@/components/ui/BnTable.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnInput from '@/components/ui/BnInput.vue'
import BnModal from '@/components/ui/BnModal.vue'
import BnSkeleton from '@/components/ui/BnSkeleton.vue'
import BnEmptyState from '@/components/ui/BnEmptyState.vue'
import BnErrorState from '@/components/ui/BnErrorState.vue'
import { api, ApiError } from '@/services/api'
import { useAsync } from '@/composables/useAsync'
import { useToastStore } from '@/stores/toast'
import { useConfirmStore } from '@/stores/confirm'
import type { DnsProvider } from '@/types/ssl'

const { t } = useI18n()
const toast = useToastStore()
const confirm = useConfirmStore()
const { data, loading, error, run } = useAsync(() => api.get<DnsProvider[]>('/ssl/dns-providers'))

const addOpen = ref(false)
const form = ref({ name: 'Cloudflare', api_token: '', zone_id: '', test_domain: '' })
const errors = ref<Record<string, string>>({})
const saving = ref(false)

function openAdd() {
  form.value = { name: 'Cloudflare', api_token: '', zone_id: '', test_domain: '' }
  errors.value = {}
  addOpen.value = true
}

async function save() {
  saving.value = true
  errors.value = {}
  try {
    await api.post('/ssl/dns-providers', {
      name: form.value.name,
      driver: 'cloudflare',
      api_token: form.value.api_token,
      zone_id: form.value.zone_id || undefined,
      test_domain: form.value.test_domain || undefined,
    })
    addOpen.value = false
    toast.success(t('ssl.dns.added'))
    run()
  } catch (e) {
    const err = e as ApiError
    errors.value = err.status === 400 ? err.fieldErrors : { api_token: err.message }
  } finally {
    saving.value = false
  }
}

async function remove(p: DnsProvider) {
  if (!(await confirm.ask({ title: t('ssl.dns.deleteTitle', { name: p.name }), message: t('ssl.dns.deleteText'), danger: true, confirmLabel: t('common.delete') }))) return
  try {
    await api.delete(`/ssl/dns-providers/${p.id}`)
    run()
  } catch (e) {
    toast.error(t('ssl.dns.deleteFailed'), (e as ApiError).message)
  }
}
</script>

<template>
  <BnCard :padded="false" :title="$t('ssl.dns.title')" :subtitle="$t('ssl.dns.subtitle')">
    <template #actions>
      <BnButton size="sm" :icon="Plus" @click="openAdd">{{ $t('ssl.dns.add') }}</BnButton>
    </template>
    <div v-if="loading && !data" class="p-5"><BnSkeleton :lines="3" /></div>
    <div v-else-if="error" class="p-5"><BnErrorState :error="error" @retry="run" /></div>
    <div v-else-if="!data?.length" class="p-5">
      <BnEmptyState :icon="Cloud" :title="$t('ssl.dns.emptyTitle')" :text="$t('ssl.dns.emptyText')" />
    </div>
    <BnTable v-else>
      <thead><tr><th>{{ $t('common.name') }}</th><th>{{ $t('ssl.dns.driver') }}</th><th>{{ $t('ssl.dns.zone') }}</th><th>{{ $t('ssl.dns.usedBy') }}</th><th></th></tr></thead>
      <tbody>
        <tr v-for="p in data" :key="p.id">
          <td class="font-medium">{{ p.name }}</td>
          <td class="text-sm">Cloudflare</td>
          <td class="font-mono text-xs text-slate-500" dir="ltr">{{ p.zone_id ?? $t('ssl.dns.zoneAuto') }}</td>
          <td class="text-sm text-slate-500">{{ $t('ssl.certificatesCount', { n: p.certificates }) }}</td>
          <td class="text-end"><BnButton size="sm" variant="ghost" :icon="Trash2" :aria-label="$t('common.delete')" @click="remove(p)" /></td>
        </tr>
      </tbody>
    </BnTable>

    <BnModal v-model:open="addOpen" :title="$t('ssl.dns.add')" size="md">
      <div class="space-y-4">
        <p class="text-sm text-slate-600 dark:text-slate-400">{{ $t('ssl.dns.tokenExplain') }}</p>
        <BnInput v-model="form.name" :label="$t('common.name')" :error="errors.name" />
        <BnInput v-model="form.api_token" type="password" :label="$t('ssl.dns.token')" :error="errors.api_token" autocomplete="off" mono ltr />
        <BnInput v-model="form.zone_id" :label="$t('ssl.dns.zoneId')" :help="$t('ssl.dns.zoneIdHelp')" :error="errors.zone_id" mono ltr />
        <BnInput v-model="form.test_domain" :label="$t('ssl.dns.testDomain')" :help="$t('ssl.dns.testDomainHelp')" :error="errors.test_domain" placeholder="example.com" mono ltr />
      </div>
      <template #footer>
        <BnButton variant="ghost" @click="addOpen = false">{{ $t('common.cancel') }}</BnButton>
        <BnButton variant="primary" :loading="saving" :disabled="!form.api_token || saving" @click="save">{{ $t('ssl.dns.verifyAndSave') }}</BnButton>
      </template>
    </BnModal>
  </BnCard>
</template>
