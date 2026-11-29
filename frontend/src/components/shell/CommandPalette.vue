<script setup lang="ts">
import { ref, computed, watch, nextTick, onMounted, onBeforeUnmount, type Component } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Search, Plus, RefreshCw, CheckCircle2, ShieldPlus, ArrowLeftRight, Globe, FileCode2, ShieldCheck } from 'lucide-vue-next'
import { navItems } from '@/router/nav'
import { useUiStore } from '@/stores/ui'
import { api } from '@/services/api'
import { useNginxActions } from '@/composables/useNginxActions'

interface Entry {
  id: string
  label: string
  hint?: string
  icon: Component
  group: string
  run: () => void
}

interface SearchHit {
  type: 'website' | 'certificate' | 'file'
  id: number
  label: string
  hint?: string
}

const ui = useUiStore()
const router = useRouter()
const { t } = useI18n()
const nginx = useNginxActions()
const query = ref('')
const active = ref(0)
const input = ref<HTMLInputElement | null>(null)
const hits = ref<SearchHit[]>([])
let searchTimer: ReturnType<typeof setTimeout> | null = null

const go = (to: string) => () => {
  ui.paletteOpen = false
  router.push(to)
}

const staticEntries = computed<Entry[]>(() => [
  { id: 'a-site', label: t('websites.create'), icon: Plus, group: t('shell.palette.actions'), run: go('/websites/new') },
  { id: 'a-proxy', label: t('proxy.create'), icon: ArrowLeftRight, group: t('shell.palette.actions'), run: go('/proxy/new') },
  { id: 'a-ssl', label: t('ssl.issue'), icon: ShieldPlus, group: t('shell.palette.actions'), run: go('/ssl/issue') },
  { id: 'a-test', label: t('nginx.test'), icon: CheckCircle2, group: t('shell.palette.actions'), run: () => { ui.paletteOpen = false; nginx.run('test') } },
  { id: 'a-reload', label: t('nginx.reload'), icon: RefreshCw, group: t('shell.palette.actions'), run: () => { ui.paletteOpen = false; nginx.run('reload') } },
  { id: 'a-restart', label: t('nginx.restart'), icon: RefreshCw, group: t('shell.palette.actions'), run: () => { ui.paletteOpen = false; nginx.run('restart') } },
  ...navItems.map((n) => ({ id: 'p-' + n.key, label: t('nav.' + n.key), icon: n.icon, group: t('shell.palette.pages'), run: go(n.to) })),
])

const hitIcons = { website: Globe, certificate: ShieldCheck, file: FileCode2 }
const hitRoutes = { website: (id: number) => `/websites/${id}`, certificate: (id: number) => `/ssl/${id}`, file: (id: number) => `/config?file=${id}` }

const entries = computed<Entry[]>(() => {
  const q = query.value.trim().toLowerCase()
  const base = q ? staticEntries.value.filter((e) => e.label.toLowerCase().includes(q)) : staticEntries.value
  const found = hits.value.map<Entry>((h) => ({
    id: `${h.type}-${h.id}`,
    label: h.label,
    hint: h.hint,
    icon: hitIcons[h.type],
    group: t('common.search'),
    run: go(hitRoutes[h.type](h.id)),
  }))
  return [...found, ...base]
})

watch(query, (q) => {
  active.value = 0
  if (searchTimer) clearTimeout(searchTimer)
  if (q.trim().length < 2) {
    hits.value = []
    return
  }
  searchTimer = setTimeout(async () => {
    try {
      hits.value = await api.get<SearchHit[]>('/search', { q: q.trim() })
    } catch {
      hits.value = []
    }
  }, 200)
})

watch(
  () => ui.paletteOpen,
  async (open) => {
    if (open) {
      query.value = ''
      hits.value = []
      await nextTick()
      input.value?.focus()
    }
  },
)

function onKey(e: KeyboardEvent) {
  if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
    e.preventDefault()
    ui.paletteOpen = !ui.paletteOpen
    return
  }
  if (!ui.paletteOpen) return
  if (e.key === 'Escape') ui.paletteOpen = false
  else if (e.key === 'ArrowDown') { e.preventDefault(); active.value = Math.min(active.value + 1, entries.value.length - 1) }
  else if (e.key === 'ArrowUp') { e.preventDefault(); active.value = Math.max(active.value - 1, 0) }
  else if (e.key === 'Enter') { e.preventDefault(); entries.value[active.value]?.run() }
}

onMounted(() => document.addEventListener('keydown', onKey))
onBeforeUnmount(() => document.removeEventListener('keydown', onKey))
</script>

<template>
  <Teleport to="body">
    <div v-if="ui.paletteOpen" class="fixed inset-0 z-[55] flex items-start justify-center bg-slate-950/50 p-4 pt-[12vh]" @mousedown.self="ui.paletteOpen = false">
      <div class="w-full max-w-xl overflow-hidden rounded-2xl bg-white shadow-lg dark:bg-slate-900" role="dialog" aria-modal="true" :aria-label="$t('shell.palette.title')">
        <div class="flex items-center gap-3 border-b border-slate-100 px-4 dark:border-slate-800">
          <Search class="size-4 text-slate-400" />
          <input
            ref="input"
            v-model="query"
            :placeholder="$t('shell.searchPlaceholder')"
            class="h-12 w-full bg-transparent text-sm outline-none placeholder:text-slate-400"
            role="combobox"
            aria-expanded="true"
            aria-controls="bn-palette-list"
          />
        </div>
        <ul id="bn-palette-list" role="listbox" class="scrollbar-thin max-h-80 overflow-y-auto p-2">
          <template v-for="(entry, i) in entries" :key="entry.id">
            <li v-if="i === 0 || entries[i - 1]?.group !== entry.group" class="px-2 pt-2 pb-1 text-[11px] font-medium tracking-wide text-slate-400 uppercase">
              {{ entry.group }}
            </li>
            <li
              role="option"
              :aria-selected="i === active"
              class="flex cursor-pointer items-center gap-3 rounded-lg px-3 py-2 text-sm"
              :class="i === active ? 'bg-slate-100 dark:bg-slate-800' : ''"
              @mouseenter="active = i"
              @click="entry.run()"
            >
              <component :is="entry.icon" class="size-4 text-slate-500" />
              <span class="truncate">{{ entry.label }}</span>
              <span v-if="entry.hint" class="ms-auto truncate font-mono text-xs text-slate-400" dir="ltr">{{ entry.hint }}</span>
            </li>
          </template>
          <li v-if="!entries.length" class="px-3 py-6 text-center text-sm text-slate-500">{{ $t('common.noResults') }}</li>
        </ul>
        <div class="border-t border-slate-100 px-4 py-2 text-xs text-slate-400 dark:border-slate-800">{{ $t('shell.palette.hint') }}</div>
      </div>
    </div>
  </Teleport>
</template>
