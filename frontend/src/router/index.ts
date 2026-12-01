import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import AppLayout from '@/layouts/AppLayout.vue'


// section = the nav key, used for breadcrumbs + document title
const appRoutes: RouteRecordRaw[] = [
  { path: '', name: 'dashboard', component: () => import('@/pages/dashboard/DashboardPage.vue'), meta: { section: 'dashboard' } },
  { path: 'websites', name: 'websites', component: () => import('@/pages/websites/WebsitesPage.vue'), meta: { section: 'websites' } },
  { path: 'websites/new', name: 'websites.create', component: () => import('@/pages/websites/WebsiteCreatePage.vue'), meta: { section: 'websites' } },
  { path: 'websites/:id(\\d+)', name: 'websites.show', component: () => import('@/pages/websites/WebsiteDetailPage.vue'), meta: { section: 'websites' } },
  { path: 'proxy', name: 'proxy', component: () => import('@/pages/proxy/ProxyPage.vue'), meta: { section: 'proxy' } },
  // a proxy host is a website with a proxy template
  { path: 'proxy/new', redirect: { path: '/websites/new', query: { template: 'proxy' } } },
  { path: 'ssl', name: 'ssl', component: () => import('@/pages/ssl/SslPage.vue'), meta: { section: 'ssl' } },
  { path: 'ssl/issue', name: 'ssl.issue', component: () => import('@/pages/ssl/SslIssuePage.vue'), meta: { section: 'ssl' } },
  { path: 'ssl/:id(\\d+)', name: 'ssl.show', component: () => import('@/pages/ssl/SslDetailPage.vue'), meta: { section: 'ssl' } },
  { path: 'config', name: 'config', component: () => import('@/pages/config/ConfigPage.vue'), meta: { section: 'config' } },
  { path: 'config/files/:id(\\d+)/edit', name: 'config.edit', component: () => import('@/pages/config/ConfigEditorPage.vue'), meta: { section: 'config' } },
  { path: 'logs', name: 'logs', component: () => import('@/pages/logs/LogsPage.vue'), meta: { section: 'logs' } },
  { path: 'monitoring', name: 'monitoring', component: () => import('@/pages/monitoring/MonitoringPage.vue'), meta: { section: 'monitoring' } },
  { path: 'notifications', name: 'notifications', component: () => import('@/pages/notifications/NotificationsPage.vue'), meta: { section: 'notifications' } },
  { path: 'security', name: 'security', component: () => import('@/pages/security/SecurityPage.vue'), meta: { section: 'security' } },
  { path: 'php', name: 'php', component: () => import('@/pages/php/PhpPage.vue'), meta: { section: 'php' } },
  { path: 'services', name: 'services', component: () => import('@/pages/services/ServicesPage.vue'), meta: { section: 'services' } },
  { path: 'backups', name: 'backups', component: () => import('@/pages/backups/BackupsPage.vue'), meta: { section: 'backups' } },
  { path: 'updates', name: 'updates', component: () => import('@/pages/updates/UpdatesPage.vue'), meta: { section: 'updates' } },
  { path: 'discovery', name: 'discovery', component: () => import('@/pages/discovery/DiscoveryPage.vue'), meta: { section: 'discovery' } },
  { path: 'settings', name: 'settings', component: () => import('@/pages/settings/SettingsPage.vue'), meta: { section: 'settings' } },
]

const routes: RouteRecordRaw[] = [
  { path: '/login', name: 'login', component: () => import('@/pages/auth/LoginPage.vue'), meta: { guest: true } },
  { path: '/', component: AppLayout, children: appRoutes, meta: { requiresAuth: true } },
  { path: '/:pathMatch(.*)*', redirect: '/' },
]

const router = createRouter({
  history: createWebHistory('/'),
  routes,
  scrollBehavior: () => ({ top: 0 }),
})

router.beforeEach(async (to) => {
  const auth = useAuthStore()
  if (!auth.checked) await auth.fetchMe()

  if (to.matched.some((r) => r.meta.requiresAuth) && !auth.isLoggedIn) {
    return { name: 'login', query: to.fullPath !== '/' ? { redirect: to.fullPath } : undefined }
  }
  if (to.meta.guest && auth.isLoggedIn) return { path: '/' }
})

export default router
