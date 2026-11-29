import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import { api } from '@/services/api'
import type { User } from '@/types/api'

export const useAuthStore = defineStore('auth', () => {
  const user = ref<User | null>(null)
  // true once we asked the backend at least once, so the router guard doesn't redirect too early
  const checked = ref(false)

  const isLoggedIn = computed(() => user.value !== null)

  async function fetchMe() {
    try {
      user.value = await api.get<User>('/auth/me')
    } catch {
      user.value = null
    } finally {
      checked.value = true
    }
  }

  async function login(username: string, password: string, remember = false) {
    await api.csrf()
    user.value = await api.post<User>('/auth/login', { username, password, remember })
    checked.value = true
    return user.value
  }

  async function logout() {
    try {
      await api.post('/auth/logout')
    } finally {
      user.value = null
    }
  }

  function clear() {
    user.value = null
  }

  return { user, checked, isLoggedIn, fetchMe, login, logout, clear }
})
