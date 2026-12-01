<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import type * as Api from 'monaco-editor/editor/editor.api.js'

/**
 * Monaco, loaded on first use (it's big, the rest of the panel never pays for it).
 * v-model is the text; markers are parser / nginx -t errors to underline.
 */
const props = withDefaults(defineProps<{
  language?: 'nginx' | 'ini' | 'plaintext'
  readOnly?: boolean
  markers?: { line: number; column?: number; message: string }[]
  height?: string
  ariaLabel?: string
}>(), { language: 'nginx', readOnly: false, markers: () => [], height: '60vh', ariaLabel: undefined })
const model = defineModel<string>({ default: '' })
const emit = defineEmits<{ save: [] }>()

const el = ref<HTMLDivElement | null>(null)
const editor = shallowRef<Api.editor.IStandaloneCodeEditor | null>(null)
const failed = ref(false)
let monacoApi: typeof Api | null = null
let themeObserver: MutationObserver | null = null

const dark = () => document.documentElement.classList.contains('dark')

onMounted(async () => {
  try {
    monacoApi = (await import('@/lib/monaco')).monaco
  } catch {
    // keep the page usable without the editor, see the textarea fallback below
    failed.value = true
    return
  }
  if (!el.value) return
  editor.value = monacoApi.editor.create(el.value, {
    value: model.value,
    language: props.language,
    readOnly: props.readOnly,
    theme: dark() ? 'vs-dark' : 'vs',
    automaticLayout: true,
    minimap: { enabled: false },
    fontFamily: 'JetBrains Mono Variable, ui-monospace, monospace',
    fontSize: 13,
    tabSize: 4,
    insertSpaces: true,
    scrollBeyondLastLine: false,
    renderWhitespace: 'selection',
    ariaLabel: props.ariaLabel,
  })
  editor.value.onDidChangeModelContent(() => {
    const v = editor.value!.getValue()
    if (v !== model.value) model.value = v
  })
  // ctrl/cmd+s saves instead of the browser's "save page"
  editor.value.addCommand(monacoApi.KeyMod.CtrlCmd | monacoApi.KeyCode.KeyS, () => emit('save'))
  applyMarkers()
  themeObserver = new MutationObserver(() => monacoApi?.editor.setTheme(dark() ? 'vs-dark' : 'vs'))
  themeObserver.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] })
})

watch(model, (v) => {
  if (editor.value && v !== editor.value.getValue()) editor.value.setValue(v)
})
watch(() => props.readOnly, (v) => editor.value?.updateOptions({ readOnly: v }))
watch(() => props.markers, applyMarkers, { deep: true })

function applyMarkers() {
  const m = editor.value?.getModel()
  if (!m || !monacoApi) return
  monacoApi.editor.setModelMarkers(m, 'bn', props.markers.map((x) => ({
    severity: monacoApi!.MarkerSeverity.Error,
    message: x.message,
    startLineNumber: x.line,
    endLineNumber: x.line,
    startColumn: x.column ?? 1,
    endColumn: x.column ? x.column + 1 : m.getLineMaxColumn(Math.min(x.line, m.getLineCount())),
  })))
}

function revealLine(line: number) {
  editor.value?.revealLineInCenter(line)
  editor.value?.setPosition({ lineNumber: line, column: 1 })
  editor.value?.focus()
}

defineExpose({ revealLine })

onBeforeUnmount(() => {
  themeObserver?.disconnect()
  editor.value?.getModel()?.dispose()
  editor.value?.dispose()
})
</script>

<template>
  <div class="overflow-hidden rounded-xl border border-slate-200 dark:border-slate-800" dir="ltr">
    <textarea v-if="failed" v-model="model" :readonly="readOnly" :aria-label="ariaLabel" class="block w-full bg-white p-3 font-mono text-xs dark:bg-slate-950 dark:text-slate-100" :style="{ height }" spellcheck="false" />
    <div v-else ref="el" :style="{ height }" />
  </div>
</template>
