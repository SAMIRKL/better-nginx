import { defineStore } from 'pinia'
import { ref } from 'vue'
import { api } from '@/services/api'

export interface Health {
  agent: { available: boolean; error?: string | null; version?: string | null }
  nginx: { installed: boolean; version: string | null; edition: string | null; status: string | null }
  discovery: { last_run_at: string | null; status: string | null }
  version: string
  unread_notifications: number
}

// polled by the shell so every page knows if the agent is up
export const useSystemStore = defineStore('system', () => {
  const health = ref<Health | null>(null)
  let timer: ReturnType<typeof setInterval> | null = null

  async function refresh() {
    try {
      health.value = await api.get<Health>('/system/health')
    } catch {
      // keep the last value, the topbar shows a stale state
    }
  }

  function startPolling() {
    if (timer) return
    refresh()
    timer = setInterval(refresh, 30_000)
  }

  function stopPolling() {
    if (timer) clearInterval(timer)
    timer = null
  }

  return { health, refresh, startPolling, stopPolling }
})
