import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { freshPinia } from './setup'
import { api } from '@/services/api'
import ImportedSiteConfig from '@/components/websites/ImportedSiteConfig.vue'
import type { ImportedConfig } from '@/types/website'


// the tab is under test here, not monaco (ConfigEditor.spec covers the editor's fallback)
const BnCodeEditor = {
  props: ['modelValue', 'ariaLabel'],
  emits: ['update:modelValue'],
  template: '<textarea :aria-label="ariaLabel" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
}
const stubs = { teleport: true, BnCodeEditor }
const okOp = { id: 'op', status: 'succeeded', progress: 100, log: [], error: null }
const MAIN = 'server {\n    listen 443 ssl http2;\n    server_name shop.example.test;\n    client_max_body_size 100M;\n    location /api {\n        proxy_pass http://127.0.0.1:8100;\n        proxy_read_timeout 300;\n    }\n}'
const config = (over: Partial<ImportedConfig> = {}): ImportedConfig => ({
  path: '/etc/nginx/sites-enabled/shop.conf',
  sha256: 'b'.repeat(64),
  ownership: 'discovered',
  adopt_required: true,
  blocks: [
    { line: 9, end_line: 14, text: 'server {\n    listen 80;\n    server_name shop.example.test www.shop.example.test;\n    return 301 https://shop.example.test$request_uri;\n}', server_names: ['shop.example.test', 'www.shop.example.test'], kind: 'redirect', main: false },
    { line: 16, end_line: 24, text: MAIN, server_names: ['shop.example.test'], kind: 'https', main: true },
  ],
  others: [{ line: 1, label: 'map $http_upgrade $connection_upgrade { … }' }, { line: 108, label: 'server admin.example.test' }],
  settings: {
    line: 16,
    client_max_body_size: '100M',
    ssl: true,
    certificate: { path: '/etc/nginx/ssl/shop/fullchain.pem', key: '/etc/nginx/ssl/shop/private.key', certificate_id: null },
    locations: [
      { line: 20, match: '/api', proxy_pass: 'http://127.0.0.1:8100', proxy_read_timeout: '300', proxy_connect_timeout: null, proxy_send_timeout: null, summary: null },
      { line: 26, match: '/credit', proxy_pass: null, proxy_read_timeout: null, proxy_connect_timeout: null, proxy_send_timeout: null, summary: 'alias /var/www/landing/' },
    ],
  },
  ...over,
})
const preview = { path: '/etc/nginx/sites-enabled/shop.conf', changed: true, stats: { added: 1, removed: 1 }, hunks: [{ old_start: 4, new_start: 4, lines: [{ type: '-', text: '    client_max_body_size 100M;' }, { type: '+', text: '    client_max_body_size 200M;' }] }] }

const button = (w: ReturnType<typeof mount>, text: string) => w.findAll('button').find((b) => b.text().includes(text))
async function mountIt(c = config()) {
  vi.spyOn(api, 'get').mockImplementation(async (url: string) => {
    if (url === '/websites/7/config') return c
    if (url.startsWith('/operations/')) return okOp
    throw new Error(url)
  })
  const w = mount(ImportedSiteConfig, { props: { websiteId: 7, certificates: [] }, global: { stubs } })
  await flushPromises()
  return w
}

describe('ImportedSiteConfig', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })

  it('shows only this site\'s blocks and names what else shares the file', async () => {
    const w = await mountIt()
    expect(w.text()).toContain('/etc/nginx/sites-enabled/shop.conf')
    expect(w.text()).toContain('server admin.example.test (line 108)')
    expect(w.text()).toContain('alias /var/www/landing/')
    const areas = w.findAll('textarea')
    expect(areas).toHaveLength(2)
    expect((areas[1]!.element as HTMLTextAreaElement).value).toBe(MAIN)
    // nothing changed: nothing to review
    expect(button(w, 'Review changes')!.attributes('disabled')).toBeDefined()
  })

  it('sends only the changed quick settings, and saving needs the take-over confirmation', async () => {
    const w = await mountIt()
    const put = vi.spyOn(api, 'put').mockResolvedValue({ website: null, deployment_id: 3, operation_id: 'op' })
    const post = vi.spyOn(api, 'post').mockResolvedValue(preview)

    await w.find('input[placeholder="not set"]').setValue('200M')
    await button(w, 'Review changes')!.trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledWith('/websites/7/config/preview', { base_sha256: 'b'.repeat(64), mode: 'settings', settings: { client_max_body_size: '200M' }, adopt: false })
    expect(w.text()).toContain('client_max_body_size 200M;')

    const save = button(w, 'Save and reload')!
    expect(save.attributes('disabled')).toBeDefined()
    await w.find('input[type="checkbox"]').setValue(true)
    await save.trigger('click')
    await flushPromises()
    expect(put).toHaveBeenCalledWith('/websites/7/config', { base_sha256: 'b'.repeat(64), mode: 'settings', settings: { client_max_body_size: '200M' }, adopt: true })
    expect(w.emitted('saved')).toHaveLength(1)
  })

  it('reviews an edited block as text', async () => {
    const w = await mountIt(config({ adopt_required: false, ownership: 'managed' }))
    const post = vi.spyOn(api, 'post').mockResolvedValue(preview)
    const edited = MAIN.replace('proxy_read_timeout 300;', 'proxy_read_timeout 600;')
    await w.findAll('textarea')[1]!.setValue(edited)
    const reviews = w.findAll('button').filter((b) => b.text().includes('Review changes'))
    await reviews[reviews.length - 1]!.trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledWith('/websites/7/config/preview', { base_sha256: 'b'.repeat(64), mode: 'blocks', blocks: [{ line: 16, text: edited }], adopt: false })
    // an adopted file needs no confirmation
    expect(button(w, 'Save and reload')!.attributes('disabled')).toBeUndefined()
  })
})
