import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createRouter, createMemoryHistory } from 'vue-router'
import { freshPinia } from './setup'
import { api, ApiError } from '@/services/api'
import { useConfirmStore } from '@/stores/confirm'
import { useUiStore } from '@/stores/ui'
import WebsiteCreatePage from '@/pages/websites/WebsiteCreatePage.vue'
import WebsiteDetailPage from '@/pages/websites/WebsiteDetailPage.vue'
import WebsitesPage from '@/pages/websites/WebsitesPage.vue'

const stubs = { teleport: true }

async function router(path = '/') {
  const r = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: { template: '<div />' } },
      { path: '/websites', component: { template: '<div />' } },
      { path: '/websites/new', component: { template: '<div />' } },
      { path: '/websites/:id', component: { template: '<div />' } },
      { path: '/discovery', component: { template: '<div />' } },
      { path: '/config', component: { template: '<div />' } },
    ],
  })
  r.push(path)
  await r.isReady()
  return r
}

const templates = [
  { name: 'laravel', version: 1, type: 'php', label: 'Laravel', description: 'x', fields: ['root', 'php'], websocket: false },
  { name: 'node', version: 1, type: 'proxy', label: 'Node', description: 'x', fields: ['proxy'], websocket: true },
]
const options = {
  php: [{ id: 1, branch: '8.3', version: '8.3.6', pools: [{ id: 4, name: 'www', listen: '/run/php/php8.3-fpm.sock', listener_ok: true, user: 'www-data' }] }],
  certificates: [], upstreams: [], web_root: '/var/www',
  capabilities: { ssl: 'available', http2: 'available' }, integration: { status: 'present' },
}
const site = {
  id: 9, name: 'blog.test', slug: 'blog-test', type: 'php', template: 'laravel', template_version: 1, source: 'managed', status: 'enabled',
  managed: true, primary_domain: 'blog.test', domains: ['blog.test'], ssl: false, certificate: null, https_redirect: false,
  document_root: '/var/www/blog.test/public', php: '8.3', proxy_target: null, last_error: null, last_deployed_at: null, created_at: '2026-12-01T00:00:00Z',
  http2: true, php_pool: { id: 4, name: 'www', listen: '/run/php/php8.3-fpm.sock', listener_ok: true }, php_pool_id: 4, upstream_id: null, certificate_id: null,
  settings: {
    proxy_target: null, websocket: null, client_max_body_size: null, ipv6: false, proxy_connect_timeout: null, proxy_read_timeout: null,
    proxy_send_timeout: null, proxy_buffering: null, proxy_cache: false, proxy_cache_valid: null, proxy_headers: [],
  },
  routes: [],
  custom_directives: null, custom_config: null, access_log: '/var/log/nginx/blog-test.access.log', error_log: '/var/log/nginx/blog-test.error.log',
  file: { id: 3, path: '/etc/nginx/better-nginx/sites/blog-test.conf', ownership: 'managed', is_enabled: true }, virtual_hosts: [], deployments: [],
}
const okOp = { id: 'op', status: 'succeeded', progress: 100, log: [], error: null }

function apiGet(extra: Record<string, unknown> = {}) {
  return vi.spyOn(api, 'get').mockImplementation(async (url: string) => {
    if (url in extra) return extra[url]
    if (url === '/websites/templates') return templates
    if (url === '/websites/options') return options
    if (url.startsWith('/operations/')) return okOp
    if (url === '/websites/9') return site
    throw new Error('unexpected GET ' + url)
  })
}

const button = (w: ReturnType<typeof mount>, text: string) => w.findAll('button').find((b) => b.text().includes(text))!

