import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createRouter, createMemoryHistory } from 'vue-router'
import { freshPinia } from './setup'
import { api } from '@/services/api'
import BackupsPage from '@/pages/backups/BackupsPage.vue'

const stubs = { teleport: true }

const backup = (over: Record<string, unknown> = {}) => ({
  id: 3, name: 'Manual backup 2026-12-01 14:30', type: 'manual', status: 'completed', archive_id: 'bn-20261201-143100-1fc220',
  components: ['nginx_managed', 'php', 'certs', 'panel'], note: 'e2e', size: 117332, sha256: 'a'.repeat(64), file_count: 41,
  integrity: null, verified_at: null, error: null, user: 'admin', automatic: false, created_at: '2026-12-01T14:30:00Z', ...over,
})
const settings = { schedule: 'daily', schedule_hour: 3, components: ['nginx_managed', 'php', 'certs', 'panel'], retention_count: 14, before_deploy: false,
  available_components: ['nginx_managed', 'nginx', 'php', 'certs', 'panel'], restorable: ['nginx_managed', 'nginx', 'php'], panel_export_ready: true }

async function mountPage(rows = [backup()]) {
  const r = createRouter({ history: createMemoryHistory(), routes: ['/', '/config'].map((p) => ({ path: p, component: { template: '<div />' } })) })
  r.push('/')
  await r.isReady()
  const ops: Record<string, unknown> = {}
  vi.spyOn(api, 'get').mockImplementation(async (url: string) => {
    if (url.startsWith('/backups?')) return { backups: { data: rows, current_page: 1, last_page: 1, per_page: 20, total: rows.length, from: 1, to: rows.length }, warning: null }
    if (url === '/backups/settings') return settings
    if (url.startsWith('/operations/')) return ops[url.split('/').pop()!]
    throw new Error(url)
  })
  const w = mount(BackupsPage, { global: { plugins: [r], stubs } })
  await flushPromises()
  return { w, ops }
}
const button = (w: ReturnType<typeof mount>, text: string) => w.findAll('button').find((b) => b.text().includes(text) || b.attributes('aria-label') === text)

describe('BackupsPage', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })

  it('lists backups and creates one with the chosen parts', async () => {
    const { w, ops } = await mountPage()
    expect(w.text()).toContain('Better Nginx config, PHP config, Certificates, Panel database')
    expect(w.text()).toContain('41 files')
    expect(w.text()).toContain('useless without that key')

    await button(w, 'Create backup')!.trigger('click')
    // drop the panel database
    // the settings card has the same label, the dialog's comes last
    const panel = w.findAll('label').filter((l) => l.text() === 'Panel database').pop()!
    await panel.find('input').setValue(false)
    ops['op1'] = { id: 'op1', status: 'succeeded', progress: 100, log: [], result: {}, error: null }
    const post = vi.spyOn(api, 'post').mockResolvedValue({ operation_id: 'op1' })
    const footer = w.findAll('button').filter((b) => b.text() === 'Create backup')
    await footer[footer.length - 1]!.trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledWith('/backups', { components: ['nginx_managed', 'php', 'certs'], note: null })
  })

  it('restore tests first and only applies after the archive id is typed', async () => {
    const { w, ops } = await mountPage()
    await button(w, 'Restore')!.trigger('click')
    // certs and panel are not offered
    const options = w.findAll('option').map((o) => o.text())
    expect(options).toContain('Better Nginx config')
    expect(options).not.toContain('Certificates')

    ops['t1'] = { id: 't1', status: 'succeeded', progress: 100, log: [], result: { changed: 1, unchanged: 2 }, error: null }
    const post = vi.spyOn(api, 'post').mockResolvedValue({ operation_id: 't1' })
    await button(w, 'Test first')!.trigger('click')
    await flushPromises()
    expect(post).toHaveBeenLastCalledWith('/backups/3/restore', { component: 'nginx_managed', dry_run: true, confirm: null })
    expect(w.text()).toContain('1 files would change, 2 already match')

    const apply = w.findAll('button').filter((b) => b.text() === 'Restore').pop()!
    expect(apply.attributes('disabled')).toBeDefined()
    await w.find('input[placeholder="bn-20261201-143100-1fc220"]').setValue('bn-20261201-143100-1fc220')
    expect(apply.attributes('disabled')).toBeUndefined()

    ops['r1'] = { id: 'r1', status: 'failed', progress: 100, log: [], result: { changed: 1 }, error: 'failed_test: nginx: [emerg] unknown directive "x"' }
    post.mockResolvedValue({ operation_id: 'r1' })
    await apply.trigger('click')
    await flushPromises()
    expect(post).toHaveBeenLastCalledWith('/backups/3/restore', { component: 'nginx_managed', dry_run: false, confirm: 'bn-20261201-143100-1fc220' })
    expect(w.find('[role="alert"]').text()).toContain('unknown directive "x"')
  })

  it('a backup without an archive can only be deleted', async () => {
    const { w } = await mountPage([backup({ status: 'missing', error: 'The archive is no longer on the server' })])
    expect(w.text()).toContain('Archive missing')
    for (const label of ['Check integrity', 'Download', 'Restore']) expect(button(w, label)!.attributes('disabled')).toBeDefined()
    expect(button(w, 'Delete')!.attributes('disabled')).toBeUndefined()
  })
})
