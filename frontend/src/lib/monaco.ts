/**
 * Lean Monaco: the editor itself with its usual contributions (find/replace,
 * folding, comments, multi cursor...) but none of the ~80 bundled languages and
 * no TS/CSS/HTML/JSON workers. Only nginx and ini are registered, by us.
 * The import list is editor.main.js minus the languages, keep it in sync on upgrades.
 */
import './monacoContrib.js'

import * as api from 'monaco-editor/editor/editor.api.js'
import EditorWorker from 'monaco-editor/editor/editor.worker.js?worker'
import { registerNginx } from './nginxLanguage'

declare global {
  interface Window {
    MonacoEnvironment?: { getWorker: (id: string, label: string) => Worker }
  }
}

window.MonacoEnvironment = { getWorker: () => new EditorWorker() }
registerNginx(api)

export const monaco = api
export type Monaco = typeof api
