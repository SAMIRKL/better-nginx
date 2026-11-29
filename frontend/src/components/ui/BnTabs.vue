<script setup lang="ts">
export interface Tab {
  key: string
  label: string
  count?: number
}
defineProps<{ tabs: Tab[] }>()
const model = defineModel<string>()
</script>

<template>
  <div class="mb-5 flex gap-1 overflow-x-auto border-b border-slate-200 dark:border-slate-800" role="tablist">
    <button
      v-for="tab in tabs"
      :key="tab.key"
      type="button"
      role="tab"
      :aria-selected="model === tab.key"
      class="-mb-px flex items-center gap-2 border-b-2 px-3 py-2 text-sm font-medium whitespace-nowrap transition outline-none focus-visible:bg-slate-100 dark:focus-visible:bg-slate-800"
      :class="model === tab.key ? 'border-slate-900 text-slate-900 dark:border-slate-100 dark:text-slate-100' : 'border-transparent text-slate-500 hover:text-slate-900 dark:text-slate-400 dark:hover:text-slate-100'"
      @click="model = tab.key"
    >
      {{ tab.label }}
      <span v-if="tab.count !== undefined" class="rounded-md bg-slate-100 px-1.5 text-xs text-slate-600 dark:bg-slate-800 dark:text-slate-300">{{ tab.count }}</span>
    </button>
  </div>
</template>
