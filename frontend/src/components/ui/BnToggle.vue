<script setup lang="ts">
defineProps<{ label?: string; description?: string; disabled?: boolean }>()
const model = defineModel<boolean>({ default: false })
</script>

<template>
  <label class="flex cursor-pointer items-start justify-between gap-4" :class="disabled ? 'cursor-not-allowed opacity-60' : ''">
    <span v-if="label || description" class="min-w-0">
      <span class="block text-sm font-medium text-slate-700 dark:text-slate-300">{{ label }}</span>
      <span v-if="description" class="mt-0.5 block text-xs text-slate-500 dark:text-slate-400">{{ description }}</span>
    </span>
    <button
      type="button"
      role="switch"
      :aria-checked="model"
      :disabled="disabled"
      class="relative mt-0.5 inline-flex h-5 w-9 shrink-0 items-center rounded-full transition outline-none focus-visible:ring-2 focus-visible:ring-slate-900 focus-visible:ring-offset-1"
      :class="model ? 'bg-slate-900 dark:bg-slate-100' : 'bg-slate-300 dark:bg-slate-700'"
      @click="model = !model"
    >
      <span
        class="inline-block size-4 rounded-full bg-white shadow transition dark:bg-slate-900"
        :class="model ? 'translate-x-4.5 rtl:-translate-x-4.5' : 'translate-x-0.5 rtl:-translate-x-0.5'"
      />
    </button>
  </label>
</template>
