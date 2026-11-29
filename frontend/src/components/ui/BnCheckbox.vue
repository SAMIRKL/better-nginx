<script setup lang="ts">
defineProps<{ label?: string; disabled?: boolean }>()
const model = defineModel<boolean>({ default: false })
</script>

<template>
  <label class="flex items-center gap-2 text-sm text-slate-600 dark:text-slate-300">
    <input
      v-model="model"
      type="checkbox"
      :disabled="disabled"
      class="size-4 rounded border-slate-300 accent-slate-900 focus:ring-slate-900 dark:accent-slate-100"
    />
    <slot>{{ label }}</slot>
  </label>
</template>
