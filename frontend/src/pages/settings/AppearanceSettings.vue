<script setup lang="ts">
import BnCard from '@/components/ui/BnCard.vue'
import { useUiStore, type Theme, type ExperienceMode } from '@/stores/ui'

const ui = useUiStore()
const themes: Theme[] = ['light', 'dark', 'system']
const modes: ExperienceMode[] = ['quick', 'standard', 'advanced']

function optionCls(active: boolean) {
  return active
    ? 'border-slate-900 ring-1 ring-slate-900 dark:border-slate-100 dark:ring-slate-100'
    : 'border-slate-300 hover:border-slate-400 dark:border-slate-700 dark:hover:border-slate-600'
}
</script>

<template>
  <div class="space-y-6">
    <BnCard :title="$t('shell.theme')">
      <div class="grid gap-3 sm:grid-cols-3">
        <button v-for="th in themes" :key="th" type="button" class="rounded-xl border p-4 text-start text-sm font-medium" :class="optionCls(ui.theme === th)" @click="ui.theme = th">
          {{ $t('shell.' + th) }}
        </button>
      </div>
    </BnCard>
    <BnCard :title="$t('shell.language')">
      <div class="grid gap-3 sm:grid-cols-2">
        <button type="button" class="rounded-xl border p-4 text-start text-sm font-medium" :class="optionCls(ui.locale === 'en')" @click="ui.locale = 'en'">English</button>
        <button type="button" class="rounded-xl border p-4 text-start text-sm font-medium" :class="optionCls(ui.locale === 'fa')" @click="ui.locale = 'fa'">فارسی</button>
      </div>
    </BnCard>
    <BnCard :title="$t('shell.mode')">
      <div class="grid gap-3 sm:grid-cols-3">
        <button v-for="m in modes" :key="m" type="button" class="rounded-xl border p-4 text-start" :class="optionCls(ui.mode === m)" @click="ui.mode = m">
          <span class="block text-sm font-medium">{{ $t('shell.modes.' + m) }}</span>
          <span class="mt-1 block text-xs text-slate-500 dark:text-slate-400">{{ $t('shell.modeHelp.' + m) }}</span>
        </button>
      </div>
    </BnCard>
  </div>
</template>
