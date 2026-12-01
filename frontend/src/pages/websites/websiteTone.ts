import type { WebsiteStatus } from '@/types/website'

export function websiteTone(status: WebsiteStatus): 'success' | 'neutral' | 'warning' | 'danger' {
  return { enabled: 'success', disabled: 'neutral', pending: 'warning', error: 'danger' }[status] as 'success' | 'neutral' | 'warning' | 'danger'
}
