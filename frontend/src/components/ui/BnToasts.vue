<script setup lang="ts">
import { CheckCircle2, XCircle, Info, AlertTriangle, X } from 'lucide-vue-next'
import { useToastStore } from '@/stores/toast'

const toasts = useToastStore()
const icons = { success: CheckCircle2, error: XCircle, info: Info, warning: AlertTriangle }
const tone = { success: 'text-green-600', error: 'text-red-600', info: 'text-sky-600', warning: 'text-amber-600' }
</script>

<template>
  <div class="pointer-events-none fixed inset-x-0 bottom-0 z-[60] flex flex-col items-center gap-2 p-4 sm:items-end" aria-live="polite">
    <TransitionGroup enter-active-class="transition duration-200" enter-from-class="translate-y-2 opacity-0" leave-active-class="transition duration-150" leave-to-class="opacity-0">
      <div
        v-for="t in toasts.items"
        :key="t.id"
        class="pointer-events-auto flex w-full max-w-sm items-start gap-3 rounded-xl border border-slate-200 bg-white p-3 shadow-lg dark:border-slate-800 dark:bg-slate-900"
        :role="t.kind === 'error' ? 'alert' : 'status'"
      >
        <component :is="icons[t.kind]" class="mt-0.5 size-4 shrink-0" :class="tone[t.kind]" />
        <div class="min-w-0 flex-1">
          <p class="text-sm font-medium">{{ t.title }}</p>
          <p v-if="t.message" class="mt-0.5 text-xs break-words whitespace-pre-line text-slate-500 dark:text-slate-400">{{ t.message }}</p>
        </div>
        <button type="button" class="text-slate-400 hover:text-slate-900 dark:hover:text-slate-100" :aria-label="$t('common.close')" @click="toasts.dismiss(t.id)">
          <X class="size-4" />
        </button>
      </div>
    </TransitionGroup>
  </div>
</template>
