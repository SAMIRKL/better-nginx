export interface PhpPool {
  id: number
  php_version_id: number
  name: string
  ownership: 'managed' | 'discovered' | 'external'
  managed: boolean
  config_file: string | null
  file_id: number | null
  user: string | null
  group: string | null
  listen: string | null
  listen_type: 'unix' | 'tcp' | null
  listen_owner: string | null
  listen_group: string | null
  listen_mode: string | null
  listener_ok: boolean | null
  pm: 'static' | 'dynamic' | 'ondemand' | null
  pm_max_children: number | null
  pm_start_servers: number | null
  pm_min_spare_servers: number | null
  pm_max_spare_servers: number | null
  pm_max_requests: number | null
  pm_process_idle_timeout: string | null
  php_settings: Record<string, string>
  websites?: { id: number; name: string; primary_domain: string | null }[]
  updated_at: string
}

export interface PhpVersion {
  id: number
  branch: string
  version: string | null
  cli_version: string | null
  fpm_available: boolean
  fpm_binary: string | null
  cli_binary: string | null
  fpm_service: string | null
  fpm_status: string | null
  fpm_config_file: string | null
  ini_path: string | null
  pool_dirs: string[]
  extensions: string[]
  websites_count: number
  pools: PhpPool[]
  discovered_at: string | null
}

export interface PoolInput {
  name: string
  user: string
  group: string
  listen: string
  listen_owner: string | null
  listen_group: string | null
  listen_mode: string | null
  pm: 'static' | 'dynamic' | 'ondemand'
  pm_max_children: number
  pm_start_servers: number | null
  pm_min_spare_servers: number | null
  pm_max_spare_servers: number | null
  pm_max_requests: number | null
  pm_process_idle_timeout: string | null
  php_settings: Record<string, string>
}
