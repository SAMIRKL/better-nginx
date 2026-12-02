import { describe, it, expect, beforeEach, vi, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createRouter, createMemoryHistory } from 'vue-router'
import { freshPinia } from './setup'
import { api, ApiError } from '@/services/api'
import UpdatesPage from '@/pages/updates/UpdatesPage.vue'
import type { UpdateState, UpdateStatus } from '@/types/update'

const stubs = { teleport: true }
async function plugins() {
  const r = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<div />' } }, { path: '/updates', component: { template: '<div />' }, meta: { section: 'updates' } }] })
  r.push('/updates')
  await r.isReady()
  return [r]
}
const button = (w: ReturnType<typeof mount>, text: string) => w.findAll('button').find((b) => b.text().includes(text))
const pkg = 'better-nginx-1.1.0-linux-amd64.tar.gz'

const state = (over: Partial<UpdateState> = {}): UpdateState => ({
  id: '1', kind: 'update', status: 'running', from: '1.0.0', to: '1.1.0', started_at: '2026-12-01T10:00:00Z', rolled_back: false,
  steps: [{ at: '2026-12-01T10:00:00Z', message: 'Package verified' }], ...over,
})
const status = (over: Partial<UpdateStatus> = {}): UpdateStatus => ({
  current: '1.0.0', agent_version: '1.0.0', panel_version: '1.0.0', state: null, packages: [], incoming_dir: '/var/lib/better-nginx/updates/incoming',
  release_key: true, feed_configured: false, history: [], ...over,
})
const info = { name: pkg, version: '1.1.0', arch: 'amd64', built_at: '2026-12-01T09:00:00Z', commit: 'abc1234', changelog: '- faster discovery', size: 71_000_000, sha256: 'a'.repeat(64), current: '1.0.0', newer: true }

