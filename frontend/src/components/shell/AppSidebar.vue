<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { PanelLeftClose, PanelLeftOpen } from 'lucide-vue-next'
import { navItems, type NavItem } from '@/router/nav'
import { useUiStore } from '@/stores/ui'
import BnLogo from './BnLogo.vue'

const ui = useUiStore()
const route = useRoute()

const groups = computed(() => {
  const items = ui.isQuick ? navItems.filter((i) => i.quick) : navItems
  const out: Record<string, NavItem[]> = {}
  for (const item of items) (out[item.group] ??= []).push(item)
  return out
})

function isActive(item: NavItem) {
  return item.to === '/' ? route.path === '/' : route.path.startsWith(item.to)
}
</script>

<template>
  <div class="flex h-full flex-col">
    <div class="flex h-14 items-center gap-2.5 px-4">
      <BnLogo class="size-7" />
      <span v-if="!ui.sidebarCollapsed" class="truncate text-sm font-semibold">{{ $t('app.name') }}</span>
    </div>

    <nav class="scrollbar-thin flex-1 space-y-5 overflow-y-auto px-2 py-3" :aria-label="$t('app.name')">
      <div v-for="(items, group) in groups" :key="group">
        <p v-if="!ui.sidebarCollapsed" class="mb-1 px-2 text-[11px] font-medium tracking-wide text-slate-400 uppercase">
          {{ $t('nav.groups.' + group) }}
        </p>
        <ul class="space-y-0.5">
          <li v-for="item in items" :key="item.key">
            <RouterLink
              :to="item.to"
              class="flex items-center gap-3 rounded-lg px-2.5 py-2 text-sm transition outline-none focus-visible:ring-2 focus-visible:ring-slate-900 dark:focus-visible:ring-slate-100"
              :class="[
                isActive(item)
                  ? 'bg-slate-900 font-medium text-white dark:bg-slate-100 dark:text-slate-900'
                  : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-slate-100',
                ui.sidebarCollapsed ? 'justify-center' : '',
              ]"
              :title="ui.sidebarCollapsed ? $t('nav.' + item.key) : undefined"
              :aria-current="isActive(item) ? 'page' : undefined"
              @click="ui.mobileSidebar = false"
            >
              <component :is="item.icon" class="size-4 shrink-0" />
              <span v-if="!ui.sidebarCollapsed" class="truncate">{{ $t('nav.' + item.key) }}</span>
            </RouterLink>
          </li>
        </ul>
      </div>
    </nav>

    <div class="hidden border-t border-slate-200 p-2 lg:block dark:border-slate-800">
      <button
        type="button"
        class="flex w-full items-center gap-3 rounded-lg px-2.5 py-2 text-sm text-slate-500 hover:bg-slate-100 hover:text-slate-900 dark:hover:bg-slate-800 dark:hover:text-slate-100"
        :class="ui.sidebarCollapsed ? 'justify-center' : ''"
        @click="ui.toggleSidebar()"
      >
        <PanelLeftOpen v-if="ui.sidebarCollapsed" class="size-4 rtl:rotate-180" />
        <PanelLeftClose v-else class="size-4 rtl:rotate-180" />
        <span v-if="!ui.sidebarCollapsed">{{ $t('shell.collapse') }}</span>
      </button>
    </div>
  </div>
</template>
