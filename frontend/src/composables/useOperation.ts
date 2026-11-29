import { ref, onBeforeUnmount } from 'vue'
import { api } from '@/services/api'
import type { Operation } from '@/types/api'

/**
 * Polls /operations/{id} until the job is done. 1s while running is plenty,
 * the jobs we track take seconds to minutes.
 */
export function useOperation() {
  const operation = ref<Operation | null>(null)
  const polling = ref(false)
  let timer: ReturnType<typeof setTimeout> | null = null
  let stopped = false

  function stop() {
    stopped = true
    polling.value = false
    if (timer) clearTimeout(timer)
  }

  function track(id: string, intervalMs = 1000): Promise<Operation> {
    stopped = false
    polling.value = true
    return new Promise((resolve, reject) => {
      const tick = async () => {
        if (stopped) return
        try {
          const op = await api.get<Operation>(`/operations/${id}`)
          operation.value = op
          if (op.status === 'succeeded' || op.status === 'failed') {
            polling.value = false
            resolve(op)
            return
          }
        } catch (e) {
          polling.value = false
          reject(e)
          return
        }
        timer = setTimeout(tick, intervalMs)
      }
      tick()
    })
  }

  onBeforeUnmount(stop)

  return { operation, polling, track, stop }
}
