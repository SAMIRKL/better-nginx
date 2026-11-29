<script setup lang="ts">
import type { Component } from 'vue'
defineProps<{ icon?: Component; title: string; text?: string }>()
</script>

<template>
  <div class="flex flex-col items-center px-6 py-12 text-center">
    <div v-if="icon" class="mb-3 rounded-xl bg-slate-100 p-3 text-slate-500 dark:bg-slate-800 dark:text-slate-400">
      <component :is="icon" class="size-6" />
    </div>
    <h3 class="text-sm font-semibold text-slate-900 dark:text-slate-100">{{ title }}</h3>
    <p v-if="text" class="mt-1 max-w-md text-sm text-slate-500 dark:text-slate-400">{{ text }}</p>
    <div v-if="$slots.default" class="mt-4 flex flex-wrap justify-center gap-2"><slot /></div>
  </div>
</template>
