import type { Confidence, Ownership } from '@/types/discovery'

type Tone = 'neutral' | 'success' | 'warning' | 'danger' | 'info'

export function confidenceTone(c: Confidence | null | undefined): Tone {
  return c === 'full' ? 'success' : c === 'partial' ? 'warning' : c === 'failed' ? 'danger' : 'neutral'
}

export function ownershipTone(o: Ownership | null | undefined): Tone {
  return o === 'managed' ? 'info' : o === 'external' ? 'warning' : 'neutral'
}

export function statusTone(s: string | null | undefined): Tone {
  switch (s) {
    case 'completed':
    case 'succeeded':
    case 'imported':
    case 'managed':
      return 'success'
    case 'partial':
    case 'external':
    case 'unknown':
      return 'warning'
    case 'failed':
    case 'invalid':
      return 'danger'
    case 'running':
    case 'queued':
      return 'info'
  }
  return 'neutral'
}
