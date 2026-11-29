import './assets/main.css'

import { createApp } from 'vue'
import { createPinia } from 'pinia'

import App from './App.vue'
import router from './router'
import { i18n } from './i18n'
import { setUnauthenticatedHandler } from './services/api'
import { useAuthStore } from './stores/auth'
import { useUiStore } from './stores/ui'

const app = createApp(App)
const pinia = createPinia()

app.use(pinia)
app.use(i18n)
app.use(router)

// init theme/locale side effects early
useUiStore()

// session expired somewhere in the middle of using the panel -> back to login
setUnauthenticatedHandler(() => {
  const auth = useAuthStore()
  if (auth.isLoggedIn) {
    auth.clear()
    router.push({ name: 'login', query: { redirect: router.currentRoute.value.fullPath } })
  }
})

app.mount('#app')
