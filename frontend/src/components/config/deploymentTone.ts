import type { DeploymentStatus } from '@/types/discovery'

export function deploymentTone(s: DeploymentStatus): 'success' | 'warning' | 'danger' | 'info' | 'neutral' {
  switch (s) {
    case 'succeeded':
    case 'tested':
      return 'success'
    case 'pending':
    case 'running':
      return 'info'
    case 'conflict':
    case 'failed_validation':
      return 'warning'
    default:
      return 'danger'
  }
}
