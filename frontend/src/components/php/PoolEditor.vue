<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, X, Eye } from 'lucide-vue-next'
import BnModal from '@/components/ui/BnModal.vue'
import BnInput from '@/components/ui/BnInput.vue'
import BnSelect from '@/components/ui/BnSelect.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnCode from '@/components/ui/BnCode.vue'
import DiffView from '@/components/config/DiffView.vue'
import { api, ApiError } from '@/services/api'
import { useOperation } from '@/composables/useOperation'
import { useToastStore } from '@/stores/toast'
import type { PhpPool, PhpVersion, PoolInput } from '@/types/php'
import type { DiffHunk } from '@/types/discovery'

/**
 * New or managed pool. Saving runs php-fpm -t and a graceful reload on the
 * server, a failure puts the previous file back.
 */
const props = defineProps<{ version: PhpVersion | null; pool: PhpPool | null }>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ saved: [] }>()
const { t } = useI18n()
const toast = useToastStore()
const { operation, polling, track } = useOperation()

const form = ref<PoolInput | null>(null)
const settings = ref<{ key: string; value: string }[]>([])
const errors = ref<Record<string, string>>({})
const preview = ref<{ path: string; content: string; hunks: DiffHunk[] } | null>(null)
const saving = ref(false)
const poolDir = ref('')

watch(open, async (v) => {
  if (!v || !props.version) return
  errors.value = {}
  preview.value = null
  const p = props.pool
  if (p) {
    form.value = {
      name: p.name, user: p.user ?? '', group: p.group ?? '', listen: p.listen ?? '', listen_owner: p.listen_owner, listen_group: p.listen_group,
      listen_mode: p.listen_mode, pm: p.pm ?? 'dynamic', pm_max_children: p.pm_max_children ?? 5, pm_start_servers: p.pm_start_servers,
      pm_min_spare_servers: p.pm_min_spare_servers, pm_max_spare_servers: p.pm_max_spare_servers, pm_max_requests: p.pm_max_requests,
      pm_process_idle_timeout: p.pm_process_idle_timeout, php_settings: { ...p.php_settings },
    }
  } else {
    const d = await api.get<PoolInput & { pool_dir: string }>(`/php/versions/${props.version.id}/pool-defaults`, { name: 'app' })
    poolDir.value = d.pool_dir
    const { pool_dir: _dir, ...rest } = d
    void _dir
    form.value = { ...rest, name: '' }
  }
  settings.value = Object.entries(form.value.php_settings).map(([key, value]) => ({ key, value }))
})

// the socket follows the name until someone types their own
const autoListen = ref(true)
watch(
  () => form.value?.name,
  (name, old) => {
    if (!form.value || props.pool || !autoListen.value || !props.version) return
    const dir = form.value.listen.includes('/') ? form.value.listen.slice(0, form.value.listen.lastIndexOf('/')) : '/run/php'
    if (old !== undefined) form.value.listen = `${dir}/php${props.version.branch}-fpm-${name || 'app'}.sock`
  },
)

const pmOptions = computed(() => ['dynamic', 'ondemand', 'static'].map((v) => ({ value: v, label: t('php.pm.' + v) })))
const isUnix = computed(() => form.value?.listen.startsWith('/') ?? true)

function body() {
  const f = form.value!
  return {
    ...f,
    name: props.pool ? undefined : f.name,
    listen_owner: isUnix.value ? f.listen_owner : null,
    listen_group: isUnix.value ? f.listen_group : null,
    listen_mode: isUnix.value ? f.listen_mode : null,
    php_settings: Object.fromEntries(settings.value.filter((s) => s.key.trim()).map((s) => [s.key.trim(), s.value])),
  }
}

function fail(e: unknown) {
  const err = e as ApiError
  errors.value = err.status === 400 ? err.fieldErrors : { _: err.message }
}

async function showPreview() {
  errors.value = {}
  try {
    preview.value = props.pool
      ? await api.post(`/php/pools/${props.pool.id}/preview`, body())
      : await api.post(`/php/versions/${props.version!.id}/pools/preview`, body())
  } catch (e) {
    fail(e)
  }
}

