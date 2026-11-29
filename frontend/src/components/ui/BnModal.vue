<script setup lang="ts">
import { watch, ref, nextTick, onBeforeUnmount } from 'vue'
import { X } from 'lucide-vue-next'

const props = withDefaults(defineProps<{ title?: string; size?: 'sm' | 'md' | 'lg' | 'xl'; closable?: boolean }>(), {
  size: 'md',
  closable: true,
})
const open = defineModel<boolean>('open', { default: false })
const panel = ref<HTMLElement | null>(null)
let lastFocus: HTMLElement | null = null

function onKey(e: KeyboardEvent) {
  if (e.key === 'Escape' && props.closable) open.value = false
}

watch(open, async (v) => {
  if (v) {
    lastFocus = document.activeElement as HTMLElement
    document.addEventListener('keydown', onKey)
    await nextTick()
    // focus the first field, or the panel itself
    const first = panel.value?.querySelector<HTMLElement>('input, select, textarea, button:not([data-close])')
    ;(first ?? panel.value)?.focus()
  } else {
    document.removeEventListener('keydown', onKey)
    lastFocus?.focus()
  }
})

onBeforeUnmount(() => document.removeEventListener('keydown', onKey))

const width = { sm: 'max-w-sm', md: 'max-w-lg', lg: 'max-w-2xl', xl: 'max-w-5xl' }
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition duration-150"
      enter-from-class="opacity-0"
      leave-active-class="transition duration-100"
      leave-to-class="opacity-0"
    >
      <div v-if="open" class="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/50 p-4 sm:items-center" @mousedown.self="closable && (open = false)">
        <div
          ref="panel"
          role="dialog"
          aria-modal="true"
          tabindex="-1"
          class="flex max-h-[90vh] w-full flex-col rounded-2xl bg-white shadow-lg outline-none dark:bg-slate-900"
          :class="width[size]"
        >
          <header v-if="title || closable" class="flex items-center justify-between gap-4 border-b border-slate-100 px-5 py-4 dark:border-slate-800">
            <h2 class="text-base font-semibold">{{ title }}</h2>
            <button v-if="closable" data-close type="button" class="rounded-lg p-1 text-slate-500 hover:bg-slate-100 hover:text-slate-900 dark:hover:bg-slate-800" :aria-label="$t('common.close')" @click="open = false">
              <X class="size-4" />
            </button>
          </header>
          <div class="overflow-y-auto px-5 py-4"><slot /></div>
          <footer v-if="$slots.footer" class="flex flex-wrap justify-end gap-2 border-t border-slate-100 px-5 py-3 dark:border-slate-800">
            <slot name="footer" />
          </footer>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
