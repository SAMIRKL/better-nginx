export type Confidence = 'full' | 'partial' | 'failed'
export type Ownership = 'managed' | 'discovered' | 'external'

export interface DiscoveryWarning {
  type: string
  message: string
  file?: string
  line?: number
}

export interface DiscoveredConfiguration {
  id: number
  configuration_file_id: number | null
  path: string
  role: string | null
  ownership: Ownership | null
  is_enabled: boolean | null
  is_symlink: boolean | null
  real_path: string | null
  sha256: string | null
  server_blocks: number
  domains: string[]
  listen: string[]
  roots: string[]
  php_fpm_refs: string[]
  upstream_refs: string[]
  includes: string[]
  confidence: Confidence
  status: 'discovered' | 'imported' | 'managed' | 'external' | 'unknown' | 'invalid'
  warnings: string[]
}

export interface DiscoverySummary {
  files: number
  loaded_files: number
  server_blocks: number
  enabled_server_blocks: number
  domains: number
  upstreams: number
  certificates: number
  php_versions: number
  php_pools: number
  fpm_services: number
  invalid_files: number
  partial_files: number
  unknown_files: number
  warnings: number
}

export interface DiscoveryRun {
  id: number
  status: 'running' | 'completed' | 'partial' | 'failed'
  nginx_found: boolean
  nginx_version: string | null
  summary: DiscoverySummary | null
  warnings_count: number
  error: string | null
  operation_id: string | null
  started_at: string | null
  finished_at: string | null
  nginx?: {
    binary: string
    version: string | null
    edition: string | null
    conf_path: string
    conf_dir: string
    prefix: string
    unit: string | null
    running: boolean
    modules: string[]
    dynamic_modules: string[]
    built_with: string | null
  } | null
  dump_exit_code?: number | null
  dump_stderr?: string | null
  warnings?: DiscoveryWarning[]
  capabilities?: Record<string, 'available' | 'unavailable' | 'unknown'>
  configurations?: DiscoveredConfiguration[]
  services?: { unit: string; kind: string; active_state: string | null; sub_state: string | null }[]
}

export interface ImportCandidate {
  key: string
  file: string
  line: number
  server_names: string[]
  listen: string[]
  type: string
  ssl: boolean
  root: string | null
  loaded: boolean
  confidence: Confidence | null
  ownership: Ownership | null
  imported_website_id: number | null
  importable: boolean
  reason: string | null
}

export interface ConfigFile {
  id: number
  path: string
  real_path: string | null
  is_symlink: boolean
  ownership: Ownership
  role: string
  sha256: string | null
  size: number | null
  mtime: string | null
  parse_status: Confidence | null
  is_enabled: boolean
  exists_on_disk: boolean
  writable: boolean
  content?: string
  parse_errors?: { message: string; line: number; column: number }[]
  analysis?: { server_blocks: number; domains: string[]; includes: string[]; confidence: Confidence; status: string; warnings: string[] } | null
  websites?: { id: number; name: string; source: string }[]
  // why the editor can't change it (null = editable)
  edit_blocked?: string | null
}

export interface FileVersion {
  id: number
  deployment_id: number
  summary: string
  user: string | null
  at: string
  sha256: string | null
  exists: boolean
  current: boolean
  stats: { added: number; removed: number }
}

// ---- config engine

export interface DiffLine {
  type: ' ' | '-' | '+'
  old: number | null
  new: number | null
  text: string
}

export interface DiffHunk {
  old_start: number
  new_start: number
  lines: DiffLine[]
}

export type DeploymentStatus =
  | 'pending' | 'running' | 'succeeded' | 'tested' | 'failed_validation' | 'failed_test'
  | 'failed_reload' | 'failed_write' | 'conflict' | 'failed'

export interface Deployment {
  id: number
  status: DeploymentStatus
  target: 'nginx' | 'php'
  trigger: string
  summary: string | null
  test_only: boolean
  restore_status: 'not_needed' | 'restored' | 'restored_but_invalid' | 'restore_failed' | null
  files: string[]
  user: { id: number; name: string } | null
  operation_id: string | null
  started_at: string | null
  finished_at: string | null
  created_at: string
}

export interface DeploymentDetail extends Deployment {
  test_output: string | null
  reload_output: string | null
  errors: string[]
  warnings: string[]
  conflicts: string[]
  restore_test: { ok: boolean; output: string } | null
  can_rollback: boolean
  snapshot_id: number | null
  changes: {
    path: string
    existed_before: boolean
    exists_after: boolean
    stats: { added: number; removed: number }
    hunks: DiffHunk[]
  }[]
}

export interface FileDiff {
  path: string
  ownership: Ownership
  managed_sha256: string | null
  disk_sha256: string | null
  exists_on_disk: boolean
  identical: boolean
  stats: { added: number; removed: number }
  hunks: DiffHunk[]
}

export interface Integration {
  managed_dir: string | null
  conf_path: string | null
  status: 'present' | 'needed' | 'manual' | 'unknown'
  hook_path?: string | null
  via?: 'hook' | 'main_config' | 'other_file'
  include?: string
  reason?: string
  suggested_line?: string
}
