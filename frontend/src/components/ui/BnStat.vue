<script setup lang="ts">
import type { Component } from 'vue'

// value === null means "we don't have this metric" -> show why instead of a fake 0
defineProps<{ label: string; value: string | number | null; unit?: string; hint?: string; icon?: Component; unavailableReason?: string }>()
</script>

<template>
  <div class="rounded-2xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900">
    <div class="flex items-center justify-between gap-2 text-xs font-medium text-slate-500 dark:text-slate-400">
      <span>{{ label }}</span>
      <component :is="icon" v-if="icon" class="size-4" />
    </div>
    <div v-if="value !== null" class="mt-2 flex items-baseline gap-1">
      <span class="text-2xl font-semibold text-slate-900 tabular-nums dark:text-slate-100" dir="ltr">{{ value }}</span>
      <span v-if="unit" class="text-sm text-slate-500">{{ unit }}</span>
    </div>
    <div v-else class="mt-2 text-sm font-medium text-slate-400">{{ $t('common.unavailable') }}</div>
    <p v-if="value === null && unavailableReason" class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ unavailableReason }}</p>
    <p v-else-if="hint" class="mt-1 text-xs text-slate-500 dark:text-slate-400"><slot name="hint">{{ hint }}</slot></p>
    <slot />
  </div>
</template>
