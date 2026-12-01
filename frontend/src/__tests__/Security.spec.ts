import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createRouter, createMemoryHistory } from 'vue-router'
import { freshPinia } from './setup'
import { api, ApiError } from '@/services/api'
import WebsiteSecurity from '@/components/websites/WebsiteSecurity.vue'
import SecurityPage from '@/pages/security/SecurityPage.vue'

const stubs = { teleport: true }
const okOp = { id: 'op', status: 'succeeded', progress: 100, log: [], error: null }

async function router() {
  const r = createRouter({ history: createMemoryHistory(), routes: ['/', '/security', '/websites/:id', '/ssl/issue', '/config'].map((p) => ({ path: p, component: { template: '<div />' } })) })
  r.push('/')
  await r.isReady()
  return r
}
const button = (w: ReturnType<typeof mount>, text: string) => w.findAll('button').find((b) => b.text().includes(text))

const settings = () => ({
  ip_rules: [], ip_default: 'allow',
  basic_auth: { enabled: true, realm: 'Staff', users: [{ username: 'ana' }] },
  rate_limit: { enabled: false, rate: '10r/s', burst: 20, nodelay: true },
  conn_limit: { enabled: false, per_ip: 20 },
  headers: { frame_options: null, nosniff: false, referrer_policy: null, permissions_policy: null, csp: null, hsts: { enabled: false, max_age: 31536000, include_subdomains: false, preload: false } },
  tls_profile: 'intermediate', block_hidden: false, block_sensitive: false, path_rules: [],
})
const security = (over: Record<string, unknown> = {}) => ({
  settings: settings(), editable: true, ssl: false, auth_file: '/etc/nginx/better-nginx/auth/shop.htpasswd',
  capabilities: { auth_basic: 'available', limit_req: 'available', limit_conn: 'unavailable', access: 'available', geo: 'available', map: 'available' }, ...over,
})

describe('WebsiteSecurity', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })

  async function mountIt(data = security()) {
    vi.spyOn(api, 'get').mockImplementation(async (url: string) => {
      if (url === '/websites/7/security') return data
      if (url.startsWith('/operations/')) return okOp
      throw new Error(url)
    })
    const w = mount(WebsiteSecurity, { props: { websiteId: 7 }, global: { plugins: [await router()], stubs } })
    await flushPromises()
    return w
  }

  it('sends path rule addresses as a list, keeps existing passwords out of the request and warns about auth over http', async () => {
    const w = await mountIt()
    expect(w.text()).toContain('passwords would be sent unencrypted')
    // limit_conn is not in this build
    expect(w.text()).toContain('built without the limit_conn module')
    expect(button(w, 'Save and deploy')!.attributes('disabled')).toBeDefined()

    await button(w, 'Add path rule')!.trigger('click')
    await w.findAll('select').find((sel) => sel.find('option[value="allow_ips"]').exists())!.setValue('allow_ips')
    const ipsInput = w.findAll('input').find((i) => i.attributes('placeholder') === '10.0.0.0/8, 203.0.113.7')!
    await ipsInput.setValue('10.0.0.0/8, 192.0.2.1  198.51.100.0/24')

    const put = vi.spyOn(api, 'put').mockResolvedValue({ operation_id: 'op' })
    await button(w, 'Save and deploy')!.trigger('click')
    await flushPromises()
    const body = put.mock.calls[0]![1] as ReturnType<typeof settings>
    expect(put.mock.calls[0]![0]).toBe('/websites/7/security')
    expect(body.path_rules).toEqual([{ path: '/admin/', action: 'allow_ips', ips: ['10.0.0.0/8', '192.0.2.1', '198.51.100.0/24'] }])
    // the existing user goes without a password = keep the hash
    expect(body.basic_auth.users).toEqual([{ username: 'ana' }])
  })

  it('shows field errors from the api next to the field', async () => {
    const w = await mountIt(security({ ssl: true }))
    await button(w, 'Add rule')!.trigger('click')
    await w.findAll('input').find((i) => i.attributes('placeholder') === '203.0.113.0/24')!.setValue('10.0.0.0/33')
    vi.spyOn(api, 'put').mockRejectedValue(new ApiError('Enter an IP address or a CIDR range like 203.0.113.0/24.', 400, { 'ip_rules.0.source': ['Enter an IP address or a CIDR range like 203.0.113.0/24.'] }))
    await button(w, 'Save and deploy')!.trigger('click')
    await flushPromises()
    expect(w.find('[role="alert"], .text-red-600').exists()).toBe(true)
    expect(w.text()).toContain('Enter an IP address or a CIDR range')
  })
})

describe('SecurityPage', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })

  it('lists findings by severity with fix links and says it is not a WAF', async () => {
    vi.spyOn(api, 'get').mockImplementation(async (url: string) => {
      if (url === '/security/audit') return {
        checked_websites: 1, at: '2026-12-01T10:00:00Z', counts: { high: 1, medium: 1, low: 0, info: 1 },
        findings: [
          { code: 'weak_tls', severity: 'high', params: { path: '/etc/nginx/sites-enabled/old', file_id: 9, protocols: 'TLSv1, TLSv1.1' }, fixable: false, website: null },
          { code: 'hidden_files', severity: 'medium', params: {}, fixable: true, website: { id: 4, name: 'Shop', domain: 'shop.test' } },
          { code: 'no_waf', severity: 'info', params: {}, fixable: false, website: null },
        ],
      }
      if (url === '/security/settings') return { server_tokens_off: false, server_tokens_set_in: null }
      throw new Error(url)
    })
    const w = mount(SecurityPage, { global: { plugins: [await router()], stubs } })
    await flushPromises()
    expect(w.text()).toContain('It is not a web application firewall')
    expect(w.text()).toContain('Outdated TLS versions enabled: TLSv1, TLSv1.1')
    expect(w.text()).toContain('shop.test · Hidden files are not blocked')
    const links = w.findAll('a').map((a) => a.attributes('href'))
    expect(links).toContain('/config?file=9')
    expect(links).toContain('/websites/4?tab=security')

    await button(w, 'High')!.trigger('click')
    expect(w.text()).not.toContain('Hidden files are not blocked')

    const put = vi.spyOn(api, 'put').mockResolvedValue({ server_tokens_off: true })
    await w.find('button[role="switch"]').trigger('click')
    await flushPromises()
    expect(put).toHaveBeenCalledWith('/security/settings', { server_tokens_off: true })
  })
})
