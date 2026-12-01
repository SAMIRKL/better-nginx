<script setup lang="ts">
import { useId } from 'vue'

export interface SelectOption {
  value: string | number | null
  label: string
  disabled?: boolean
}

// ariaLabel is for selects without a visible label, it goes on the <select> itself
defineProps<{ label?: string; ariaLabel?: string; options: SelectOption[]; error?: string; help?: string; disabled?: boolean; placeholder?: string }>()
const model = defineModel<string | number | null>()
const id = useId()
</script>

<template>
  <div>
    <label v-if="label" :for="id" class="block text-sm font-medium text-slate-700 dark:text-slate-300">{{ label }}</label>
    <select
      :id="id"
      v-model="model"
      :disabled="disabled"
      :aria-label="ariaLabel"
      class="w-full rounded-lg border bg-white px-3 py-2 text-sm text-slate-900 outline-none focus:border-slate-900 focus:ring-1 focus:ring-slate-900 disabled:opacity-60 dark:bg-slate-950 dark:text-slate-100 dark:focus:border-slate-300 dark:focus:ring-slate-300"
      :class="[error ? 'border-red-500' : 'border-slate-300 dark:border-slate-700', label ? 'mt-1' : '']"
    >
      <option v-if="placeholder" :value="null" disabled>{{ placeholder }}</option>
      <option v-for="opt in options" :key="String(opt.value)" :value="opt.value" :disabled="opt.disabled">{{ opt.label }}</option>
    </select>
    <p v-if="error" class="mt-1 text-xs text-red-600">{{ error }}</p>
    <p v-else-if="help" class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ help }}</p>
  </div>
</template>
