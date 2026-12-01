import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createRouter, createMemoryHistory } from 'vue-router'
import { freshPinia } from './setup'
import { api } from '@/services/api'
import SslIssuePage from '@/pages/ssl/SslIssuePage.vue'
import SslDetailPage from '@/pages/ssl/SslDetailPage.vue'
import ProxyPage from '@/pages/proxy/ProxyPage.vue'

const stubs = { teleport: true }
const blank = { template: '<div />' }
const okOp = { id: 'op', status: 'succeeded', progress: 100, log: [], error: null }

async function router(path: string) {
  const r = createRouter({
    history: createMemoryHistory(),
    routes: ['/', '/ssl', '/ssl/issue', '/ssl/:id', '/proxy', '/websites/new', '/websites/:id', '/config'].map((p) => ({ path: p, component: blank })),
  })
  r.push(path)
  await r.isReady()
  return r
}

const button = (w: ReturnType<typeof mount>, text: string) => w.findAll('button').find((b) => b.text().includes(text))!

const sslOptions = {
  directories: [{ key: 'letsencrypt', url: 'https://acme-v02.api.letsencrypt.org/directory' }, { key: 'letsencrypt_staging', url: 'https://staging' }],
  default_directory: 'letsencrypt',
  email: 'ops@example.com',
  dns_providers: [],
  key_types: ['ecdsa', 'rsa2048', 'rsa4096'],
  renew_days: 30,
  ssl: 'available',
  acme_webroot: '/var/lib/better-nginx-acme',
  websites: [{ id: 3, name: 'Shop', primary_domain: 'shop.test', domains: ['shop.test', 'www.shop.test'], certificate: null }],
}

describe('SslIssuePage', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })

  it('only issues after a clean precheck of exactly these domains', async () => {
    vi.spyOn(api, 'get').mockImplementation(async (url: string) => {
      if (url === '/ssl/options') return sslOptions
      if (url.startsWith('/operations/')) return okOp
      throw new Error('unexpected GET ' + url)
    })
    let reachable = ['shop.test']
    const post = vi.spyOn(api, 'post').mockImplementation(async (url: string, body?: unknown) => {
      if (url === '/ssl/precheck') {
        return (body as { domains: string[] }).domains.map((d) => ({
          domain: d, resolves: true, addresses: ['203.0.113.5'], points_here: true,
          http_reached: reachable.includes(d), http_error: reachable.includes(d) ? null : 'got HTTP 404 instead of the test token',
        }))
      }
      if (url === '/ssl/issue') return { certificate: { id: 5 }, operation_id: 'op' }
      throw new Error(url)
    })
    const r = await router('/ssl/issue?website=3')
    const w = mount(SslIssuePage, { global: { plugins: [r], stubs } })
    await flushPromises()

    // picking the website brought all of its names in
    expect((w.find('textarea').element as HTMLTextAreaElement).value).toBe('shop.test\nwww.shop.test')
    expect(button(w, 'Issue certificate').attributes('disabled')).toBeDefined()

    await button(w, 'Check domains').trigger('click')
    await flushPromises()
    expect(w.text()).toContain('got HTTP 404 instead of the test token')
    expect(button(w, 'Issue certificate').attributes('disabled')).toBeDefined()

    reachable = ['shop.test', 'www.shop.test']
    await button(w, 'Check domains').trigger('click')
    await flushPromises()
    expect(button(w, 'Issue certificate').attributes('disabled')).toBeUndefined()

    // editing the names after the check needs a new check
    await w.find('textarea').setValue('shop.test\nwww.shop.test\napi.shop.test')
    expect(button(w, 'Issue certificate').attributes('disabled')).toBeDefined()
    await w.find('textarea').setValue('shop.test\nwww.shop.test')

    await button(w, 'Issue certificate').trigger('click')
    await flushPromises()
    const body = post.mock.calls.find(([u]) => u === '/ssl/issue')![1]
    expect(body).toMatchObject({ domains: ['shop.test', 'www.shop.test'], challenge: 'http-01', directory: 'letsencrypt', email: 'ops@example.com', key_type: 'ecdsa', website_ids: [3], https_redirect: true })
    expect(r.currentRoute.value.fullPath).toBe('/ssl/5')
  })

  it('a wildcard needs DNS validation and a provider', async () => {
    vi.spyOn(api, 'get').mockResolvedValue(sslOptions)
    const w = mount(SslIssuePage, { global: { plugins: [await router('/ssl/issue')], stubs } })
    await flushPromises()
    await w.find('textarea').setValue('*.shop.test')
    await flushPromises()
    expect((w.find('select').element as HTMLSelectElement).value).toBe('dns-01')
    expect(w.text()).toContain('No DNS provider set up yet.')
    expect(button(w, 'Issue certificate').attributes('disabled')).toBeDefined()
  })
})

