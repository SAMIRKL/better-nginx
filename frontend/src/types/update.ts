export interface UpdateStep {
  at: string
  message: string
  error?: boolean
}

export interface UpdateState {
  id: string
  kind: 'update' | 'rollback'
  status: 'running' | 'succeeded' | 'failed' | 'interrupted'
  from: string
  to: string
  started_at: string
  finished_at?: string
  error?: string
  rolled_back: boolean
  snapshot?: string
  steps: UpdateStep[]
}

export interface UpdateStatus {
  current: string
  agent_version: string
  panel_version: string
  state: UpdateState | null
  packages: string[]
  incoming_dir: string
  release_key: boolean
  feed_configured: boolean
  history: UpdateState[]
}

// what the agent read from a verified package
export interface UpdatePackage {
  name: string
  version: string
  arch: string
  built_at: string
  commit: string
  changelog: string
  size: number
  sha256: string
  current: string
  newer: boolean
}

export type FeedCheck =
  | { configured: false }
  | { configured: true; version: string; current: string; newer: boolean; released_at: string | null; changelog: string; file: string; sha256: string | null }
