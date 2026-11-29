<script setup lang="ts">
import { ref, computed } from 'vue'
import { useRouter, RouterLink } from 'vue-router'
import { Menu, Search, Sun, Moon, Monitor, Languages, LogOut, Bell, CircleUser } from 'lucide-vue-next'
import { useUiStore, type ExperienceMode } from '@/stores/ui'
import { useAuthStore } from '@/stores/auth'
import { useSystemStore } from '@/stores/system'

const ui = useUiStore()
const auth = useAuthStore()
const system = useSystemStore()
const router = useRouter()
const userMenu = ref(false)

const modes: ExperienceMode[] = ['quick', 'standard', 'advanced']
const themeIcon = computed(() => ({ light: Sun, dark: Moon, system: Monitor })[ui.theme])
const isMac = typeof navigator !== 'undefined' && /Mac/.test(navigator.platform)

function cycleTheme() {
  ui.theme = ui.theme === 'light' ? 'dark' : ui.theme === 'dark' ? 'system' : 'light'
}

async function logout() {
  await auth.logout()
  router.push('/login')
}
</script>

<template>
  <header class="sticky top-0 z-30 flex h-14 items-center gap-2 border-b border-slate-200 bg-white/90 px-3 backdrop-blur sm:px-5 dark:border-slate-800 dark:bg-slate-900/90">
    <button type="button" class="rounded-lg p-2 text-slate-600 hover:bg-slate-100 lg:hidden dark:text-slate-300 dark:hover:bg-slate-800" :aria-label="$t('shell.expand')" @click="ui.mobileSidebar = true">
      <Menu class="size-5" />
    </button>

    <button
      type="button"
      class="flex min-w-0 flex-1 items-center gap-2 rounded-lg border border-slate-200 px-3 py-1.5 text-sm text-slate-500 hover:border-slate-300 sm:max-w-sm dark:border-slate-700 dark:text-slate-400 dark:hover:border-slate-600"
      @click="ui.paletteOpen = true"
    >
      <Search class="size-4 shrink-0" />
      <span class="truncate">{{ $t('shell.searchPlaceholder') }}</span>
      <kbd class="ms-auto hidden rounded border border-slate-200 px-1.5 font-mono text-[10px] sm:inline dark:border-slate-700" dir="ltr">{{ isMac ? '⌘' : 'Ctrl' }} K</kbd>
    </button>

    <div class="ms-auto flex items-center gap-1">
      <!-- agent / nginx status pill -->
      <RouterLink
        v-if="system.health"
        to="/services"
        class="hidden items-center gap-2 rounded-lg px-2.5 py-1.5 text-xs font-medium md:flex"
        :class="system.health.agent.available ? 'text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800' : 'bg-red-50 text-red-700 dark:bg-red-950 dark:text-red-400'"
      >
        <span class="size-2 rounded-full" :class="system.health.agent.available ? (system.health.nginx.status === 'active' ? 'bg-green-500' : 'bg-amber-500') : 'bg-red-500'" />
        <span v-if="system.health.agent.available" dir="ltr">nginx {{ system.health.nginx.version ?? '—' }}</span>
        <span v-else>agent offline</span>
      </RouterLink>

      <div class="hidden items-center rounded-lg border border-slate-200 p-0.5 sm:flex dark:border-slate-700" role="radiogroup" :aria-label="$t('shell.mode')">
        <button
          v-for="m in modes"
          :key="m"
          type="button"
          role="radio"
          :aria-checked="ui.mode === m"
          :title="$t('shell.modeHelp.' + m)"
          class="rounded-md px-2 py-1 text-xs font-medium transition"
          :class="ui.mode === m ? 'bg-slate-900 text-white dark:bg-slate-100 dark:text-slate-900' : 'text-slate-500 hover:text-slate-900 dark:hover:text-slate-100'"
          @click="ui.mode = m"
        >
          {{ $t('shell.modes.' + m) }}
        </button>
      </div>

      <button type="button" class="rounded-lg p-2 text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800" :aria-label="$t('shell.theme') + ': ' + $t('shell.' + ui.theme)" :title="$t('shell.' + ui.theme)" @click="cycleTheme">
        <component :is="themeIcon" class="size-4" />
      </button>
      <button type="button" class="rounded-lg p-2 text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800" :aria-label="$t('shell.language')" @click="ui.locale = ui.locale === 'en' ? 'fa' : 'en'">
        <Languages class="size-4" />
      </button>
      <RouterLink to="/notifications" class="relative rounded-lg p-2 text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800" aria-label="Notifications">
        <Bell class="size-4" />
        <span v-if="system.health?.unread_notifications" class="absolute end-1 top-1 min-w-4 rounded-full bg-red-600 px-1 text-center text-[10px] leading-4 font-semibold text-white">
          {{ system.health.unread_notifications > 9 ? '9+' : system.health.unread_notifications }}
        </span>
      </RouterLink>

      <div class="relative">
        <button type="button" class="flex items-center gap-2 rounded-lg p-2 text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800" :aria-expanded="userMenu" @click="userMenu = !userMenu">
          <CircleUser class="size-4" />
          <span class="hidden text-sm md:inline">{{ auth.user?.name }}</span>
        </button>
        <div v-if="userMenu" class="absolute end-0 top-11 w-48 rounded-xl border border-slate-200 bg-white p-1 shadow-lg dark:border-slate-800 dark:bg-slate-900" @mouseleave="userMenu = false">
          <RouterLink to="/settings" class="block rounded-lg px-3 py-2 text-sm hover:bg-slate-100 dark:hover:bg-slate-800" @click="userMenu = false">{{ $t('nav.settings') }}</RouterLink>
          <button type="button" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-sm text-red-600 hover:bg-red-50 dark:hover:bg-red-950" @click="logout">
            <LogOut class="size-4" /> {{ $t('shell.logout') }}
          </button>
        </div>
      </div>
    </div>
  </header>
</template>