describe('UpdatesPage', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })
  afterEach(() => vi.useRealTimers())

  it('says honestly when no feed is configured and never calls it', async () => {
    const get = vi.spyOn(api, 'get').mockResolvedValue(status())
    const post = vi.spyOn(api, 'post')
    const w = mount(UpdatesPage, { global: { stubs, plugins: await plugins() } })
    await flushPromises()
    expect(get).toHaveBeenCalledWith('/updates')
    expect(w.text()).toContain('Update checks are off')
    expect(button(w, 'Check for updates')).toBeUndefined()
    expect(post).not.toHaveBeenCalled()
  })

  it('checks the feed by itself when the page opens and shows what is out', async () => {
    vi.spyOn(api, 'get').mockResolvedValue(status({ feed_configured: true }))
    const post = vi.spyOn(api, 'post').mockResolvedValue({ configured: true, version: '1.1.0', current: '1.0.0', newer: true, released_at: null, changelog: 'Fixes\n- faster\n  discovery\n- less memory', file: pkg, sha256: null })
    const w = mount(UpdatesPage, { global: { stubs, plugins: await plugins() } })
    await flushPromises()
    expect(post).toHaveBeenCalledTimes(1)
    expect(post).toHaveBeenCalledWith('/updates/check')
    expect(w.text()).toContain('1.1.0 is available')
    // wrapped lines joined, list items kept apart
    expect(w.find('pre').text()).toBe('Fixes\n- faster discovery\n- less memory')
  })

  it('a feed that can not be reached on open is not an error popup', async () => {
    vi.spyOn(api, 'get').mockResolvedValue(status({ feed_configured: true }))
    vi.spyOn(api, 'post').mockRejectedValue(new ApiError('Could not read the update feed: timeout', 422, null))
    const { useToastStore } = await import('@/stores/toast')
    const w = mount(UpdatesPage, { global: { stubs, plugins: await plugins() } })
    await flushPromises()
    expect(useToastStore().items).toHaveLength(0)
    // the button is still there to try by hand
    expect(button(w, 'Check for updates')).toBeDefined()
  })

  it('warns when the server has no release key', async () => {
    vi.spyOn(api, 'get').mockResolvedValue(status({ release_key: false }))
    const w = mount(UpdatesPage, { global: { stubs, plugins: await plugins() } })
    await flushPromises()
    expect(w.text()).toContain('No release key on this server')
  })

  it('verifies a waiting package, then installs it with a backup first', async () => {
    vi.spyOn(api, 'get').mockResolvedValue(status({ packages: [pkg] }))
    const post = vi.spyOn(api, 'post').mockImplementation(async (url: string) => {
      if (url === '/updates/inspect') return info
      if (url === '/updates/apply') return { state: state() }
      throw new Error(url)
    })
    const w = mount(UpdatesPage, { global: { stubs, plugins: await plugins() } })
    await flushPromises()
    await button(w, 'Verify')!.trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledWith('/updates/inspect', { name: pkg })
    expect(w.text()).toContain('Signature verified')
    expect(w.text()).toContain('- faster discovery')

    await button(w, 'Install 1.1.0')!.trigger('click')
    await flushPromises()
    expect(w.text()).toContain('Back up the nginx and PHP config')
    await button(w, 'Install now')!.trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledWith('/updates/apply', { name: pkg, backup: true, allow_downgrade: false })
    expect(w.text()).toContain('Updating 1.0.0 → 1.1.0')
  })

  it('an older package needs the downgrade switch', async () => {
    vi.spyOn(api, 'get').mockResolvedValue(status({ packages: [pkg] }))
    vi.spyOn(api, 'post').mockResolvedValue({ ...info, version: '0.9.0', newer: false })
    const w = mount(UpdatesPage, { global: { stubs, plugins: await plugins() } })
    await flushPromises()
    await button(w, 'Verify')!.trigger('click')
    await flushPromises()
    expect(w.text()).toContain('Not newer than the installed version')
    await button(w, 'Install 0.9.0')!.trigger('click')
    await flushPromises()
    expect(button(w, 'Install now')!.attributes('disabled')).toBeDefined()
  })

  it('keeps following while the panel restarts and reports the result', async () => {
    vi.useFakeTimers()
    const seq: (UpdateStatus | Error)[] = [
      status({ state: state() }),
      new ApiError('Network error — is the panel reachable?', 0, null),
      new ApiError('Bad gateway', 502, null),
      status({ current: '1.1.0', state: state({ status: 'succeeded', steps: [...state().steps, { at: '2026-12-01T10:01:00Z', message: '1.1.0 is running' }] }) }),
    ]
    vi.spyOn(api, 'get').mockImplementation(async () => {
      const next = seq.length > 1 ? seq.shift()! : seq[0]
      if (next instanceof Error) throw next
      return next
    })
    const w = mount(UpdatesPage, { global: { stubs, plugins: await plugins() } })
    await flushPromises()
    expect(w.text()).toContain('Updating 1.0.0 → 1.1.0')
    await vi.advanceTimersByTimeAsync(1600)
    expect(w.text()).toContain('The panel is restarting')
    await vi.advanceTimersByTimeAsync(2100)
    await vi.advanceTimersByTimeAsync(2100)
    expect(w.text()).toContain('Better Nginx 1.1.0 is running.')
    expect(button(w, 'Reload the page')).toBeDefined()
  })

  it('rollback needs the word typed in', async () => {
    const done = state({ status: 'succeeded' })
    vi.spyOn(api, 'get').mockResolvedValue(status({ current: '1.1.0', history: [done] }))
    const post = vi.spyOn(api, 'post').mockResolvedValue({ state: state({ kind: 'rollback', from: '1.1.0', to: '1.0.0' }) })
    const w = mount(UpdatesPage, { global: { stubs, plugins: await plugins() } })
    await flushPromises()
    await button(w, 'Roll back to 1.0.0')!.trigger('click')
    await flushPromises()
    const rollbackButtons = w.findAll('button').filter((b) => b.text() === 'Roll back')
    const confirmBtn = rollbackButtons[rollbackButtons.length - 1]!
    expect(confirmBtn.attributes('disabled')).toBeDefined()
    await w.find('input[placeholder="rollback"]').setValue('rollback')
    await confirmBtn.trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledWith('/updates/rollback', { confirm: 'rollback' })
    expect(w.text()).toContain('Rolling back 1.1.0 → 1.0.0')
  })
})
