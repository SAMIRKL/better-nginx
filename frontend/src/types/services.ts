export interface ServiceUnit {
  unit: string
  kind: 'nginx' | 'php-fpm' | 'better-nginx' | 'other'
  active_state: string
  sub_state: string
  unit_file_state: string
  main_pid: number | null
  exec_path: string | null
  php_version: { id: number; branch: string } | null
  websites: number
  actions: ('start' | 'stop' | 'restart' | 'reload')[]
  note: string | null
}

export interface ServiceList {
  init: 'systemd' | 'none'
  available: boolean
  units: ServiceUnit[]
}
