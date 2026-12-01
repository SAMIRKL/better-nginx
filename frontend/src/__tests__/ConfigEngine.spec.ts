import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { freshPinia } from './setup'
import { api } from '@/services/api'
import { useConfirmStore } from '@/stores/confirm'
import DeploymentDetail from '@/components/config/DeploymentDetail.vue'
import ConfigFileViewer from '@/components/config/ConfigFileViewer.vue'

// BnModal teleports to body; render inline for the tests
const stubs = { teleport: true }

const failed = {
  id: 7, status: 'failed_test', target: 'nginx', trigger: 'website', summary: 'a.test', test_only: false,
  restore_status: 'restored_but_invalid', files: ['/etc/nginx/better-nginx/sites/a.conf'], user: null, operation_id: null,
  started_at: null, finished_at: null, created_at: '2026-11-29T10:00:00Z',
  test_output: 'nginx: [emerg] unknown directive "foo" in /etc/nginx/better-nginx/sites/a.conf:3',
  reload_output: null, errors: [], warnings: [], conflicts: [], restore_test: { ok: false, output: 'x' },
  can_rollback: false, snapshot_id: 1,
  changes: [{ path: '/etc/nginx/better-nginx/sites/a.conf', existed_before: true, exists_after: true, stats: { added: 1, removed: 0 },
    hunks: [{ old_start: 1, new_start: 1, lines: [{ type: '+', old: null, new: 3, text: '    foo bar;' }] }] }],
}

describe('DeploymentDetail', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })

  it('shows a failed deploy with nginx output, the bad restore and the diff, and no rollback', async () => {
    vi.spyOn(api, 'get').mockResolvedValue(failed)
    const w = mount(DeploymentDetail, { props: { deploymentId: 7, open: true }, global: { stubs } })
    await flushPromises()
    const text = w.text()
    expect(text).toContain('nginx -t failed')
    expect(text).toContain('unknown directive "foo"')
    expect(text).toContain('already broken before this change')
    expect(text).toContain('foo bar;')
    expect(w.findAll('button').some((b) => b.text() === 'Roll back')).toBe(false)
  })

  it('rolls back after confirmation and follows the operation', async () => {
    vi.spyOn(api, 'get').mockImplementation(async (url: string) =>
      url.startsWith('/operations/') ? { id: 'op', status: 'succeeded', progress: 100, log: [], error: null } : { ...failed, status: 'succeeded', restore_status: 'not_needed', can_rollback: true },
    )
    const post = vi.spyOn(api, 'post').mockResolvedValue({ operation_id: 'op', deployment_id: 8 })
    vi.spyOn(useConfirmStore(), 'ask').mockResolvedValue(true)
    const w = mount(DeploymentDetail, { props: { deploymentId: 7, open: true }, global: { stubs } })
    await flushPromises()
    await w.findAll('button').find((b) => b.text() === 'Roll back')!.trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledWith('/config/deployments/7/rollback')
    expect(w.emitted('changed')).toBeTruthy()
  })
})

describe('ConfigFileViewer', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })

  const external = {
    id: 3, path: '/etc/nginx/better-nginx/sites/a.test.conf', real_path: null, is_symlink: false, ownership: 'external', role: 'site',
    sha256: 'aa', size: 10, mtime: null, parse_status: 'full', is_enabled: true, exists_on_disk: true, writable: false,
    content: 'server {}\n', parse_errors: [], analysis: null, websites: [],
  }
  const diff = { path: external.path, ownership: 'external', managed_sha256: 'aa', disk_sha256: 'bb', exists_on_disk: true, identical: false,
    stats: { added: 1, removed: 0 }, hunks: [{ old_start: 1, new_start: 1, lines: [{ type: '+', old: null, new: 2, text: '# by hand' }] }] }

  it('external file: shows the outside diff and overwrite sends the typed file name', async () => {
    vi.spyOn(api, 'get').mockImplementation(async (url: string) => {
      if (url.endsWith('/diff')) return diff
      if (url.startsWith('/operations/')) return { id: 'op', status: 'succeeded', progress: 100, log: [], error: null }
      return external
    })
    const post = vi.spyOn(api, 'post').mockResolvedValue({ operation_id: 'op' })
    const ask = vi.spyOn(useConfirmStore(), 'ask').mockResolvedValue(true)
    const w = mount(ConfigFileViewer, { props: { fileId: 3, open: true }, global: { stubs } })
    await flushPromises()

    expect(w.text()).toContain('changed outside Better Nginx')
    expect(w.text()).toContain('# by hand')
    await w.findAll('button').find((b) => b.text() === 'Restore managed version')!.trigger('click')
    await flushPromises()
    expect(ask.mock.calls[0]![0].requireText).toBe('a.test.conf')
    expect(post).toHaveBeenCalledWith('/config/files/3/overwrite', { confirm: 'a.test.conf' })
  })

  it('cancelled confirmation sends nothing', async () => {
    vi.spyOn(api, 'get').mockImplementation(async (url: string) => (url.endsWith('/diff') ? diff : external))
    const post = vi.spyOn(api, 'post')
    vi.spyOn(useConfirmStore(), 'ask').mockResolvedValue(false)
    const w = mount(ConfigFileViewer, { props: { fileId: 3, open: true }, global: { stubs } })
    await flushPromises()
    await w.findAll('button').find((b) => b.text() === 'Keep disk version')!.trigger('click')
    await flushPromises()
    expect(post).not.toHaveBeenCalled()
  })
})
