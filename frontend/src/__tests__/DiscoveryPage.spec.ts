import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createRouter, createMemoryHistory } from 'vue-router'
import { freshPinia } from './setup'
import { api } from '@/services/api'
import DiscoveryPage from '@/pages/discovery/DiscoveryPage.vue'
import DiscoveryImport from '@/pages/discovery/DiscoveryImport.vue'

function router() {
  return createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<div/>' } }] })
}

const failedRun = {
  id: 3,
  status: 'failed',
  nginx_found: true,
  nginx_version: '1.24.0',
  summary: null,
  warnings_count: 1,
  error: 'nginx -T failed, the configuration could not be loaded',
  operation_id: 'x',
  started_at: '2026-11-29T10:00:00Z',
  finished_at: '2026-11-29T10:00:05Z',
  dump_stderr: 'nginx: [emerg] unknown directive "foo" in /etc/nginx/conf.d/x.conf:3',
  warnings: [],
  configurations: [],
  services: [],
  capabilities: {},
}

describe('DiscoveryPage', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })

  it('shows a failed run as failed with the nginx error, not as done', async () => {
    vi.spyOn(api, 'get').mockResolvedValue(failedRun)
    const wrapper = mount(DiscoveryPage, { global: { plugins: [router()] } })
    await flushPromises()
    const text = wrapper.text()
    expect(text).toContain('Discovery failed: Nginx could not load its configuration')
    expect(text).toContain('unknown directive "foo"')
    expect(text).not.toContain('Discovery completed')
  })

  it('shows the empty state before the first run', async () => {
    vi.spyOn(api, 'get').mockResolvedValue(null)
    const wrapper = mount(DiscoveryPage, { global: { plugins: [router()] } })
    await flushPromises()
    expect(wrapper.text()).toContain('No discovery yet')
  })
})

describe('DiscoveryImport', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })

  const candidates = [
    { key: '/etc/nginx/sites-enabled/a:1', file: '/etc/nginx/sites-enabled/a', line: 1, server_names: ['a.test'], listen: ['80'], type: 'php', ssl: false, root: '/var/www/a', loaded: true, confidence: 'full', ownership: 'discovered', imported_website_id: null, importable: true, reason: null },
    { key: '/etc/nginx/conf.d/status.conf:1', file: '/etc/nginx/conf.d/status.conf', line: 1, server_names: [], listen: ['127.0.0.1:8089'], type: 'custom', ssl: false, root: null, loaded: true, confidence: 'full', ownership: 'discovered', imported_website_id: null, importable: false, reason: 'internal endpoint (no server_name, loopback only)' },
  ]

  it('only counts importable blocks and sends the selected keys', async () => {
    vi.spyOn(api, 'get').mockResolvedValue(candidates)
    const post = vi.spyOn(api, 'post').mockResolvedValue({ imported: [{}], skipped: [] })
    const wrapper = mount(DiscoveryImport)
    await flushPromises()

    expect(wrapper.text()).toContain('Import all supported (1)')
    expect(wrapper.text()).toContain('internal endpoint')

    const boxes = wrapper.findAll('input[type="checkbox"]')
    // header, a.test, status.conf (disabled)
    expect(boxes[2]!.attributes('disabled')).toBeDefined()
    await boxes[1]!.setValue(true)
    const selectedBtn = wrapper.findAll('button').find((b) => b.text().startsWith('Import selected'))!
    expect(selectedBtn.text()).toBe('Import selected (1)')
    await selectedBtn.trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledWith('/discovery/import', { servers: ['/etc/nginx/sites-enabled/a:1'] })
  })
})
