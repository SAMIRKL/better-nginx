<script setup lang="ts">
// padded defaults to true: vue turns a missing boolean prop into false, which used to strip the padding
withDefaults(defineProps<{ title?: string; subtitle?: string; padded?: boolean }>(), { padded: true })
</script>

<template>
  <section class="rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900">
    <header v-if="title || $slots.actions" class="flex items-start justify-between gap-4 border-b border-slate-100 px-5 py-4 dark:border-slate-800">
      <div class="min-w-0">
        <h2 v-if="title" class="text-sm font-semibold text-slate-900 dark:text-slate-100">{{ title }}</h2>
        <p v-if="subtitle" class="mt-0.5 text-xs text-slate-500 dark:text-slate-400">{{ subtitle }}</p>
      </div>
      <div v-if="$slots.actions" class="flex shrink-0 items-center gap-2"><slot name="actions" /></div>
    </header>
    <div :class="padded === false ? '' : 'p-5'"><slot /></div>
  </section>
</template>
