import type { Paginated } from './api'

export interface Availability {
  available: boolean
  reason?: string | null
}

// what the collector could read on its last run (null = it never ran)
export type MonitoringAvailability = Partial<Record<'system' | 'stub_status' | 'php' | 'error_logs', Availability>> & { checked_at?: string }

export type MetricName =
  | 'cpu.usage' | 'cpu.load1' | 'mem.used_percent' | 'mem.used' | 'swap.used' | 'disk.used_percent'
  | 'net.rx_rate' | 'net.tx_rate' | 'nginx.active' | 'nginx.reading' | 'nginx.writing' | 'nginx.waiting' | 'nginx.rps'
  | 'php.workers' | 'php.memory' | 'nginx.error_lines'

export type Range = '1h' | '6h' | '24h' | '7d' | '30d'

export interface Series {
  label: string | null
  // [unix ms, value]
  points: [number, number][]
}

export interface SeriesResponse {
  series: Partial<Record<MetricName, Series[]>>
  range: Range
  availability: MonitoringAvailability | null
  retention_days: number
}

export interface MonitoringStatus {
  availability: MonitoringAvailability | null
  retention_days: number
  status_endpoint: {
    url: string | null
    answering: boolean
    reason: string | null
    module: 'available' | 'unavailable' | 'unknown'
    managed_file: string | null
  }
  not_available: Record<string, string>
}

type Block<T> = (T & { available: true }) | { available: false; reason: string }

export interface StubStatus {
  available: boolean
  reason?: string | null
  active?: number
  reading?: number
  writing?: number
  waiting?: number
  requests?: number
  accepts?: number
  handled?: number
}

export interface Disk {
  mount: string
  device: string
  fs_type: string
  total: number
  used: number
  free: number
}

export interface DashboardData {
  nginx: Block<{
    installed: boolean
    running: boolean
    version: string | null
    edition: string | null
    stub_status: StubStatus
    rps: { value: number; at: string } | null
  }>
  system: Block<{
    cpu: { usage_percent: number | null; cores: number; load1: number; load5: number; load15: number }
    memory: { total: number; available: number; used: number; swap_total: number; swap_used: number }
    uptime_seconds: number | null
    disks: Disk[]
    network: { rx_rate: number; tx_rate: number; interfaces: string[] } | null
  }>
  websites: { total: number; enabled: number; disabled: number; error: number; managed: number }
  certificates: {
    total: number
    expired: number
    expiring_soon: { id: number; name: string; domains: string[] | null; days_left: number | null; not_after: string; auto_renew: boolean }[]
  }
  php: Block<{
    versions: { id: number; branch: string; version: string; fpm_service: string | null; fpm_status: string | null; running: boolean; workers: number; pools: number }[]
  }>
  services: Block<{ init: string; systemd: boolean; units: { unit: string; kind: string; active_state: string; sub_state: string }[] }>
  errors: Block<{ lines: { path: string; time: string; level: string; text: string }[]; files_checked: number }>
  notifications: { unread: number; recent: { id: number; level: NotificationLevel; title: string; category: string | null; created_at: string }[] }
  monitoring: MonitoringAvailability | null
  at: string
}

export type NotificationLevel = 'info' | 'warning' | 'error' | 'critical'

export interface PanelNotification {
  id: number
  level: NotificationLevel
  title: string
  message: string | null
  category: string | null
  context: Record<string, unknown>
  read: boolean
  read_at: string | null
  created_at: string
}

export interface NotificationList {
  notifications: Paginated<PanelNotification>
  unread: number
  categories: string[]
}

export interface LogFile {
  path: string
  name: string
  size: number
  mtime: number
  compressed: boolean
  rotated: boolean
  kind: 'access' | 'error' | 'other'
  website: { id: number; name: string; domain: string } | null
  live_path: string
}

export interface LogList {
  files: LogFile[]
  roots: string[]
  logrotate: string | null
}

export interface LogLine {
  offset: number
  text: string
}

export interface LogRead {
  path: string
  size: number
  lines: LogLine[]
  start_offset: number
  end_offset: number
  exhausted: boolean
  rotated: boolean
  compressed: boolean
}
