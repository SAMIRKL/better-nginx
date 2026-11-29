import { config } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { i18n } from '@/i18n'

// every mounted component gets i18n, pinia is reset per test
config.global.plugins = [i18n]

export function freshPinia() {
  const pinia = createPinia()
  setActivePinia(pinia)
  return pinia
}
