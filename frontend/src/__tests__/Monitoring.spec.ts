import { describe, it, expect, beforeEach, vi, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createRouter, createMemoryHistory } from 'vue-router'
import { freshPinia } from './setup'
import { api } from '@/services/api'
import { useConfirmStore } from '@/stores/confirm'
import DashboardPage from '@/pages/dashboard/DashboardPage.vue'
import MonitoringPage from '@/pages/monitoring/MonitoringPage.vue'
import LogsPage from '@/pages/logs/LogsPage.vue'
import NotificationsPage from '@/pages/notifications/NotificationsPage.vue'
import type { DashboardData } from '@/types/monitoring'

// echarts needs a canvas, jsdom has none; the chart gets its data as props
const stubs = { teleport: true, BnTimeChart: { props: ['series', 'label'], template: '<div class="chart" :data-label="label">{{ series.map((s) => s.name).join(",") }}</div>' } }

async function router(path: string) {
  const r = createRouter({ history: createMemoryHistory(), routes: ['/', '/logs', '/monitoring', '/notifications', '/ssl/:id', '/services', '/config', '/websites/:id', '/discovery'].map((p) => ({ path: p, component: { template: '<div />' } })) })
  r.push(path)
  await r.isReady()
  return r
}
const button = (w: ReturnType<typeof mount>, text: string) => w.findAll('button').find((b) => b.text().includes(text))

const down = { available: false as const, reason: 'agent socket /run/better-nginx/agent.sock does not exist' }
const dashboard = (over: Partial<DashboardData> = {}): DashboardData => ({
  nginx: { available: true, installed: true, running: true, version: '1.24.0', edition: 'oss', stub_status: { available: false, reason: 'stub_status endpoint returned HTTP 404' }, rps: null },
  system: down,
  websites: { total: 3, enabled: 2, disabled: 1, error: 0, managed: 2 },
  certificates: { total: 1, expired: 0, expiring_soon: [{ id: 4, name: 'shop', domains: ['shop.test'], days_left: 9, not_after: '2026-12-10T00:00:00Z', auto_renew: true }] },
  php: down,
  services: { available: true, init: 'none', systemd: false, units: [] },
  errors: { available: true, files_checked: 2, lines: [{ path: '/var/log/nginx/error.log', time: '2026/12/01 10:00:00', level: 'crit', text: '2026/12/01 10:00:00 [crit] 1#1: boom' }] },
  notifications: { unread: 0, recent: [] },
  monitoring: null,
  at: '2026-12-01T10:00:00Z',
  ...over,
})

describe('DashboardPage', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })

  it('shows why a value is missing instead of a number', async () => {
    vi.spyOn(api, 'get').mockImplementation(async (url: string) => {
      if (url === '/dashboard') return dashboard()
      if (url === '/monitoring/series') return { series: {}, range: '1h', availability: null, retention_days: 7 }
      throw new Error(url)
    })
    const w = mount(DashboardPage, { global: { plugins: [await router('/')], stubs } })
    await flushPromises()
    const text = w.text()
    expect(text).toContain('1.24.0')
    expect(text).toContain('Running')
    // stub_status off: its reason and a way to fix it, no "0 connections"
    expect(text).toContain('stub_status endpoint returned HTTP 404')
    expect(text).toContain('Set up the status page')
    expect(text).toContain('Needs two samples from the collector')
    // agent block down: the reason, several times, never a 0%
    expect(text).toContain('agent socket /run/better-nginx/agent.sock does not exist')
    expect(text).not.toMatch(/\b0\.0%/)
    expect(text).toContain('No monitoring sample has been stored yet')
    expect(text).toContain('9 days left')
    expect(text).toContain('[crit] 1#1: boom')
    expect(text).toContain('no systemd')
  })
})

describe('MonitoringPage', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })

  it('offers the status page only after confirming, and names the series', async () => {
    const get = vi.spyOn(api, 'get').mockImplementation(async (url: string) => {
      if (url === '/monitoring/status') {
        return {
          availability: { system: { available: true }, stub_status: { available: false, reason: 'connection refused' }, php: { available: true }, error_logs: { available: true }, checked_at: '2026-12-01T10:00:00Z' },
          retention_days: 7,
          status_endpoint: { url: 'http://127.0.0.1:8089/better-nginx-status', answering: false, reason: 'connection refused', module: 'available', managed_file: '/etc/nginx/better-nginx/sites/00-better-nginx-status.conf' },
          not_available: { response_time: 'Nginx does not measure response times by itself.' },
        }
      }
      if (url.startsWith('/monitoring/series')) {
        return { series: { 'net.rx_rate': [{ label: 'eth0', points: [[1, 2]] }], 'net.tx_rate': [{ label: 'eth0', points: [[1, 3]] }] }, range: '1h', availability: null, retention_days: 7 }
      }
      throw new Error(url)
    })
    const post = vi.spyOn(api, 'post').mockResolvedValue({ deployment_id: 1 })
    const ask = vi.spyOn(useConfirmStore(), 'ask').mockResolvedValue(false)
    const w = mount(MonitoringPage, { global: { plugins: [await router('/monitoring')], stubs } })
    await flushPromises()

    expect(w.text()).toContain('connection refused')
    expect(w.find('[data-label="Network traffic"]').text()).toBe('eth0 in,eth0 out')
    // two requests, max 10 metrics each
    expect(get.mock.calls.filter((c) => c[0].startsWith('/monitoring/series')).every((c) => c[0].split('metrics[]=').length - 1 <= 10)).toBe(true)

    await button(w, 'Add status page')!.trigger('click')
    await flushPromises()
    expect(ask.mock.calls[0]![0].message).toContain('00-better-nginx-status.conf')
    expect(post).not.toHaveBeenCalled()
    ask.mockResolvedValue(true)
    await button(w, 'Add status page')!.trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledWith('/monitoring/status-endpoint')
  })
})

