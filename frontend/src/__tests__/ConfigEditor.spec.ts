import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createRouter, createMemoryHistory } from 'vue-router'
import { freshPinia } from './setup'
import { api } from '@/services/api'
import { useConfirmStore } from '@/stores/confirm'
import ConfigEditorPage from '@/pages/config/ConfigEditorPage.vue'

// monaco can't run in jsdom; a failing load is also how the textarea fallback gets used
vi.mock('@/lib/monaco', () => {
  throw new Error('no monaco in tests')
})

const stubs = { teleport: true }
const okOp = { id: 'op', status: 'succeeded', progress: 100, log: [], error: null }
const MINE = 'server {\n    listen 80;\n    return 200 "one";\n}\n'
const file = (over: Record<string, unknown> = {}) => ({
  id: 4, path: '/etc/nginx/conf.d/mine.conf', real_path: null, is_symlink: false, ownership: 'managed', role: 'other', sha256: 'a'.repeat(64),
  size: 40, mtime: null, parse_status: 'full', is_enabled: true, exists_on_disk: true, writable: true, content: MINE, parse_errors: [], analysis: null,
  websites: [], edit_blocked: null, ...over,
})

async function mountAt(f = file()) {
  const r = createRouter({ history: createMemoryHistory(), routes: [
    { path: '/config', component: { template: '<div />' } },
    { path: '/config/files/:id/edit', component: ConfigEditorPage },
  ] })
  r.push('/config/files/4/edit')
  await r.isReady()
  vi.spyOn(api, 'get').mockImplementation(async (url: string) => {
    if (url === '/config/files/4') return f
    if (url.startsWith('/operations/')) return okOp
    throw new Error(url)
  })
  const w = mount({ template: '<RouterView />' }, { global: { plugins: [r], stubs } })
  await flushPromises()
  await flushPromises()
  return { w, r }
}
const button = (w: ReturnType<typeof mount>, text: string) => w.findAll('button').find((b) => b.text().includes(text))

describe('ConfigEditorPage', () => {
  beforeEach(() => {
    freshPinia()
    vi.restoreAllMocks()
  })

  it('saves with the version it was opened on and shows nginx -t errors on their line', async () => {
    const { w } = await mountAt()
    const area = w.find('textarea')
    expect((area.element as HTMLTextAreaElement).value).toBe(MINE)
    // nothing changed yet
    expect(button(w, 'Save and apply')!.attributes('disabled')).toBeDefined()

    const post = vi.spyOn(api, 'post').mockResolvedValue({
      parse_errors: [],
      test: { ok: false, output: 'nginx: [emerg] unknown directive "retrun" in /etc/nginx/conf.d/mine.conf:3\nnginx: configuration file /etc/nginx/nginx.conf test failed' },
    })
    await area.setValue(MINE.replace('return', 'retrun'))
    await button(w, 'Test with nginx')!.trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledWith('/config/files/4/validate', { content: MINE.replace('return', 'retrun'), test: true })
    expect(w.text()).toContain('Line 3: nginx: [emerg] unknown directive "retrun"')

    const put = vi.spyOn(api, 'put').mockResolvedValue({ operation_id: 'op', deployment_id: 3 })
    vi.spyOn(useConfirmStore(), 'ask').mockResolvedValue(true)
    await area.setValue(MINE.replace('one', 'two'))
    await button(w, 'Save and apply')!.trigger('click')
    await flushPromises()
    expect(put).toHaveBeenCalledWith('/config/files/4', { content: MINE.replace('one', 'two'), base_sha256: 'a'.repeat(64), summary: undefined })
  })

  it('files the panel generates open read only with the reason', async () => {
    const { w } = await mountAt(file({ edit_blocked: 'Generated from the settings of Shop. Edit the website instead (it has a field for extra directives).' }))
    expect(w.text()).toContain('Generated from the settings of Shop')
    expect(button(w, 'Save and apply')).toBeUndefined()
    expect(w.find('textarea').attributes('readonly')).toBeDefined()
  })

  it('warns before writing over a file of the existing setup and before leaving with unsaved edits', async () => {
    const { w, r } = await mountAt()
    expect(w.text()).toContain('belongs to the existing nginx setup')
    const confirm = useConfirmStore()
    const ask = vi.spyOn(confirm, 'ask').mockResolvedValue(false)
    const put = vi.spyOn(api, 'put')
    await w.find('textarea').setValue(MINE + '# x\n')
    await button(w, 'Save and apply')!.trigger('click')
    await flushPromises()
    expect(ask.mock.calls[0]![0].title).toBe('Change a file of the existing setup?')
    expect(put).not.toHaveBeenCalled()

    await r.push('/config')
    await flushPromises()
    expect(ask.mock.calls[1]![0].title).toBe('Leave without saving?')
    expect(r.currentRoute.value.path).toBe('/config/files/4/edit')
  })
})