const detail = {
  id: 7, name: 'shop.test', source: 'discovered', status: 'expiring', domains: ['shop.test'], issuer: "CN=R11,O=Let's Encrypt",
  not_before: '2026-09-01T00:00:00Z', not_after: '2026-12-10T00:00:00Z', days_left: 9, key_type: 'ECDSA P-256', managed: false,
  certbot: true, auto_renew: false, can_renew: false, challenge: null, last_renewed_at: null, last_error: null, websites_count: 1,
  created_at: '2026-11-01T00:00:00Z', subject: 'CN=shop.test', serial: '04ab', fingerprint_sha256: 'AA:BB',
  cert_path: '/etc/letsencrypt/live/shop.test/fullchain.pem', key_path: '/etc/letsencrypt/live/shop.test/privkey.pem', chain_path: null,
  acme_directory: null, acme_email: null, acme_key_type: null, dns_provider: null, last_renew_attempt_at: null,
  websites: [{ id: 3, name: 'Shop', primary_domain: 'shop.test', status: 'enabled', https_redirect: true }],
  events: [{ id: 1, action: 'inspect', status: 'success', message: 'Found by discovery', log: ['read /etc/letsencrypt/live/shop.test/fullchain.pem'], created_at: '2026-11-01T00:00:00Z' }],
}

describe('SslDetailPage', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })

  it('certbot certificates are not renewed here and in-use ones cannot be deleted', async () => {
    vi.spyOn(api, 'get').mockResolvedValue(detail)
    const w = mount(SslDetailPage, { global: { plugins: [await router('/ssl/7')], stubs } })
    await flushPromises()
    expect(w.text()).toContain('managed by certbot on the server')
    expect(button(w, 'Renew now')).toBeUndefined()
    expect(button(w, 'Delete').attributes('disabled')).toBeDefined()
    expect(w.text()).toContain('/etc/letsencrypt/live/shop.test/privkey.pem')

    // the log of an event opens on click
    expect(w.text()).not.toContain('read /etc/letsencrypt')
    await button(w, 'Found by discovery').trigger('click')
    expect(w.text()).toContain('read /etc/letsencrypt/live/shop.test/fullchain.pem')
  })
})

describe('ProxyPage upstreams', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })

  const list = {
    upstreams: [{ id: 1, name: 'legacy', source: 'discovered', method: 'round_robin', hash_key: null, consistent: false, keepalive: null,
      servers: [{ address: '10.0.0.1:80', weight: null, max_fails: null, fail_timeout: null, backup: false, down: false }], used_by: [], file: { id: 4, path: '/etc/nginx/conf.d/legacy.conf', ownership: 'external' }, updated_at: '' }],
    methods: [{ name: 'round_robin', available: true }, { name: 'least_conn', available: true }, { name: 'ip_hash', available: true }, { name: 'hash', available: false }, { name: 'random', available: true }],
    keepalive: true,
    active_health_checks: false,
  }

  it('creates an upstream through the editor and says the health checks are passive', async () => {
    vi.spyOn(api, 'get').mockImplementation(async (url: string) => {
      if (url === '/proxy/upstreams') return list
      if (url === '/websites') return { data: [], current_page: 1, last_page: 1, total: 0, per_page: 100 }
      if (url.startsWith('/operations/')) return okOp
      throw new Error('unexpected GET ' + url)
    })
    const post = vi.spyOn(api, 'post').mockResolvedValue({ upstream: { id: 2 }, deployment_id: 1, operation_id: 'op' })
    const w = mount(ProxyPage, { global: { plugins: [await router('/proxy?tab=upstreams')], stubs } })
    await flushPromises()

    // discovered upstreams are read only, they link to their file instead
    expect(w.text()).toContain('From existing config')
    expect(w.text()).toContain('Open file')
    expect(w.text()).toContain('Health checks are passive')

    await button(w, 'New upstream').trigger('click')
    await flushPromises()
    const modal = () => w.findAll('input')
    await modal()[0]!.setValue('app')
    const select = w.findAll('select')[0]!
    // a method the nginx build lacks can't be picked
    expect(select.findAll('option').find((o) => o.text().startsWith('Hash of a key'))!.attributes('disabled')).toBeDefined()
    await select.setValue('ip_hash')
    // nginx refuses backup servers with ip_hash
    const backup = w.findAll('input[type="checkbox"]').find((c) => c.element.closest('label')!.textContent!.includes('Backup'))!
    expect(backup.attributes('disabled')).toBeDefined()

    const address = w.findAll('input').find((i) => i.attributes('placeholder') === '127.0.0.1:3000')!
    await address.setValue('127.0.0.1:4000')
    await button(w, 'Save and deploy').trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledWith('/proxy/upstreams', expect.objectContaining({
      name: 'app', method: 'ip_hash', servers: [expect.objectContaining({ address: '127.0.0.1:4000', backup: false })],
    }))
  })
})
