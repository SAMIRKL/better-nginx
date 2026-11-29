import { describe, it, expect, beforeEach, vi } from 'vitest'
import { freshPinia } from './setup'
import { useToastStore } from '@/stores/toast'
import { useConfirmStore } from '@/stores/confirm'
import { useUiStore } from '@/stores/ui'

describe('toast store', () => {
  beforeEach(() => {
    freshPinia()
    vi.useFakeTimers()
  })

  it('pushes and auto dismisses', () => {
    const toast = useToastStore()
    toast.success('Saved')
    expect(toast.items).toHaveLength(1)
    vi.advanceTimersByTime(5000)
    expect(toast.items).toHaveLength(0)
  })

  it('keeps errors longer than success toasts', () => {
    const toast = useToastStore()
    toast.error('Boom')
    vi.advanceTimersByTime(5000)
    expect(toast.items).toHaveLength(1)
    vi.advanceTimersByTime(5000)
    expect(toast.items).toHaveLength(0)
  })
})

describe('confirm store', () => {
  beforeEach(() => freshPinia())

  it('resolves with the answer', async () => {
    const confirm = useConfirmStore()
    const p = confirm.ask({ title: 'Delete?' })
    expect(confirm.open).toBe(true)
    confirm.answer(true)
    await expect(p).resolves.toBe(true)
    expect(confirm.open).toBe(false)
  })
})

describe('ui store', () => {
  beforeEach(() => {
    vi.useRealTimers()
    localStorage.clear()
    freshPinia()
  })

  it('switches to rtl for persian', async () => {
    const ui = useUiStore()
    ui.locale = 'fa'
    await Promise.resolve()
    await new Promise((r) => setTimeout(r))
    expect(document.documentElement.dir).toBe('rtl')
    expect(localStorage.getItem('bn.locale')).toBe('fa')
    ui.locale = 'en'
    await new Promise((r) => setTimeout(r))
    expect(document.documentElement.dir).toBe('ltr')
  })

  it('applies dark class', async () => {
    const ui = useUiStore()
    ui.theme = 'dark'
    await new Promise((r) => setTimeout(r))
    expect(document.documentElement.classList.contains('dark')).toBe(true)
  })
})
