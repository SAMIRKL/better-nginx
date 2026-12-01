<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, X, Eye } from 'lucide-vue-next'
import BnModal from '@/components/ui/BnModal.vue'
import BnInput from '@/components/ui/BnInput.vue'
import BnSelect from '@/components/ui/BnSelect.vue'
import BnCheckbox from '@/components/ui/BnCheckbox.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnCode from '@/components/ui/BnCode.vue'
import { api, ApiError } from '@/services/api'
import { useOperation } from '@/composables/useOperation'
import { useToastStore } from '@/stores/toast'
import type { Upstream, UpstreamList, UpstreamServer } from '@/types/proxy'

/**
 * Create / edit one upstream. Saving deploys it straight away (nginx -t, reload,
 * rollback on failure), the preview shows the exact file first.
 */
const props = defineProps<{ upstream: Upstream | null; meta: UpstreamList | null }>()
const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ saved: [] }>()
const { t } = useI18n()
const toast = useToastStore()
const { operation, polling, track } = useOperation()

const blankServer = (): UpstreamServer => ({ address: '', weight: null, max_fails: null, fail_timeout: null, backup: false, down: false })
const form = ref({ name: '', method: 'round_robin' as Upstream['method'], hash_key: '', consistent: false, keepalive: null as number | null, servers: [blankServer()] })
const errors = ref<Record<string, string>>({})
const preview = ref<string | null>(null)
const saving = ref(false)

watch(open, (v) => {
  if (!v) return
  const u = props.upstream
  form.value = u
    ? { name: u.name, method: u.method, hash_key: u.hash_key ?? '', consistent: u.consistent, keepalive: u.keepalive, servers: u.servers.map((s) => ({ ...s })) }
    : { name: '', method: 'round_robin', hash_key: '', consistent: false, keepalive: null, servers: [blankServer()] }
  errors.value = {}
  preview.value = null
})

const methodOptions = computed(() =>
  (props.meta?.methods ?? []).map((m) => ({ value: m.name, label: t('proxy.methods.' + m.name) + (m.available ? '' : ` (${t('proxy.notInBuild')})`), disabled: !m.available })),
)
// nginx refuses "backup" with these
const noBackup = computed(() => ['ip_hash', 'hash', 'random'].includes(form.value.method))

function body() {
  const f = form.value
  return {
    ...(props.upstream ? {} : { name: f.name }),
    method: f.method,
    hash_key: f.method === 'hash' ? f.hash_key : null,
    consistent: f.method === 'hash' ? f.consistent : false,
    keepalive: f.keepalive || null,
    servers: f.servers.map((s) => ({
      address: s.address.trim(),
      weight: s.weight || null,
      max_fails: s.max_fails ?? null,
      fail_timeout: s.fail_timeout || null,
      backup: noBackup.value ? false : s.backup,
      down: s.down,
    })),
  }
}

function fail(e: unknown) {
  const err = e as ApiError
  if (err.status === 400) errors.value = err.fieldErrors
  else errors.value = { _: err.message }
}

async function showPreview() {
  errors.value = {}
  try {
    const res = await api.post<{ content: string }>('/proxy/upstreams/preview', { ...body(), name: form.value.name || undefined, id: props.upstream?.id })
    preview.value = res.content
  } catch (e) {
    fail(e)
  }
}

async function save() {
  saving.value = true
  errors.value = {}
  try {
    const res = props.upstream
      ? await api.put<{ operation_id: string | null }>(`/proxy/upstreams/${props.upstream.id}`, body())
      : await api.post<{ operation_id: string | null }>('/proxy/upstreams', body())
    if (res.operation_id) {
      const op = await track(res.operation_id)
      if (op.status !== 'succeeded') {
        errors.value = { _: op.error ?? t('proxy.saveFailed') }
        emit('saved')
        return
      }
    }
    toast.success(t('proxy.saved', { name: form.value.name }))
    open.value = false
    emit('saved')
  } catch (e) {
    fail(e)
  } finally {
    saving.value = false
  }
}

const serverErr = (i: number, field: string) => errors.value[`servers.${i}.${field}`]
</script>

