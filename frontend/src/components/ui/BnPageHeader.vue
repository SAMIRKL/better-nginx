<script setup lang="ts">
import { computed } from 'vue'
import { useRoute, RouterLink } from 'vue-router'
import { ChevronRight } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'

export interface Crumb {
  label: string
  to?: string
}

const props = defineProps<{ title: string; subtitle?: string; crumbs?: Crumb[] }>()
const route = useRoute()
const { t } = useI18n()

// default breadcrumbs: Dashboard > <section from route meta>
const items = computed<Crumb[]>(() => {
  if (props.crumbs) return props.crumbs
  const section = route.meta.section as string | undefined
  const out: Crumb[] = [{ label: t('nav.dashboard'), to: '/' }]
  if (section && section !== 'dashboard') out.push({ label: t('nav.' + section) })
  return out
})
</script>

<template>
  <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
    <div class="min-w-0">
      <nav v-if="items.length > 1" aria-label="Breadcrumb" class="mb-1 flex flex-wrap items-center gap-1 text-xs text-slate-500 dark:text-slate-400">
        <template v-for="(c, i) in items" :key="i">
          <RouterLink v-if="c.to && i < items.length - 1" :to="c.to" class="hover:text-slate-900 dark:hover:text-slate-100">{{ c.label }}</RouterLink>
          <span v-else aria-current="page">{{ c.label }}</span>
          <ChevronRight v-if="i < items.length - 1" class="size-3 rtl:rotate-180" />
        </template>
      </nav>
      <h1 class="text-2xl font-semibold text-slate-900 dark:text-slate-100">{{ title }}</h1>
      <p v-if="subtitle" class="mt-1 text-sm text-slate-500 dark:text-slate-400">{{ subtitle }}</p>
    </div>
    <div v-if="$slots.actions" class="flex flex-wrap items-center gap-2"><slot name="actions" /></div>
  </div>
</template>
