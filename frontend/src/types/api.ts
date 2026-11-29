// shape of every response from the laravel api (negartarh/apiwrapper)
export interface Envelope<T> {
  status: number
  message: string
  data: T
  errors: unknown
  execution?: string
  version?: string
}

export interface Paginated<T> {
  data: T[]
  current_page: number
  last_page: number
  per_page: number
  total: number
  from: number | null
  to: number | null
}

export interface OperationRef {
  operation_id: string
  status: string
}

export interface Operation {
  id: string
  type: string
  status: 'queued' | 'running' | 'succeeded' | 'failed'
  progress: number
  log: { at: string; message: string }[]
  result: Record<string, unknown> | null
  error: string | null
  started_at: string | null
  finished_at: string | null
  created_at: string
}

export interface User {
  id: number
  name: string
  username: string
  email: string | null
  role: string
  locale: 'en' | 'fa'
  last_login_at: string | null
  last_login_ip: string | null
  password_changed_at: string | null
}
