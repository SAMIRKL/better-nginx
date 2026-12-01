import type { Paginated } from './api'

export type BackupComponent = 'nginx_managed' | 'nginx' | 'php' | 'certs' | 'panel'

export interface Backup {
  id: number
  name: string
  type: 'manual' | 'scheduled' | 'pre_deploy' | 'pre_restore' | 'pre_update' | 'imported'
  status: 'pending' | 'completed' | 'failed' | 'restored' | 'missing'
  archive_id: string | null
  components: BackupComponent[] | null
  note: string | null
  size: number | null
  sha256: string | null
  file_count: number | null
  integrity: 'passed' | 'failed' | null
  verified_at: string | null
  error: string | null
  user: string | null
  automatic: boolean
  created_at: string
}

export interface BackupList {
  backups: Paginated<Backup>
  // the agent couldn't be asked, so the list may be stale
  warning: string | null
}

export interface BackupSettings {
  schedule: 'off' | 'daily' | 'weekly'
  schedule_hour: number
  components: BackupComponent[]
  retention_count: number
  before_deploy: boolean
  available_components: BackupComponent[]
  restorable: BackupComponent[]
  panel_export_ready: boolean
}
