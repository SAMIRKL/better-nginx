import { createI18n } from 'vue-i18n'
import en from './locales/en'
import fa from './locales/fa'

function initialLocale(): 'en' | 'fa' {
  try {
    return localStorage.getItem('bn.locale') === 'fa' ? 'fa' : 'en'
  } catch {
    return 'en'
  }
}

export const i18n = createI18n({
  legacy: false,
  locale: initialLocale(),
  fallbackLocale: 'en',
  messages: { en, fa },
  // persian digits look odd next to ports/paths, keep latin numbers everywhere
  numberFormats: {
    en: { decimal: { style: 'decimal', maximumFractionDigits: 1 } },
    fa: { decimal: { style: 'decimal', maximumFractionDigits: 1, numberingSystem: 'latn' } as Intl.NumberFormatOptions },
  },
})

export default i18n
