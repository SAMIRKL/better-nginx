import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createRouter, createMemoryHistory } from 'vue-router'
import { freshPinia } from './setup'
import LoginPage from '@/pages/auth/LoginPage.vue'
import { useAuthStore } from '@/stores/auth'
import { ApiError } from '@/services/api'

function makeRouter() {
  return createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<div/>' } }, { path: '/login', component: LoginPage }] })
}

describe('LoginPage', () => {
  beforeEach(() => freshPinia())

  it('validates required fields before calling the api', async () => {
    const auth = useAuthStore()
    const spy = vi.spyOn(auth, 'login')
    const wrapper = mount(LoginPage, { global: { plugins: [makeRouter()] } })
    await wrapper.find('form').trigger('submit')
    expect(spy).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('This field is required.')
  })

  it('shows the server error message on failed login', async () => {
    const auth = useAuthStore()
    vi.spyOn(auth, 'login').mockRejectedValue(
      new ApiError('The provided credentials are incorrect.', 422, { username: ['The provided credentials are incorrect.'] }),
    )
    const wrapper = mount(LoginPage, { global: { plugins: [makeRouter()] } })
    const inputs = wrapper.findAll('input')
    await inputs[0]!.setValue('admin')
    await inputs[1]!.setValue('wrong-password')
    await wrapper.find('form').trigger('submit')
    await flushPromises()
    expect(wrapper.find('[role="alert"]').text()).toContain('The provided credentials are incorrect.')
  })
})
