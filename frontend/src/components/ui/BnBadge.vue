<script setup lang="ts">
import { computed } from 'vue'

const props = withDefaults(defineProps<{ tone?: 'neutral' | 'success' | 'warning' | 'danger' | 'info'; dot?: boolean }>(), {
  tone: 'neutral',
})

const cls = computed(
  () =>
    ({
      neutral: 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300',
      success: 'bg-green-50 text-green-700 dark:bg-green-950 dark:text-green-400',
      warning: 'bg-amber-50 text-amber-700 dark:bg-amber-950 dark:text-amber-400',
      danger: 'bg-red-50 text-red-700 dark:bg-red-950 dark:text-red-400',
      info: 'bg-sky-50 text-sky-700 dark:bg-sky-950 dark:text-sky-400',
    })[props.tone],
)
const dotCls = computed(
  () => ({ neutral: 'bg-slate-400', success: 'bg-green-500', warning: 'bg-amber-500', danger: 'bg-red-500', info: 'bg-sky-500' })[props.tone],
)
</script>

<template>
  <span class="inline-flex items-center gap-1.5 rounded-md px-2 py-0.5 text-xs font-medium whitespace-nowrap" :class="cls">
    <span v-if="dot" class="size-1.5 rounded-full" :class="dotCls" />
    <slot />
  </span>
</template>
