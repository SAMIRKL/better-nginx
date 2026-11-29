import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, ApiError } from '@/services/api'
import { useToastStore } from '@/stores/toast'
import { useConfirmStore } from '@/stores/confirm'
import { useSystemStore } from '@/stores/system'

interface ControlResult {
  ok: boolean
  output?: string
  status?: string
}

// reload / restart / test are used from the dashboard, palette and services page
export function useNginxActions() {
  const { t } = useI18n()
  const toast = useToastStore()
  const confirm = useConfirmStore()
  const system = useSystemStore()
  const busy = ref<string | null>(null)

  async function run(action: 'test' | 'reload' | 'restart') {
    if (action === 'restart') {
      const ok = await confirm.ask({
        title: t('nginx.restartConfirmTitle'),
        message: t('nginx.restartConfirmText'),
        confirmLabel: t('nginx.restart'),
        danger: true,
      })
      if (!ok) return null
    }
    busy.value = action
    try {
      const res = await api.post<ControlResult>(`/nginx/${action}`)
      if (action === 'test') toast.success(t('nginx.testOk'), res.output)
      else toast.success(action === 'reload' ? t('nginx.reloaded') : t('nginx.restarted'))
      return res
    } catch (e) {
      const err = e as ApiError
      const details = (err.errors as { details?: { output?: string } })?.details?.output
      toast.error(action === 'test' ? t('nginx.testFailed') : t('nginx.actionFailed'), details || err.message)
      return null
    } finally {
      busy.value = null
      system.refresh()
    }
  }

  return { busy, run }
}
