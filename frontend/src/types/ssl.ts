export type CertificateStatus = 'valid' | 'expiring' | 'expired' | 'pending' | 'failed' | 'unknown'

export interface Certificate {
  id: number
  name: string
  source: 'acme' | 'imported' | 'discovered'
  status: CertificateStatus
  domains: string[]
  issuer: string | null
  not_before: string | null
  not_after: string | null
  days_left: number | null
  key_type: string | null
  managed: boolean
  certbot: boolean
  auto_renew: boolean
  can_renew: boolean
  challenge: 'http-01' | 'dns-01' | null
  last_renewed_at: string | null
  last_error: string | null
  websites_count: number
  created_at: string
}

export interface CertificateEvent {
  id: number
  action: 'issue' | 'renew' | 'import' | 'assign' | 'inspect'
  status: 'success' | 'failure'
  message: string | null
  log: string[]
  created_at: string
}

export interface CertificateDetail extends Certificate {
  subject: string | null
  serial: string | null
  fingerprint_sha256: string | null
  cert_path: string | null
  key_path: string | null
  chain_path: string | null
  acme_directory: string | null
  acme_email: string | null
  acme_key_type: string | null
  dns_provider: { id: number; name: string; driver: string } | null
  last_renew_attempt_at: string | null
  websites: { id: number; name: string; primary_domain: string | null; status: string; https_redirect: boolean }[]
  events: CertificateEvent[]
}

export interface SslOptions {
  directories: { key: string; url: string }[]
  default_directory: string
  email: string | null
  dns_providers: { id: number; name: string; driver: string }[]
  key_types: string[]
  renew_days: number
  ssl: string
  acme_webroot: string | null
  websites: { id: number; name: string; primary_domain: string | null; domains: string[]; certificate: string | null }[]
}

export interface DomainCheck {
  domain: string
  resolves: boolean
  addresses: string[]
  points_here: boolean | null
  http_reached: boolean
  http_error: string | null
}

export interface DnsProvider {
  id: number
  name: string
  driver: string
  zone_id: string | null
  certificates: number
  created_at: string
}
