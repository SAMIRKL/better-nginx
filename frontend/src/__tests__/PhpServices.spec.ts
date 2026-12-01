import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createRouter, createMemoryHistory } from 'vue-router'
import { freshPinia } from './setup'
import { api } from '@/services/api'
import { useConfirmStore } from '@/stores/confirm'
import PhpPage from '@/pages/php/PhpPage.vue'
import ServicesPage from '@/pages/services/ServicesPage.vue'

const stubs = { teleport: true }
const okOp = { id: 'op', status: 'succeeded', progress: 100, log: [], error: null }

async function router(path: string) {
  const r = createRouter({ history: createMemoryHistory(), routes: ['/', '/php', '/services', '/config', '/websites/:id'].map((p) => ({ path: p, component: { template: '<div />' } })) })
  r.push(path)
  await r.isReady()
  return r
}
const button = (w: ReturnType<typeof mount>, text: string) => w.findAll('button').find((b) => b.text().includes(text))!

const pool = (over: Record<string, unknown>) => ({
  id: 1, php_version_id: 3, name: 'www', ownership: 'discovered', managed: false, config_file: '/etc/php/8.3/fpm/pool.d/www.conf', file_id: 12,
  user: 'www-data', group: 'www-data', listen: '/run/php/php8.3-fpm.sock', listen_type: 'unix', listen_owner: 'www-data', listen_group: 'www-data',
  listen_mode: '0660', listener_ok: true, pm: 'dynamic', pm_max_children: 5, pm_start_servers: 2, pm_min_spare_servers: 1, pm_max_spare_servers: 3,
  pm_max_requests: 500, pm_process_idle_timeout: null, php_settings: {}, websites: [], updated_at: '', ...over,
})
const versions = [{
  id: 3, branch: '8.3', version: '8.3.6', cli_version: '8.3.6', fpm_available: true, fpm_binary: '/usr/sbin/php-fpm8.3', cli_binary: '/usr/bin/php8.3',
  fpm_service: 'php8.3-fpm', fpm_status: 'active', fpm_config_file: '/etc/php/8.3/fpm/php-fpm.conf', ini_path: '', pool_dirs: ['/etc/php/8.3/fpm/pool.d'],
  extensions: ['curl'], websites_count: 1, discovered_at: null,
  pools: [pool({}), pool({ id: 2, name: 'shop', ownership: 'managed', managed: true, listen: '/run/php/php8.3-fpm-shop.sock', listener_ok: false, websites: [{ id: 9, name: 'Shop', primary_domain: 'shop.test' }] })],
}]

describe('PhpPage', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })

  it('discovered pools only link to their file, used pools cannot be deleted', async () => {
    vi.spyOn(api, 'get').mockResolvedValue(versions)
    const w = mount(PhpPage, { global: { plugins: [await router('/php')], stubs } })
    await flushPromises()
    const rows = w.findAll('tbody tr')
    expect(rows[0]!.text()).toContain('Open file')
    expect(rows[0]!.find('button[aria-label="Delete"]').exists()).toBe(false)
    expect(rows[1]!.find('button[aria-label="Delete"]').attributes('disabled')).toBeDefined()
    // a pool whose socket is missing is flagged
    expect(rows[1]!.find('[aria-label="not listening"]').exists()).toBe(true)
  })

  it('creates a pool with defaults from the server and the socket following the name', async () => {
    vi.spyOn(api, 'get').mockImplementation(async (url: string) => {
      if (url === '/php') return versions
      if (url.endsWith('/pool-defaults')) {
        return { pool_dir: '/etc/php/8.3/fpm/pool.d', user: 'www-data', group: 'www-data', listen: '/run/php/php8.3-fpm-app.sock', listen_owner: 'www-data', listen_group: 'www-data',
          listen_mode: '0660', pm: 'dynamic', pm_max_children: 5, pm_start_servers: 2, pm_min_spare_servers: 1, pm_max_spare_servers: 3, pm_max_requests: 500, pm_process_idle_timeout: '10s', php_settings: [] }
      }
      if (url.startsWith('/operations/')) return okOp
      throw new Error(url)
    })
    const post = vi.spyOn(api, 'post').mockResolvedValue({ pool: { id: 5 }, deployment_id: 1, operation_id: 'op' })
    const w = mount(PhpPage, { global: { plugins: [await router('/php')], stubs } })
    await flushPromises()
    await button(w, 'Add pool').trigger('click')
    await flushPromises()
    const name = w.findAll('input').find((i) => i.attributes('placeholder') === 'shop')!
    await name.setValue('blog')
    await flushPromises()
    await button(w, 'Add setting').trigger('click')
    const value = w.findAll('input[aria-label="Value"]')[0]!
    await value.setValue('128M')
    await button(w, 'Save and reload').trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledWith('/php/versions/3/pools', expect.objectContaining({
      name: 'blog', listen: '/run/php/php8.3-fpm-blog.sock', pm: 'dynamic', php_settings: { 'php_admin_value[memory_limit]': '128M' },
    }))
  })
})

describe('ServicesPage', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })

  it('says so when there is no systemd instead of showing an empty list', async () => {
    vi.spyOn(api, 'get').mockResolvedValue({ init: 'none', available: false, units: [] })
    const w = mount(ServicesPage, { global: { plugins: [await router('/services')], stubs } })
    await flushPromises()
    expect(w.text()).toContain('systemd is not available')
  })

  it('asks before stopping php-fpm and names how many websites it takes down', async () => {
    vi.spyOn(api, 'get').mockResolvedValue({ init: 'systemd', available: true, units: [
      { unit: 'php8.3-fpm.service', kind: 'php-fpm', active_state: 'active', sub_state: 'running', unit_file_state: 'enabled', main_pid: 10, exec_path: null, php_version: { id: 3, branch: '8.3' }, websites: 4, actions: ['start', 'stop', 'restart', 'reload'], note: null },
      { unit: 'better-nginx-agent.service', kind: 'better-nginx', active_state: 'active', sub_state: 'running', unit_file_state: 'enabled', main_pid: 11, exec_path: null, php_version: null, websites: 0, actions: [], note: 'Part of Better Nginx itself. Manage it with systemctl on the server.' },
    ] })
    const post = vi.spyOn(api, 'post').mockResolvedValue({ state: 'inactive' })
    const confirm = useConfirmStore()
    const ask = vi.spyOn(confirm, 'ask').mockResolvedValue(false)
    const w = mount(ServicesPage, { global: { plugins: [await router('/services')], stubs } })
    await flushPromises()
    expect(w.text()).toContain('Manage it with systemctl on the server')
    // running: no start button
    expect(button(w, 'Start')).toBeUndefined()
    await button(w, 'Stop').trigger('click')
    await flushPromises()
    expect(ask.mock.calls[0]![0].message).toContain('4 enabled websites')
    expect(post).not.toHaveBeenCalled()
    ask.mockResolvedValue(true)
    await button(w, 'Stop').trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledWith('/services/php8.3-fpm.service/stop')
  })
})
