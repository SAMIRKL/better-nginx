export type Capability = 'available' | 'unavailable' | 'unknown'

export interface SecuritySettings {
  ip_rules: { action: 'allow' | 'deny'; source: string }[]
  ip_default: 'allow' | 'deny'
  // password is only sent, never received
  basic_auth: { enabled: boolean; realm: string; users: { username: string; password?: string }[] }
  rate_limit: { enabled: boolean; rate: string; burst: number; nodelay: boolean }
  conn_limit: { enabled: boolean; per_ip: number }
  headers: {
    frame_options: 'DENY' | 'SAMEORIGIN' | null
    nosniff: boolean
    referrer_policy: string | null
    permissions_policy: string | null
    csp: string | null
    hsts: { enabled: boolean; max_age: number; include_subdomains: boolean; preload: boolean }
  }
  tls_profile: 'intermediate' | 'modern'
  block_hidden: boolean
  block_sensitive: boolean
  path_rules: { path: string; action: 'deny' | 'allow_ips'; ips: string[] }[]
}

export interface WebsiteSecurity {
  settings: SecuritySettings
  editable: boolean
  ssl: boolean
  auth_file: string
  capabilities: Record<'auth_basic' | 'limit_req' | 'limit_conn' | 'access' | 'geo' | 'map', Capability>
}

export type Severity = 'high' | 'medium' | 'low' | 'info'

export interface Finding {
  code: string
  severity: Severity
  params: Record<string, string | number | null>
  fixable: boolean
  website: { id: number; name: string; domain: string } | null
}

export interface AuditResult {
  checked_websites: number
  findings: Finding[]
  counts: Record<Severity, number>
  at: string
}
