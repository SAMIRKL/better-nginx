<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import BnModal from '@/components/ui/BnModal.vue'
import BnInput from '@/components/ui/BnInput.vue'
import BnTextarea from '@/components/ui/BnTextarea.vue'
import BnButton from '@/components/ui/BnButton.vue'
import { api, ApiError } from '@/services/api'
import { useToastStore } from '@/stores/toast'
import type { Certificate } from '@/types/ssl'

const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ imported: [id: number] }>()
const { t } = useI18n()
const toast = useToastStore()

const name = ref('')
const certificate = ref('')
const privateKey = ref('')
const chain = ref('')
const errors = ref<Record<string, string>>({})
const saving = ref(false)

// the key only lives in this form until it is sent, never kept around
watch(open, (v) => {
  if (!v) {
    certificate.value = privateKey.value = chain.value = name.value = ''
    errors.value = {}
  }
})

async function save() {
  saving.value = true
  errors.value = {}
  try {
    const c = await api.post<Certificate>('/ssl/import', {
      name: name.value || undefined,
      certificate: certificate.value,
      private_key: privateKey.value,
      chain: chain.value || undefined,
    })
    toast.success(t('ssl.imported', { name: c.domains[0] ?? c.name }))
    emit('imported', c.id)
  } catch (e) {
    const err = e as ApiError
    if (err.status === 400) errors.value = err.fieldErrors
    else errors.value = { private_key: err.message }
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <BnModal v-model:open="open" :title="$t('ssl.importTitle')" size="lg">
    <div class="space-y-4">
      <p class="text-sm text-slate-600 dark:text-slate-400">{{ $t('ssl.importText') }}</p>
      <BnInput v-model="name" :label="$t('ssl.importName')" :help="$t('ssl.importNameHelp')" :error="errors.name" placeholder="example-com" mono ltr />
      <BnTextarea v-model="certificate" :label="$t('ssl.certificatePem')" :error="errors.certificate" :rows="6" mono placeholder="-----BEGIN CERTIFICATE-----" spellcheck="false" />
      <BnTextarea v-model="privateKey" :label="$t('ssl.privateKeyPem')" :help="$t('ssl.privateKeyHelp')" :error="errors.private_key" :rows="6" mono placeholder="-----BEGIN PRIVATE KEY-----" spellcheck="false" />
      <BnTextarea v-model="chain" :label="$t('ssl.chainPem')" :help="$t('ssl.chainHelp')" :error="errors.chain"  :rows="4" mono spellcheck="false" />
    </div>
    <template #footer>
      <BnButton variant="ghost" @click="open = false">{{ $t('common.cancel') }}</BnButton>
      <BnButton variant="primary" :loading="saving" :disabled="!certificate.trim() || !privateKey.trim() || saving" @click="save">{{ $t('ssl.import') }}</BnButton>
    </template>
  </BnModal>
</template>