async function save() {
  saving.value = true
  errors.value = {}
  try {
    const res = props.pool
      ? await api.put<{ operation_id: string | null }>(`/php/pools/${props.pool.id}`, body())
      : await api.post<{ operation_id: string | null }>(`/php/versions/${props.version!.id}/pools`, body())
    if (res.operation_id) {
      const op = await track(res.operation_id)
      if (op.status !== 'succeeded') {
        errors.value = { _: op.error ?? t('php.saveFailed') }
        emit('saved')
        return
      }
    }
    toast.success(t('php.saved', { name: form.value!.name }))
    open.value = false
    emit('saved')
  } catch (e) {
    fail(e)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <BnModal v-model:open="open" :title="pool ? $t('php.editPool', { name: pool.name }) : $t('php.newPool', { branch: version?.branch })" size="xl">
    <div v-if="form" class="space-y-5">
      <div class="grid gap-4 sm:grid-cols-3">
        <BnInput v-model="form.name" :label="$t('common.name')" :help="pool ? undefined : $t('php.nameHelp', { dir: poolDir })" :error="errors.name" :disabled="!!pool" placeholder="shop" mono ltr />
        <BnInput v-model="form.user" :label="$t('php.user')" :help="$t('php.userHelp')" :error="errors.user" mono ltr />
        <BnInput v-model="form.group" :label="$t('php.group')" :error="errors.group" mono ltr />
      </div>

      <section class="space-y-3">
        <h3 class="text-sm font-semibold">{{ $t('php.listen') }}</h3>
        <BnInput v-model="form.listen" :label="$t('php.listenAddress')" :help="$t('php.listenHelp')" :error="errors.listen" mono ltr @input="autoListen = false" />
        <div v-if="isUnix" class="grid gap-4 sm:grid-cols-3">
          <BnInput v-model="form.listen_owner" :label="$t('php.socketOwner')" :error="errors.listen_owner" mono ltr />
          <BnInput v-model="form.listen_group" :label="$t('php.socketGroup')" :help="$t('php.socketGroupHelp')" :error="errors.listen_group" mono ltr />
          <BnInput v-model="form.listen_mode" :label="$t('php.socketMode')" :error="errors.listen_mode" placeholder="0660" mono ltr />
        </div>
      </section>

      <section class="space-y-3">
        <h3 class="text-sm font-semibold">{{ $t('php.processes') }}</h3>
        <div class="grid gap-4 sm:grid-cols-3">
          <BnSelect v-model="form.pm" :label="$t('php.pmLabel')" :options="pmOptions" :help="$t('php.pmHelp.' + form.pm)" :error="errors.pm" />
          <BnInput v-model.number="form.pm_max_children" type="number" :label="$t('php.maxChildren')" :help="$t('php.maxChildrenHelp')" :error="errors.pm_max_children" ltr />
          <BnInput v-model.number="form.pm_max_requests" type="number" :label="$t('php.maxRequests')" :help="$t('php.maxRequestsHelp')" :error="errors.pm_max_requests" ltr />
        </div>
        <div v-if="form.pm === 'dynamic'" class="grid gap-4 sm:grid-cols-3">
          <BnInput v-model.number="form.pm_start_servers" type="number" :label="$t('php.startServers')" :error="errors.pm_start_servers" ltr />
          <BnInput v-model.number="form.pm_min_spare_servers" type="number" :label="$t('php.minSpare')" :error="errors.pm_min_spare_servers" ltr />
          <BnInput v-model.number="form.pm_max_spare_servers" type="number" :label="$t('php.maxSpare')" :error="errors.pm_max_spare_servers" ltr />
        </div>
        <BnInput v-if="form.pm === 'ondemand'" v-model="form.pm_process_idle_timeout" :label="$t('php.idleTimeout')" :error="errors.pm_process_idle_timeout" placeholder="10s" mono ltr class="max-w-xs" />
      </section>

      <section class="space-y-2">
        <div class="flex items-center justify-between">
          <h3 class="text-sm font-semibold">{{ $t('php.settings') }}</h3>
          <BnButton size="sm" variant="ghost" :icon="Plus" @click="settings.push({ key: 'php_admin_value[memory_limit]', value: '' })">{{ $t('php.addSetting') }}</BnButton>
        </div>
        <p class="text-xs text-slate-500">{{ $t('php.settingsHelp') }}</p>
        <p v-if="errors.php_settings" class="text-xs text-red-600">{{ errors.php_settings }}</p>
        <div v-for="(s, i) in settings" :key="i" class="flex items-start gap-2">
          <BnInput v-model="s.key" :aria-label="$t('php.settingKey')" mono ltr class="w-72" />
          <BnInput v-model="s.value" :aria-label="$t('php.settingValue')" :error="errors[`php_settings.${s.key}`]" mono ltr class="flex-1" />
          <BnButton size="sm" variant="ghost" :icon="X" :aria-label="$t('common.delete')" @click="settings.splice(i, 1)" />
        </div>
      </section>

      <template v-if="preview">
        <p class="font-mono text-xs text-slate-500" dir="ltr">{{ preview.path }}</p>
        <DiffView v-if="pool" :hunks="preview.hunks" />
        <BnCode v-else :code="preview.content" max-height="16rem" />
      </template>
      <div v-if="polling && operation" class="text-sm text-slate-600 dark:text-slate-400" role="status">{{ operation.log[operation.log.length - 1]?.message ?? $t('common.running') }}</div>
      <p v-if="errors._" class="whitespace-pre-wrap rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200" role="alert">{{ errors._ }}</p>
    </div>
    <template #footer>
      <BnButton variant="ghost" @click="open = false">{{ $t('common.cancel') }}</BnButton>
      <BnButton :icon="Eye" :disabled="saving || !form" @click="showPreview">{{ $t('common.preview') }}</BnButton>
      <BnButton variant="primary" :loading="saving" :disabled="saving || !form || (!pool && !form.name)" @click="save">{{ $t('php.saveAndReload') }}</BnButton>
    </template>
  </BnModal>
</template>
