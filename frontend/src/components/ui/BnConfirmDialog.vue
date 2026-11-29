<script setup lang="ts">
import { ref, watch, computed } from 'vue'
import { useConfirmStore } from '@/stores/confirm'
import BnModal from './BnModal.vue'
import BnButton from './BnButton.vue'
import BnInput from './BnInput.vue'

const confirm = useConfirmStore()
const typed = ref('')
watch(() => confirm.open, () => (typed.value = ''))

const canConfirm = computed(() => !confirm.options?.requireText || typed.value === confirm.options.requireText)

const open = computed({
  get: () => confirm.open,
  set: (v: boolean) => { if (!v) confirm.answer(false) },
})
</script>

<template>
  <BnModal v-model:open="open" :title="confirm.options?.title" size="sm">
    <p v-if="confirm.options?.message" class="text-sm whitespace-pre-line text-slate-600 dark:text-slate-300">{{ confirm.options.message }}</p>
    <div v-if="confirm.options?.requireText" class="mt-4">
      <BnInput v-model="typed" :label="$t('common.typeToConfirm', { text: confirm.options.requireText })" mono />
    </div>
    <template #footer>
      <BnButton @click="confirm.answer(false)">{{ confirm.options?.cancelLabel ?? $t('common.cancel') }}</BnButton>
      <BnButton :variant="confirm.options?.danger ? 'danger' : 'primary'" :disabled="!canConfirm" @click="confirm.answer(true)">
        {{ confirm.options?.confirmLabel ?? $t('common.confirm') }}
      </BnButton>
    </template>
  </BnModal>
</template>
