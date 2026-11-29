import { describe, it, expect } from 'vitest'
import { ApiError } from '@/services/api'

describe('ApiError', () => {
  it('flattens laravel field errors', () => {
    const e = new ApiError('The username field is required.', 400, { username: ['The username field is required.'], password: ['x'] })
    expect(e.fieldErrors).toEqual({ username: 'The username field is required.', password: 'x' })
  })

  it('exposes agent error codes', () => {
    const e = new ApiError('agent down', 503, { code: 'agent_unavailable', details: [] })
    expect(e.code).toBe('agent_unavailable')
    expect(e.fieldErrors).toEqual({ code: 'agent_unavailable' })
  })
})
