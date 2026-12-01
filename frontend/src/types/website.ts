import type { Deployment } from './discovery'

export type WebsiteStatus = 'pending' | 'enabled' | 'disabled' | 'error'

export interface WebsiteTemplate {
  name: string
  version: number
  type: 'static' | 'php' | 'proxy' | 'custom'
  label: string
  description: string | null
  fields: ('root' | 'php' | 'proxy')[]
  websocket: boolean
}

export interface Website {
  id: number
  name: string
  slug: string
  type: string
  template: string | null
  template_version: number | null
  source: 'managed' | 'imported'
  status: WebsiteStatus
  managed: boolean
  primary_domain: string | null
  domains: string[]
  ssl: boolean
  certificate: { id: number; name: string; status: string; not_after: string | null } | null
  https_redirect: boolean
  document_root: string | null
  php: string | null
  proxy_target: string | null
  last_error: { deployment_id: number; status: string; at: string } | null
  last_deployed_at: string | null
  created_at: string
}

export interface WebsiteDetail extends Website {
  http2: boolean
  php_pool: { id: number; name: string; listen: string; listener_ok: boolean | null } | null
  php_pool_id: number | null
  upstream_id: number | null
  certificate_id: number | null
  settings: {
    proxy_target: string | null
    websocket: boolean | null
    client_max_body_size: string | null
    ipv6: boolean
    proxy_connect_timeout: string | null
    proxy_read_timeout: string | null
    proxy_send_timeout: string | null
    proxy_buffering: boolean | null
    proxy_cache: boolean
    proxy_cache_valid: string | null
    proxy_headers: import('./proxy').ProxyHeader[]
  }
  routes: import('./proxy').ProxyRoute[]
  custom_directives: string | null
  custom_config: string | null
  access_log: string | null
  error_log: string | null
  file: { id: number; path: string; ownership: string; is_enabled: boolean } | null
  virtual_hosts: { file: string | null; line: number | null; server_names: string[]; listen: string[]; ssl: boolean; root: string | null }[]
  deployments: Deployment[]
}

export interface WebsiteOptions {
  php: { id: number; branch: string; version: string | null; pools: { id: number; name: string; listen: string; listener_ok: boolean | null; user: string | null }[] }[]
  certificates: { id: number; name: string; domains: string[]; status: string; not_after: string | null }[]
  upstreams: { id: number; name: string; source: string }[]
  web_root: string
  capabilities: Record<string, string>
  integration: { status: string; reason?: string; hook_path?: string | null; suggested_line?: string }
}

// what the form edits, same keys as the api
export interface WebsiteInput {
  name: string
  template: string
  domains: string[]
  document_root: string | null
  php_pool_id: number | null
  proxy_target: string | null
  upstream_id: number | null
  certificate_id: number | null
  https_redirect: boolean
  http2: boolean
  ipv6: boolean
  websocket: boolean | null
  client_max_body_size: string | null
  custom_directives: string | null
  custom_config: string | null
  proxy_connect_timeout: string | null
  proxy_read_timeout: string | null
  proxy_send_timeout: string | null
  proxy_buffering: boolean | null
  proxy_cache: boolean
  proxy_cache_valid: string | null
  proxy_headers: import('./proxy').ProxyHeader[]
  routes: import('./proxy').ProxyRoute[]
}

export interface WebsitePreview {
  path: string
  content: string
  stats: { added: number; removed: number }
  hunks: import('./discovery').DiffHunk[]
  conflicts: { domain: string; blocking: boolean; website_id: number | null; website: string | null; file: string | null }[]
}

export interface WebsiteActionResult {
  website: Website | null
  deployment_id: number | null
  operation_id: string | null
}
