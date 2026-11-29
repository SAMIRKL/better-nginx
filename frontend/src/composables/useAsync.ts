import { ref, shallowRef } from 'vue'
import { ApiError } from '@/services/api'

/**
 * Tiny loader helper: data + loading + error for a page/section.
 */
export function useAsync<T>(fn: () => Promise<T>, opts: { immediate?: boolean } = {}) {
  const data = shallowRef<T | null>(null)
  const loading = ref(false)
  const error = ref<ApiError | null>(null)

  async function run() {
    loading.value = true
    error.value = null
    try {
      data.value = await fn()
    } catch (e) {
      error.value = e instanceof ApiError ? e : new ApiError(String(e), 0, null)
    } finally {
      loading.value = false
    }
    return data.value
  }

  if (opts.immediate !== false) run()

  return { data, loading, error, run, reload: run }
}
