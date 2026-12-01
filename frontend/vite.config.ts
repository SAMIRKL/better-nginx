import { fileURLToPath, URL } from 'node:url'

import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import tailwindcss from '@tailwindcss/vite'

// In dev we proxy the api to `php artisan serve` so everything is same-origin
// and the sanctum session cookie just works.
const backend = process.env.BN_BACKEND_URL ?? 'http://127.0.0.1:8000'

export default defineConfig(({ command }) => ({
  // the built spa is served by laravel from public/app
  base: command === 'build' ? '/app/' : '/',
  plugins: [vue(), tailwindcss()],
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./src', import.meta.url)),
      // monaco's exports map only covers .js files, its codicon css has to be reached directly
      'monaco-css': fileURLToPath(new URL('./node_modules/monaco-editor/esm/vs/base/browser/ui/codicons/codicon', import.meta.url)),
    },
  },
  server: {
    port: 5173,
    proxy: {
      '/api': { target: backend, changeOrigin: false },
      '/sanctum': { target: backend, changeOrigin: false },
    },
  },
  build: {
    outDir: '../backend/public/app',
    emptyOutDir: true,
    chunkSizeWarningLimit: 4000,
  },
}))
