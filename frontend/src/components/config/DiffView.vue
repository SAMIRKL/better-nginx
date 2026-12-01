<script setup lang="ts">
import type { DiffHunk } from '@/types/discovery'

defineProps<{ hunks: DiffHunk[]; oldLabel?: string; newLabel?: string }>()

const rowClass = (type: string) =>
  type === '+'
    ? 'bg-green-50 text-green-900 dark:bg-green-950/40 dark:text-green-200'
    : type === '-'
      ? 'bg-red-50 text-red-900 dark:bg-red-950/40 dark:text-red-200'
      : 'text-slate-700 dark:text-slate-300'
</script>

<template>
  <div class="overflow-hidden rounded-lg border border-slate-200 dark:border-slate-800" dir="ltr">
    <div v-if="oldLabel || newLabel" class="flex gap-4 border-b border-slate-200 bg-slate-50 px-3 py-1.5 text-xs text-slate-500 dark:border-slate-800 dark:bg-slate-900">
      <span v-if="oldLabel"><span class="text-red-600">−</span> {{ oldLabel }}</span>
      <span v-if="newLabel"><span class="text-green-600">+</span> {{ newLabel }}</span>
    </div>
    <p v-if="!hunks.length" class="p-3 text-xs text-slate-500">{{ $t('config.noDifferences') }}</p>
    <div v-else class="scrollbar-thin max-h-[50vh] overflow-auto font-mono text-xs">
      <template v-for="(h, i) in hunks" :key="i">
        <div class="bg-slate-100 px-3 py-0.5 text-slate-500 dark:bg-slate-800/70">@@ -{{ h.old_start }} +{{ h.new_start }} @@</div>
        <table class="w-full border-collapse">
          <tbody>
            <tr v-for="(l, j) in h.lines" :key="j" :class="rowClass(l.type)">
              <td class="w-10 select-none px-2 text-end align-top text-slate-400">{{ l.old ?? '' }}</td>
              <td class="w-10 select-none px-2 text-end align-top text-slate-400">{{ l.new ?? '' }}</td>
              <td class="w-4 select-none align-top">{{ l.type }}</td>
              <td class="whitespace-pre pe-3">{{ l.text }}</td>
            </tr>
          </tbody>
        </table>
      </template>
    </div>
  </div>
</template>