describe('LogsPage', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })
  afterEach(() => vi.useRealTimers())

  const files = {
    roots: ['/var/log/nginx'],
    logrotate: null,
    files: [
      { path: '/var/log/nginx/error.log', name: 'error.log', size: 10, mtime: 1, compressed: false, rotated: false, kind: 'error', website: null, live_path: '/var/log/nginx/error.log' },
      { path: '/var/log/nginx/shop.access.log', name: 'shop.access.log', size: 10, mtime: 1, compressed: false, rotated: false, kind: 'access', website: { id: 2, name: 'Shop', domain: 'shop.test' }, live_path: '/var/log/nginx/shop.access.log' },
    ],
  }
  const read = (lines: string[], start: number, end: number) => ({ path: '', size: end, lines: lines.map((text, i) => ({ offset: start + i * 10, text })), start_offset: start, end_offset: end, exhausted: false, rotated: false, compressed: false })

  it('opens ?path, filters through the api and follows new lines from the last offset', async () => {
    vi.useFakeTimers()
    const get = vi.spyOn(api, 'get').mockImplementation(async (url: string, params?: Record<string, unknown>) => {
      if (url === '/logs') return files
      if (url === '/logs/read' && params?.mode === 'tail') return read(['1.2.3.4 - - "GET / HTTP/1.1" 502 0'], 0, 40)
      if (url === '/logs/read' && params?.mode === 'follow') return read(['1.2.3.4 - - "GET /new HTTP/1.1" 200 5'], 40, 80)
      throw new Error(url)
    })
    const w = mount(LogsPage, { global: { plugins: [await router('/logs?path=/var/log/nginx/shop.access.log')], stubs } })
    await flushPromises()
    expect(w.text()).toContain('shop.test')
    expect(w.text()).toContain('502')

    const ip = w.findAll('input').find((i) => i.attributes('placeholder') === '203.0.113.5')!
    await ip.setValue('1.2.3.4')
    await w.find('form').trigger('submit')
    await flushPromises()
    const reads = get.mock.calls.filter((c) => c[0] === '/logs/read')
    const last = reads[reads.length - 1]![1]!
    expect(last).toMatchObject({ path: '/var/log/nginx/shop.access.log', mode: 'tail', filter: { ip: '1.2.3.4' } })

    await button(w, 'Live')!.trigger('click')
    await flushPromises()
    const follow = get.mock.calls.filter((c) => c[1]?.mode === 'follow')
    expect(follow[0]![1]).toMatchObject({ after: 40, filter: { ip: '1.2.3.4' } })
    expect(w.text()).toContain('GET /new')
    // next poll continues after the new end
    await vi.advanceTimersByTimeAsync(2000)
    expect(get.mock.calls.filter((c) => c[1]?.mode === 'follow')[1]![1]).toMatchObject({ after: 80 })
    await button(w, 'Pause')!.trigger('click')
  })

  it('shows the agent refusing a path', async () => {
    vi.spyOn(api, 'get').mockImplementation(async (url: string) => {
      if (url === '/logs') return files
      const { ApiError } = await import('@/services/api')
      throw new ApiError('path not allowed by policy: /etc/shadow is outside the log roots', 422, null)
    })
    const w = mount(LogsPage, { global: { plugins: [await router('/logs')], stubs } })
    await flushPromises()
    expect(w.text()).toContain('outside the log roots')
  })
})

describe('NotificationsPage', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })

  it('marks one as read, links to what it is about', async () => {
    const n = (id: number, over: Record<string, unknown> = {}) => ({ id, level: 'error', title: `N${id}`, message: null, category: 'ssl', context: {}, read: false, read_at: null, created_at: '2026-12-01T10:00:00Z', ...over })
    const get = vi.spyOn(api, 'get').mockImplementation(async (url: string) => {
      if (url === '/notifications') return { notifications: { data: [n(1, { context: { certificate_id: 4 } }), n(2, { level: 'critical' })], current_page: 1, last_page: 1, per_page: 25, total: 2, from: 1, to: 2 }, unread: 2, categories: ['ssl'] }
      if (url === '/system/health') return { agent: { available: true }, nginx: {}, discovery: {}, version: 'x', unread_notifications: 1 }
      throw new Error(url)
    })
    const post = vi.spyOn(api, 'post').mockResolvedValue({ marked: 1, unread: 1 })
    const w = mount(NotificationsPage, { global: { plugins: [await router('/notifications')], stubs } })
    await flushPromises()
    expect(get).toHaveBeenCalledWith('/notifications', expect.objectContaining({ unread: 1 }))
    expect(w.find('a[href="/ssl/4"]').exists()).toBe(true)
    expect(w.text()).toContain('Critical')
    await button(w, 'Mark read')!.trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledWith('/notifications/read', { ids: [1] })
  })
})
