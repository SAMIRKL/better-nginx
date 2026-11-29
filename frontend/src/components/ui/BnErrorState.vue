<script setup lang="ts">
import { AlertTriangle } from 'lucide-vue-next'
import BnButton from './BnButton.vue'
import type { ApiError } from '@/services/api'

defineProps<{ error: ApiError | Error | null; title?: string }>()
defineEmits<{ retry: [] }>()
</script>

<template>
  <div class="flex flex-col items-center px-6 py-10 text-center" role="alert">
    <div class="mb-3 rounded-xl bg-red-50 p-3 text-red-600 dark:bg-red-950 dark:text-red-400"><AlertTriangle class="size-6" /></div>
    <h3 class="text-sm font-semibold">{{ title ?? $t('common.somethingWrong') }}</h3>
    <p v-if="error" class="mt-1 max-w-lg text-sm break-words text-slate-500 dark:text-slate-400">{{ error.message }}</p>
    <BnButton class="mt-4" size="sm" @click="$emit('retry')">{{ $t('common.retry') }}</BnButton>
  </div>
</template>
