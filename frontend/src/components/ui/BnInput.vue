<script setup lang="ts">
import { useId } from 'vue'

const props = withDefaults(
  defineProps<{
    label?: string
    type?: string
    placeholder?: string
    error?: string
    help?: string
    mono?: boolean
    disabled?: boolean
    required?: boolean
    autocomplete?: string
    // for inputs without a visible label (rows of a list); lands on the <input>, not the wrapper
    ariaLabel?: string
    // paths/domains/ports should stay LTR in the persian ui
    ltr?: boolean
  }>(),
  { type: 'text' },
)
const model = defineModel<string | number | null>()
const id = useId()
</script>

<template>
  <div>
    <label v-if="label" :for="id" class="block text-sm font-medium text-slate-700 dark:text-slate-300">
      {{ label }}<span v-if="required" class="text-red-600"> *</span>
    </label>
    <div class="relative" :class="label ? 'mt-1' : ''">
      <input
        :id="id"
        v-model="model"
        :type="type"
        :placeholder="placeholder"
        :disabled="disabled"
        :required="required"
        :autocomplete="autocomplete"
        :aria-label="ariaLabel"
        :aria-invalid="!!error || undefined"
        :aria-describedby="error || help ? id + '-desc' : undefined"
        :dir="props.ltr || props.mono ? 'ltr' : undefined"
        class="w-full rounded-lg border bg-white px-3 py-2 text-sm text-slate-900 placeholder-slate-400 outline-none focus:border-slate-900 focus:ring-1 focus:ring-slate-900 disabled:bg-slate-50 disabled:text-slate-500 dark:bg-slate-950 dark:text-slate-100 dark:focus:border-slate-300 dark:focus:ring-slate-300 dark:disabled:bg-slate-900"
        :class="[error ? 'border-red-500' : 'border-slate-300 dark:border-slate-700', mono ? 'font-mono' : '', $slots.trailing ? 'pe-16' : '']"
      />
      <div v-if="$slots.trailing" class="absolute inset-y-0 end-0 flex items-center"><slot name="trailing" /></div>
    </div>
    <p v-if="error" :id="id + '-desc'" class="mt-1 text-xs text-red-600">{{ error }}</p>
    <p v-else-if="help" :id="id + '-desc'" class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ help }}</p>
  </div>
</template>