describe('WebsiteCreatePage', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })

  it('walks the wizard, fills defaults from the domain, previews and creates', async () => {
    apiGet()
    const post = vi.spyOn(api, 'post').mockImplementation(async (url: string) => {
      if (url === '/websites/conflicts') return []
      if (url === '/websites/preview') return { path: '/etc/nginx/better-nginx/sites/blog-test.conf', content: 'server {\n    root /var/www/blog.test/public;\n}\n', stats: { added: 3, removed: 0 }, hunks: [], conflicts: [] }
      if (url === '/websites') return { website: { id: 9 }, deployment_id: 1, operation_id: 'op' }
      throw new Error(url)
    })
    const r = await router('/websites/new')
    const w = mount(WebsiteCreatePage, { global: { plugins: [r], stubs } })
    await flushPromises()

    // custom server blocks are only offered in advanced mode
    expect(w.text()).not.toContain('Custom server block')
    await button(w, 'Laravel').trigger('click')
    await w.find('textarea').setValue('Blog.test')
    await button(w, 'Next').trigger('click')
    await flushPromises()

    // details step got the derived values
    const inputs = w.findAll('input')
    expect(inputs.map((i) => (i.element as HTMLInputElement).value)).toContain('/var/www/blog.test/public')
    await button(w, 'Next').trigger('click')
    await button(w, 'Next').trigger('click')
    await flushPromises()
    expect(w.text()).toContain('root /var/www/blog.test/public;')

    await button(w, 'Create and deploy').trigger('click')
    await flushPromises()
    const body = post.mock.calls.find(([u]) => u === '/websites')![1] as Record<string, unknown>
    expect(body).toMatchObject({ template: 'laravel', domains: ['blog.test'], php_pool_id: 4, name: 'blog.test' })
    expect(r.currentRoute.value.fullPath).toBe('/websites/9')
  })

  it('blocks the next step when a domain is already served', async () => {
    apiGet()
    vi.spyOn(api, 'post').mockResolvedValue([{ domain: 'taken.test', blocking: true, website_id: 2, website: 'Old', file: null }])
    vi.useFakeTimers()
    const w = mount(WebsiteCreatePage, { global: { plugins: [await router('/websites/new')], stubs } })
    await flushPromises()
    await button(w, 'Node').trigger('click')
    await w.find('textarea').setValue('taken.test')
    await vi.advanceTimersByTimeAsync(400)
    await flushPromises()
    vi.useRealTimers()
    expect(w.text()).toContain('taken.test is already served by Old')
    expect(button(w, 'Next').attributes('disabled')).toBeDefined()
  })

  it('jumps back to the step of a server side validation error', async () => {
    apiGet()
    useUiStore().mode = 'advanced'
    vi.spyOn(api, 'post').mockImplementation(async (url: string) => {
      if (url === '/websites/conflicts') return []
      throw new ApiError('Invalid', 400, { proxy_target: ['The backend address is not valid.'] })
    })
    const w = mount(WebsiteCreatePage, { global: { plugins: [await router('/websites/new')], stubs } })
    await flushPromises()
    expect(w.text()).toContain('Custom server block')
    await button(w, 'Node').trigger('click')
    await w.find('textarea').setValue('app.test')
    for (let i = 0; i < 3; i++) await button(w, 'Next').trigger('click')
    await flushPromises()
    expect(w.text()).toContain('The backend address is not valid.')
    expect(w.find('[aria-current="step"]').text()).toContain('Details')
  })
})

