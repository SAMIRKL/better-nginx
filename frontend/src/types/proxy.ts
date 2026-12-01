export type BalanceMethod = 'round_robin' | 'least_conn' | 'ip_hash' | 'hash' | 'random'

export interface UpstreamServer {
  address: string
  weight: number | null
  max_fails: number | null
  fail_timeout: string | null
  backup: boolean
  down: boolean
}

export interface Upstream {
  id: number
  name: string
  source: 'managed' | 'discovered'
  method: BalanceMethod
  hash_key: string | null
  consistent: boolean
  keepalive: number | null
  servers: UpstreamServer[]
  used_by: string[]
  file: { id: number; path: string; ownership: string } | null
  updated_at: string
}

export interface UpstreamList {
  upstreams: Upstream[]
  methods: { name: BalanceMethod; available: boolean }[]
  keepalive: boolean
  active_health_checks: boolean
}

export interface ProxyRoute {
  path: string
  match: 'prefix' | 'exact'
  target: string | null
  upstream_id: number | null
  upstream?: string | null
  websocket: boolean
  strip_prefix: boolean
}

export interface ProxyHeader {
  name: string
  value: string
}
