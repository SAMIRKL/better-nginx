import { defineStore } from 'pinia'
import { ref } from 'vue'

export interface ConfirmOptions {
  title: string
  message?: string
  confirmLabel?: string
  cancelLabel?: string
  danger?: boolean
  // for really destructive stuff: user has to type this text first
  requireText?: string
}

export const useConfirmStore = defineStore('confirm', () => {
  const open = ref(false)
  const options = ref<ConfirmOptions | null>(null)
  let resolver: ((v: boolean) => void) | null = null

  function ask(opts: ConfirmOptions): Promise<boolean> {
    options.value = opts
    open.value = true
    return new Promise((resolve) => {
      resolver = resolve
    })
  }

  function answer(value: boolean) {
    open.value = false
    resolver?.(value)
    resolver = null
  }

  return { open, options, ask, answer }
})
