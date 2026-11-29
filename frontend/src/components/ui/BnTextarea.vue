<script setup lang="ts">
import { useId } from 'vue'

defineProps<{ label?: string; placeholder?: string; error?: string; help?: string; rows?: number; mono?: boolean; disabled?: boolean }>()
const model = defineModel<string | null>()
const id = useId()
</script>

<template>
  <div>
    <label v-if="label" :for="id" class="block text-sm font-medium text-slate-700 dark:text-slate-300">{{ label }}</label>
    <textarea
      :id="id"
      v-model="model"
      :rows="rows ?? 4"
      :placeholder="placeholder"
      :disabled="disabled"
      :dir="mono ? 'ltr' : undefined"
      class="mt-1 w-full rounded-lg border bg-white px-3 py-2 text-sm text-slate-900 placeholder-slate-400 outline-none focus:border-slate-900 focus:ring-1 focus:ring-slate-900 dark:bg-slate-950 dark:text-slate-100 dark:focus:border-slate-300 dark:focus:ring-slate-300"
      :class="[error ? 'border-red-500' : 'border-slate-300 dark:border-slate-700', mono ? 'font-mono text-xs' : '']"
    />
    <p v-if="error" class="mt-1 text-xs text-red-600">{{ error }}</p>
    <p v-else-if="help" class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ help }}</p>
  </div>
</template>
