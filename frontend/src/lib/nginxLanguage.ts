import type * as Api from 'monaco-editor/editor/editor.api.js'

// blocks get their own colour so the structure stands out
const BLOCKS = ['http', 'server', 'location', 'upstream', 'events', 'stream', 'map', 'geo', 'split_clients', 'if', 'limit_except', 'types', 'mail']

// the directives people type most, for completion. not a full list, nginx -t is the real judge
const DIRECTIVES = [
  'listen', 'server_name', 'root', 'index', 'try_files', 'return', 'rewrite', 'include', 'error_page', 'access_log', 'error_log',
  'client_max_body_size', 'keepalive_timeout', 'sendfile', 'tcp_nopush', 'gzip', 'gzip_types', 'gzip_comp_level', 'gzip_vary', 'expires',
  'add_header', 'proxy_pass', 'proxy_set_header', 'proxy_http_version', 'proxy_read_timeout', 'proxy_connect_timeout', 'proxy_send_timeout',
  'proxy_buffering', 'proxy_cache', 'proxy_cache_valid', 'proxy_redirect', 'fastcgi_pass', 'fastcgi_param', 'fastcgi_index', 'fastcgi_split_path_info',
  'ssl_certificate', 'ssl_certificate_key', 'ssl_protocols', 'ssl_ciphers', 'ssl_prefer_server_ciphers', 'ssl_session_cache', 'ssl_session_timeout',
  'http2', 'allow', 'deny', 'auth_basic', 'auth_basic_user_file', 'limit_req', 'limit_req_zone', 'limit_conn', 'limit_conn_zone', 'set',
  'resolver', 'charset', 'autoindex', 'alias', 'internal', 'default_type', 'worker_processes', 'worker_connections', 'user', 'pid',
]

const SNIPPETS: { label: string; detail: string; body: string }[] = [
  { label: 'location block', detail: 'location /path/ { ... }', body: 'location ${1:/path/} {\n\t$0\n}' },
  { label: 'server block', detail: 'a plain HTTP server', body: 'server {\n\tlisten 80;\n\tserver_name ${1:example.com};\n\n\t$0\n}' },
  { label: 'proxy to a backend', detail: 'proxy_pass with the usual headers', body: 'location ${1:/} {\n\tproxy_pass ${2:http://127.0.0.1:3000};\n\tproxy_set_header Host \\$host;\n\tproxy_set_header X-Real-IP \\$remote_addr;\n\tproxy_set_header X-Forwarded-For \\$proxy_add_x_forwarded_for;\n\tproxy_set_header X-Forwarded-Proto \\$scheme;\n}' },
  { label: 'gzip', detail: 'compress text responses', body: 'gzip on;\ngzip_vary on;\ngzip_comp_level 5;\ngzip_types text/plain text/css application/json application/javascript application/xml image/svg+xml;' },
  { label: 'static cache headers', detail: 'long expiry for assets', body: 'location ~* \\.(css|js|png|jpg|jpeg|gif|svg|ico|woff2?)$ {\n\texpires ${1:30d};\n\taccess_log off;\n}' },
  { label: 'deny hidden files', detail: '.git, .env and friends', body: 'location ~ /\\.(?!well-known) {\n\tdeny all;\n}' },
]

export function registerNginx(monaco: typeof Api): void {
  monaco.languages.register({ id: 'nginx', extensions: ['.conf'] })
  monaco.languages.setLanguageConfiguration('nginx', {
    comments: { lineComment: '#' },
    brackets: [['{', '}']],
    autoClosingPairs: [
      { open: '{', close: '}' },
      { open: '"', close: '"', notIn: ['string'] },
      { open: "'", close: "'", notIn: ['string'] },
    ],
    surroundingPairs: [{ open: '"', close: '"' }, { open: "'", close: "'" }],
    folding: { markers: { start: /\{\s*$/, end: /^\s*\}/ } },
  })
  monaco.languages.setMonarchTokensProvider('nginx', {
    blocks: BLOCKS,
    tokenizer: {
      // start of a statement: the directive name
      root: [
        [/\s+/, 'white'],
        [/#.*$/, 'comment'],
        [/[{};]/, 'delimiter.bracket'],
        [/[a-z_][a-z0-9_]*/, { cases: { '@blocks': { token: 'keyword', next: '@args' }, '@default': { token: 'type.identifier', next: '@args' } } }],
        [/\S+/, { token: 'identifier', next: '@args' }],
      ],
      args: [
        [/\s+/, 'white'],
        [/#.*$/, 'comment'],
        [/;/, { token: 'delimiter', next: '@pop' }],
        [/\{/, { token: 'delimiter.bracket', next: '@pop' }],
        [/\}/, { token: 'delimiter.bracket', next: '@pop' }],
        [/"/, { token: 'string', next: '@dstring' }],
        [/'/, { token: 'string', next: '@sstring' }],
        [/\$\{?[A-Za-z_][A-Za-z0-9_]*\}?/, 'variable'],
        [/(~\*|~|=|\^~)(?=\s)/, 'operator'],
        [/\b\d+(\.\d+)?(ms|s|m|h|d|w|M|y|k|K|g|G)?\b/, 'number'],
        [/\b(on|off)\b/, 'keyword'],
        [/[^\s;{}"'#$]+/, 'string.unquoted'],
        [/\$/, 'string.unquoted'],
      ],
      dstring: [
        [/\$\{?[A-Za-z_][A-Za-z0-9_]*\}?/, 'variable'],
        [/\\./, 'string.escape'],
        [/"/, { token: 'string', next: '@pop' }],
        [/[^"\\$]+/, 'string'],
        [/./, 'string'],
      ],
      sstring: [
        [/\\./, 'string.escape'],
        [/'/, { token: 'string', next: '@pop' }],
        [/[^'\\]+/, 'string'],
      ],
    },
  } as Api.languages.IMonarchLanguage)

  monaco.languages.registerCompletionItemProvider('nginx', {
    provideCompletionItems(model, position) {
      const word = model.getWordUntilPosition(position)
      const range = { startLineNumber: position.lineNumber, endLineNumber: position.lineNumber, startColumn: word.startColumn, endColumn: word.endColumn }
      // only offer directive names at the start of a statement
      const before = model.getLineContent(position.lineNumber).slice(0, word.startColumn - 1)
      if (before.trim() !== '') return { suggestions: [] }
      const Kind = monaco.languages.CompletionItemKind
      return {
        suggestions: [
          ...[...BLOCKS, ...DIRECTIVES].map((d) => ({ label: d, kind: Kind.Keyword, insertText: d + ' ', range })),
          ...SNIPPETS.map((s) => ({
            label: s.label, detail: s.detail, kind: Kind.Snippet, insertText: s.body, range,
            insertTextRules: monaco.languages.CompletionItemInsertTextRule.InsertAsSnippet,
          })),
        ],
      }
    },
  })

  // php-fpm pool files are ini
  monaco.languages.register({ id: 'ini' })
  monaco.languages.setLanguageConfiguration('ini', { comments: { lineComment: ';' } })
  monaco.languages.setMonarchTokensProvider('ini', {
    tokenizer: {
      root: [
        [/^\s*[;#].*$/, 'comment'],
        [/^\s*\[[^\]]*\]/, 'keyword'],
        [/^\s*[A-Za-z0-9_.[\]]+(?=\s*=)/, 'type.identifier'],
        [/=/, 'delimiter'],
        [/"[^"]*"/, 'string'],
        [/.+/, 'string.unquoted'],
      ],
    },
  })
}