describe('WebsiteDetailPage', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })

  it('disables after confirmation and reloads the real state', async () => {
    let status = 'enabled'
    apiGet()
    vi.spyOn(api, 'get').mockImplementation(async (url: string) => {
      if (url.startsWith('/operations/')) return okOp
      if (url === '/websites/9') return { ...site, status }
      if (url === '/websites/templates') return templates
      return options
    })
    const post = vi.spyOn(api, 'post').mockImplementation(async () => {
      status = 'disabled'
      return { website: null, deployment_id: 2, operation_id: 'op' }
    })
    vi.spyOn(useConfirmStore(), 'ask').mockResolvedValue(true)
    const w = mount(WebsiteDetailPage, { global: { plugins: [await router('/websites/9')], stubs } })
    await flushPromises()
    await button(w, 'Disable').trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledWith('/websites/9/disable')
    expect(w.text()).toContain('Enable')
  })

  it('delete asks for the domain to be typed and leaves the page', async () => {
    apiGet()
    const ask = vi.spyOn(useConfirmStore(), 'ask').mockResolvedValue(true)
    const del = vi.spyOn(api, 'delete').mockResolvedValue({ website: null, deployment_id: 3, operation_id: 'op' })
    const r = await router('/websites/9')
    const w = mount(WebsiteDetailPage, { global: { plugins: [r], stubs } })
    await flushPromises()
    await button(w, 'Delete').trigger('click')
    await flushPromises()
    expect(ask.mock.calls[0]![0]).toMatchObject({ requireText: 'blog.test', danger: true })
    expect(ask.mock.calls[0]![0].message).toContain('/var/www/blog.test/public are not touched')
    expect(del).toHaveBeenCalledWith('/websites/9')
    expect(r.currentRoute.value.fullPath).toBe('/websites')
  })

  it('save needs a preview first and sends the edited fields', async () => {
    apiGet()
    const post = vi.spyOn(api, 'post').mockResolvedValue({
      path: site.file.path, content: '', stats: { added: 1, removed: 1 }, conflicts: [],
      hunks: [{ old_start: 1, new_start: 1, lines: [{ type: '-', old: 5, new: null, text: '    root /var/www/blog.test/public;' }, { type: '+', old: null, new: 5, text: '    root /srv/blog/public;' }] }],
    })
    const put = vi.spyOn(api, 'put').mockResolvedValue({ website: null, deployment_id: 4, operation_id: 'op' })
    const w = mount(WebsiteDetailPage, { global: { plugins: [await router('/websites/9')], stubs } })
    await flushPromises()
    await button(w, 'Settings').trigger('click')
    const root = w.findAll('input').find((i) => (i.element as HTMLInputElement).value === '/var/www/blog.test/public')!
    await root.setValue('/srv/blog/public')
    expect(button(w, 'Save and deploy').attributes('disabled')).toBeDefined()
    await button(w, 'Preview changes').trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledWith('/websites/9/preview', expect.objectContaining({ document_root: '/srv/blog/public' }))
    expect(w.text()).toContain('root /srv/blog/public;')
    await button(w, 'Save and deploy').trigger('click')
    await flushPromises()
    expect(put).toHaveBeenCalledWith('/websites/9', expect.objectContaining({ document_root: '/srv/blog/public', domains: ['blog.test'] }))
  })

  it('imported sites have no settings form, enable or clone, but a Configuration tab', async () => {
    apiGet({ '/websites/9': { ...site, source: 'imported', managed: false, file: null, template: null } })
    const w = mount(WebsiteDetailPage, { global: { plugins: [await router('/websites/9')], stubs } })
    await flushPromises()
    const labels = w.findAll('button').map((b) => b.text())
    expect(labels.some((l) => l.includes('Settings'))).toBe(false)
    expect(labels.some((l) => l === 'Disable' || l === 'Clone')).toBe(false)
    expect(w.text()).toContain('changes replace only this website\'s own server block')
    expect(labels).toContain('Configuration')
  })
})

describe('WebsitesPage', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })

  it('empty list offers create and import', async () => {
    vi.spyOn(api, 'get').mockResolvedValue({ data: [], current_page: 1, last_page: 1, per_page: 12, total: 0, from: null, to: null })
    const w = mount(WebsitesPage, { global: { plugins: [await router('/websites')], stubs } })
    await flushPromises()
    expect(w.text()).toContain('No websites yet')
    expect(w.text()).toContain('Import existing sites')
  })

  it('lists sites with status and target', async () => {
    vi.spyOn(api, 'get').mockResolvedValue({ data: [{ ...site, status: 'error' }], current_page: 1, last_page: 1, per_page: 12, total: 1, from: 1, to: 1 })
    const w = mount(WebsitesPage, { global: { plugins: [await router('/websites')], stubs } })
    await flushPromises()
    expect(w.text()).toContain('blog.test')
    expect(w.text()).toContain('Not deployed')
    expect(w.text()).toContain('/var/www/blog.test/public')
  })
})
