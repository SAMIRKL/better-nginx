import axios, { AxiosError, type AxiosRequestConfig } from 'axios'
import type { Envelope } from '@/types/api'

export class ApiError extends Error {
  status: number
  errors: unknown
  constructor(message: string, status: number, errors: unknown) {
    super(message)
    this.name = 'ApiError'
    this.status = status
    this.errors = errors
  }

  // field -> first message, for forms
  get fieldErrors(): Record<string, string> {
    const out: Record<string, string> = {}
    if (this.errors && typeof this.errors === 'object' && !Array.isArray(this.errors)) {
      for (const [key, val] of Object.entries(this.errors as Record<string, unknown>)) {
        if (Array.isArray(val) && typeof val[0] === 'string') out[key] = val[0]
        else if (typeof val === 'string') out[key] = val
      }
    }
    return out
  }

  // agent errors come back with {code, details}
  get code(): string | undefined {
    const e = this.errors as { code?: string } | null
    return e && typeof e === 'object' ? e.code : undefined
  }
}

export const http = axios.create({
  baseURL: '/api/v1',
  withCredentials: true,
  withXSRFToken: true,
  headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
  timeout: 60_000,
})

let onUnauthenticated: (() => void) | null = null
export function setUnauthenticatedHandler(fn: () => void) {
  onUnauthenticated = fn
}

function toApiError(err: unknown): ApiError {
  if (err instanceof AxiosError) {
    const status = err.response?.status ?? 0
    const body = err.response?.data as Partial<Envelope<unknown>> | undefined
    if (status === 401 && onUnauthenticated) onUnauthenticated()
    if (!err.response) return new ApiError('Network error — is the panel reachable?', 0, null)
    return new ApiError(body?.message || err.message, status, body?.errors ?? null)
  }
  return new ApiError(String(err), 0, null)
}

async function request<T>(config: AxiosRequestConfig): Promise<T> {
  try {
    const res = await http.request<Envelope<T>>(config)
    return res.data.data
  } catch (err) {
    throw toApiError(err)
  }
}

export const api = {
  get: <T>(url: string, params?: Record<string, unknown>) => request<T>({ method: 'get', url, params }),
  post: <T>(url: string, data?: unknown) => request<T>({ method: 'post', url, data }),
  put: <T>(url: string, data?: unknown) => request<T>({ method: 'put', url, data }),
  patch: <T>(url: string, data?: unknown) => request<T>({ method: 'patch', url, data }),
  delete: <T>(url: string, data?: unknown) => request<T>({ method: 'delete', url, data }),
  // raw text/blob downloads skip the envelope
  download: async (url: string, params?: Record<string, unknown>) => {
    try {
      const res = await http.get(url, { params, responseType: 'blob' })
      return res
    } catch (err) {
      throw toApiError(err)
    }
  },
  // multipart, no timeout (release packages are ~70 MB), progress in percent
  upload: <T>(url: string, form: FormData, onProgress?: (percent: number) => void) =>
    request<T>({
      method: 'post', url, data: form, timeout: 0,
      onUploadProgress: (e) => onProgress?.(e.total ? Math.round((e.loaded / e.total) * 100) : 0),
    }),
  csrf: () => axios.get('/sanctum/csrf-cookie', { withCredentials: true }),
}
