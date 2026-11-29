<script setup lang="ts">
import { onMounted, onBeforeUnmount } from 'vue'
import { RouterView } from 'vue-router'
import { AlertTriangle } from 'lucide-vue-next'
import AppSidebar from '@/components/shell/AppSidebar.vue'
import AppTopbar from '@/components/shell/AppTopbar.vue'
import CommandPalette from '@/components/shell/CommandPalette.vue'
import { useUiStore } from '@/stores/ui'
import { useSystemStore } from '@/stores/system'

const ui = useUiStore()
const system = useSystemStore()

onMounted(() => system.startPolling())
onBeforeUnmount(() => system.stopPolling())
</script>

<template>
  <div class="min-h-screen bg-slate-100 dark:bg-slate-950">
    <!-- desktop sidebar -->
    <aside
      class="fixed inset-y-0 start-0 z-40 hidden border-e border-slate-200 bg-white transition-[width] lg:block dark:border-slate-800 dark:bg-slate-900"
      :class="ui.sidebarCollapsed ? 'w-16' : 'w-60'"
    >
      <AppSidebar />
    </aside>

    <!-- mobile drawer -->
    <div v-if="ui.mobileSidebar" class="fixed inset-0 z-50 lg:hidden">
      <div class="absolute inset-0 bg-slate-950/50" @click="ui.mobileSidebar = false" />
      <aside class="absolute inset-y-0 start-0 w-64 bg-white dark:bg-slate-900"><AppSidebar /></aside>
    </div>

    <div class="transition-[padding]" :class="ui.sidebarCollapsed ? 'lg:ps-16' : 'lg:ps-60'">
      <AppTopbar />
      <div
        v-if="system.health && !system.health.agent.available"
        class="flex items-start gap-3 border-b border-red-200 bg-red-50 px-5 py-2.5 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-300"
        role="alert"
      >
        <AlertTriangle class="mt-0.5 size-4 shrink-0" />
        <span>{{ $t('shell.agentDown') }} <span v-if="system.health.agent.error" class="font-mono text-xs opacity-80" dir="ltr">({{ system.health.agent.error }})</span></span>
      </div>
      <main class="mx-auto max-w-7xl p-4 sm:p-6">
        <RouterView />
      </main>
    </div>
    <CommandPalette />
  </div>
</template>
