<script setup lang="ts">
import { ref } from 'vue'
import { HelpCircle } from 'lucide-vue-next'

// little "?" next to a label that explains a concept in plain words
defineProps<{ text: string }>()
const open = ref(false)
</script>

<template>
  <span class="relative inline-flex align-middle">
    <button
      type="button"
      class="rounded-full text-slate-400 hover:text-slate-700 focus-visible:text-slate-900 dark:hover:text-slate-200"
      :aria-label="$t('common.help')"
      :aria-expanded="open"
      @click="open = !open"
      @blur="open = false"
    >
      <HelpCircle class="size-3.5" />
    </button>
    <span
      v-if="open"
      role="tooltip"
      class="absolute start-0 top-5 z-30 w-64 rounded-lg bg-slate-900 px-3 py-2 text-xs leading-relaxed font-normal text-white shadow-lg dark:bg-slate-100 dark:text-slate-900"
    >
      {{ text }}
    </span>
  </span>
</template>
