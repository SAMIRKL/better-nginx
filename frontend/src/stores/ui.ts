import { defineStore } from 'pinia'
import { ref, computed, watch } from 'vue'
import { i18n } from '@/i18n'

export type Theme = 'light' | 'dark' | 'system'
export type ExperienceMode = 'quick' | 'standard' | 'advanced'
export type Locale = 'en' | 'fa'

function read<T extends string>(key: string, fallback: T, allowed: readonly T[]): T {
  try {
    const v = localStorage.getItem(key) as T | null
    return v && allowed.includes(v) ? v : fallback
  } catch {
    return fallback
  }
}

function write(key: string, value: string) {
  try {
    localStorage.setItem(key, value)
  } catch {
    // private mode etc, not a big deal
  }
}

export const useUiStore = defineStore('ui', () => {
  const theme = ref<Theme>(read('bn.theme', 'system', ['light', 'dark', 'system'] as const))
  const locale = ref<Locale>(read('bn.locale', 'en', ['en', 'fa'] as const))
  const mode = ref<ExperienceMode>(read('bn.mode', 'standard', ['quick', 'standard', 'advanced'] as const))
  const sidebarCollapsed = ref(read('bn.sidebar', 'open', ['open', 'collapsed'] as const) === 'collapsed')
  const mobileSidebar = ref(false)
  const paletteOpen = ref(false)

  const isAdvanced = computed(() => mode.value === 'advanced')
  const isQuick = computed(() => mode.value === 'quick')
  const isRtl = computed(() => locale.value === 'fa')

  const media = typeof window !== 'undefined' && typeof window.matchMedia === 'function' ? window.matchMedia('(prefers-color-scheme: dark)') : null

  function applyTheme() {
    const dark = theme.value === 'dark' || (theme.value === 'system' && !!media?.matches)
    document.documentElement.classList.toggle('dark', dark)
  }

  function applyLocale() {
    document.documentElement.lang = locale.value
    document.documentElement.dir = locale.value === 'fa' ? 'rtl' : 'ltr'
    i18n.global.locale.value = locale.value
  }

  media?.addEventListener('change', applyTheme)

  watch(theme, (v) => { write('bn.theme', v); applyTheme() })
  watch(locale, (v) => { write('bn.locale', v); applyLocale() })
  watch(mode, (v) => write('bn.mode', v))
  watch(sidebarCollapsed, (v) => write('bn.sidebar', v ? 'collapsed' : 'open'))

  applyTheme()
  applyLocale()

  return {
    theme, locale, mode, sidebarCollapsed, mobileSidebar, paletteOpen,
    isAdvanced, isQuick, isRtl,
    toggleSidebar: () => (sidebarCollapsed.value = !sidebarCollapsed.value),
  }
})
