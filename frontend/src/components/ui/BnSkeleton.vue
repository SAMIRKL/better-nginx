<script setup lang="ts">
withDefaults(defineProps<{ lines?: number; height?: string }>(), { lines: 3, height: 'h-4' })
</script>

<template>
  <div class="animate-pulse space-y-3" aria-hidden="true">
    <div v-for="i in lines" :key="i" class="rounded-md bg-slate-200 dark:bg-slate-800" :class="[height, i === lines && lines > 1 ? 'w-2/3' : 'w-full']" />
  </div>
</template>
