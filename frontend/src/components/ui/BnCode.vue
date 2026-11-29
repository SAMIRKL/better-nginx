<script setup lang="ts">
import { ref } from 'vue'
import { Copy, Check } from 'lucide-vue-next'

const props = defineProps<{ code: string; maxHeight?: string }>()
const copied = ref(false)

async function copy() {
  try {
    await navigator.clipboard.writeText(props.code)
    copied.value = true
    setTimeout(() => (copied.value = false), 1500)
  } catch {
    // clipboard api needs https, on plain http just ignore
  }
}
</script>

<template>
  <div class="group relative" dir="ltr">
    <pre
      class="scrollbar-thin overflow-auto rounded-xl bg-slate-950 p-4 font-mono text-xs leading-relaxed text-slate-100"
      :style="{ maxHeight: maxHeight ?? '28rem' }"
    ><code>{{ code }}</code></pre>
    <button
      type="button"
      class="absolute end-2 top-2 rounded-md bg-slate-800 p-1.5 text-slate-300 opacity-0 transition group-hover:opacity-100 focus-visible:opacity-100"
      :aria-label="$t('common.copy')"
      @click="copy"
    >
      <Check v-if="copied" class="size-3.5" />
      <Copy v-else class="size-3.5" />
    </button>
  </div>
</template>
