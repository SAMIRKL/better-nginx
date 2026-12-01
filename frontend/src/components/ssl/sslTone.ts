import type { CertificateStatus } from '@/types/ssl'

export function certificateTone(status: CertificateStatus): 'success' | 'warning' | 'danger' | 'neutral' | 'info' {
  return ({ valid: 'success', expiring: 'warning', expired: 'danger', failed: 'danger', pending: 'info', unknown: 'neutral' } as const)[status]
}