<template>
  <BnModal v-model:open="open" :title="upstream ? $t('proxy.editUpstream', { name: upstream.name }) : $t('proxy.newUpstream')" size="xl">
    <div class="space-y-4">
      <div class="grid gap-4 sm:grid-cols-3">
        <BnInput v-model="form.name" :label="$t('common.name')" :help="$t('proxy.nameHelp')" :error="errors.name" :disabled="!!upstream" placeholder="app_backend" mono ltr />
        <BnSelect v-model="form.method" :label="$t('proxy.method')" :options="methodOptions" :error="errors.method" />
        <BnInput v-model.number="form.keepalive" type="number" :label="$t('proxy.keepalive')" :help="$t('proxy.keepaliveHelp')" :error="errors.keepalive" :disabled="!meta?.keepalive" ltr />
      </div>
      <div v-if="form.method === 'hash'" class="flex flex-wrap items-end gap-4">
        <BnInput v-model="form.hash_key" :label="$t('proxy.hashKey')" :error="errors.hash_key" placeholder="$request_uri" mono ltr class="w-64" />
        <BnCheckbox v-model="form.consistent" :label="$t('proxy.consistent')" />
      </div>

      <div class="space-y-2">
        <div class="flex items-center justify-between">
          <span class="text-sm font-medium text-slate-700 dark:text-slate-300">{{ $t('proxy.servers') }}</span>
          <BnButton size="sm" variant="ghost" :icon="Plus" @click="form.servers.push(blankServer())">{{ $t('proxy.addServer') }}</BnButton>
        </div>
        <p v-if="errors.servers" class="text-xs text-red-600">{{ errors.servers }}</p>
        <div v-for="(s, i) in form.servers" :key="i" class="space-y-2 rounded-xl border border-slate-200 p-3 dark:border-slate-800">
          <div class="flex flex-wrap items-start gap-2">
            <BnInput v-model="s.address" :aria-label="$t('proxy.address')" placeholder="127.0.0.1:3000" :error="serverErr(i, 'address')" mono ltr class="min-w-48 flex-1" />
            <BnInput v-model.number="s.weight" type="number" :aria-label="$t('proxy.weight')" :placeholder="$t('proxy.weight')" :error="serverErr(i, 'weight')" ltr class="w-24" />
            <BnInput v-model.number="s.max_fails" type="number" :aria-label="$t('proxy.maxFails')" :placeholder="$t('proxy.maxFails')" :error="serverErr(i, 'max_fails')" ltr class="w-28" />
            <BnInput v-model="s.fail_timeout" :aria-label="$t('proxy.failTimeout')" :placeholder="$t('proxy.failTimeout')" :error="serverErr(i, 'fail_timeout')" mono ltr class="w-28" />
            <BnButton size="sm" variant="ghost" :icon="X" :aria-label="$t('common.delete')" :disabled="form.servers.length === 1" @click="form.servers.splice(i, 1)" />
          </div>
          <div class="flex flex-wrap gap-4">
            <BnCheckbox v-model="s.backup" :label="$t('proxy.backup')" :disabled="noBackup" />
            <BnCheckbox v-model="s.down" :label="$t('proxy.down')" />
          </div>
          <p v-if="serverErr(i, 'backup')" class="text-xs text-red-600">{{ serverErr(i, 'backup') }}</p>
        </div>
      </div>

      <p class="rounded-lg bg-slate-50 p-3 text-xs text-slate-600 dark:bg-slate-900 dark:text-slate-400">
        {{ meta?.active_health_checks ? $t('proxy.activeChecks') : $t('proxy.passiveOnly') }}
      </p>

      <BnCode v-if="preview" :code="preview" max-height="16rem" />
      <div v-if="polling && operation" class="text-sm text-slate-600 dark:text-slate-400" role="status">{{ operation.log[operation.log.length - 1]?.message ?? $t('common.running') }}</div>
      <p v-if="errors._" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200" role="alert">{{ errors._ }}</p>
    </div>
    <template #footer>
      <BnButton variant="ghost" @click="open = false">{{ $t('common.cancel') }}</BnButton>
      <BnButton :icon="Eye" :disabled="saving" @click="showPreview">{{ $t('common.preview') }}</BnButton>
      <BnButton variant="primary" :loading="saving" :disabled="saving || (!upstream && !form.name)" @click="save">{{ $t('proxy.saveAndDeploy') }}</BnButton>
    </template>
  </BnModal>
</template>
