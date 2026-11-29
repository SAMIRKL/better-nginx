import { fileURLToPath } from 'node:url'
import { mergeConfig, defineConfig, configDefaults } from 'vitest/config'
import viteConfig from './vite.config.ts'

// vite.config exports a function (base depends on serve/build), resolve it for tests
const resolved = viteConfig({ command: 'serve', mode: 'test' })

export default mergeConfig(
  resolved,
  defineConfig({
    test: {
      environment: 'jsdom',
      setupFiles: ['src/__tests__/setup.ts'],
      include: ['src/**/*.spec.ts'],
      exclude: [...configDefaults.exclude, 'e2e/**'],
      root: fileURLToPath(new URL('./', import.meta.url)),
    },
  }),
)
