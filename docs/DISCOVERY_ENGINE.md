# Discovery engine

Discovery answers "what is on this box right now?" without changing anything. It runs at
install time, from the Import Wizard, and on demand (`POST /api/v1/discovery/run`).

**Rule #1: discovery is read-only.** It runs `nginx -V`, `nginx -T`, `php-fpm -tt` and
reads files. It never writes, reloads or normalizes.

## Flow

```text
RunDiscoveryJob
  ├─ agent nginx.detect     → binary, -V build info, conf path, error_log, unit, running
  ├─ agent agent.info       → policy roots (what the agent may read at all)
  ├─ agent nginx.dump       → -T output + exit code (stderr kept for the UI)
  ├─ agent file.tree        → sites-available / conf.d etc., to find files nginx does NOT load
  ├─ agent file.read        → contents of those unloaded files (symlink targets of loaded files skipped)
  ├─ agent file.stat        → sha256 / size / mtime for every file
  ├─ agent php.detect       → fpm + cli installs, pool files, -tt output, listener state
  ├─ agent service.list     → nginx/php units + state (empty without systemd)
  ├─ BuildInfoParser        → version, edition, prefix, conf path, pid path, modules
  ├─ DumpSplitter           → split -T output into files ("# configuration file X:")
  ├─ Parser per file        → lossless AST, confidence
  ├─ ConfigAnalyzer         → server blocks, server_name, listen, root, ssl_*, upstreams,
  │                           fastcgi_pass/proxy_pass refs, include graph, log paths
  ├─ cert.scan + cert.inspect → every ssl_certificate path + /etc/letsencrypt/live (public part only)
  ├─ CapabilityRegistry     → available / unavailable / unknown per feature
  └─ persist (one transaction) → discovered_services, discovered_configurations,
                                 configuration_files, php_versions, php_pools, certificates
```

## Nginx detection

The agent looks for the binary in this order and stops at the first that runs `-V`:

1. `nginx.binary` from the policy file (admin override)
2. `ExecStart` of `nginx.service` / `openresty.service` / `angie.service` (`systemctl show`)
3. `/proc/*/exe` of a process whose cmdline starts with `nginx: master process`
4. `$PATH` + `/usr/sbin`, `/usr/local/sbin`, `/usr/local/nginx/sbin`, `/opt/nginx/sbin`

From a running master we also pick up `-c <conf>` / `-p <prefix>` from its cmdline, since
those override the compiled defaults.

`nginx -V` prints to **stderr**. We parse:

- `nginx version: nginx/1.24.0` → version; `(nginx-plus-rNN)` → edition `plus`
- `built with OpenSSL ...`, `TLS SNI support enabled`
- `configure arguments:` → `--prefix`, `--conf-path`, `--pid-path`, `--error-log-path`,
  `--http-log-path`, `--with-*` (static modules), `--add-module`/`--add-dynamic-module`

## Effective config (`nginx -T`)

- We run `nginx -T -c <conf>` and keep stdout, stderr and the exit code separately.
- Exit code != 0 → discovery status is `failed` with the stderr diagnostics; we still store
  what we could read from the files directly but mark everything `invalid` / low confidence.
  We never report a failed dump as success.
- The dump separates files with `# configuration file /path/to/file:` lines. `DumpSplitter`
  rebuilds `[path => content]` from that.
- `load_module` directives give the dynamic module list.

## Parser

Hand written lexer + recursive descent parser (no regex soup):

- tokens: word, single/double-quoted strings (with `\` escapes), `{`, `}`, `;`, comments
- variables (`$host`, `${var}`) stay part of the word token
- `*_by_lua_block { ... }` bodies are captured raw (they're Lua, not nginx syntax)
- the AST keeps comments and blank-line info, and every node remembers its source span

If the parser hits something it can't handle (unbalanced braces, unterminated quote) it
records the error with line/column, keeps the raw source, and sets confidence `partial`
or `failed`. Unknown directives are just directives — we never drop them.

Confidence:

| value | meaning |
|-------|---------|
| `full` | parsed cleanly, all directives understood by analyzer |
| `partial` | parsed, but contains raw blocks (lua) or directives we don't model |
| `failed` | syntax error; raw source stored only |

## PHP detection

CLI and FPM are discovered separately — `php -v` says nothing about what nginx talks to.

- FPM binaries: `/usr/sbin/php-fpm*`, `/usr/local/sbin/php-fpm`, `/opt/remi/*/root/usr/sbin/php-fpm`, `/opt/php*/sbin/php-fpm` + `ExecStart` of `php*-fpm` units.
- For each FPM: `-v` (version), `-tt` (effective config dump: global + every pool with
  resolved values), `-i` (php.ini path, scan dir), `-m` (extensions).
- Pools: from `-tt` we get the authoritative values; we also read the pool files so the UI
  can show the source (`include=` in php-fpm.conf is followed).
- Socket check: for unix listeners the agent `stat`s the socket (exists, owner, group,
  mode); for TCP it checks the port is listening via `/proc/net/tcp{,6}`.

## Service discovery

`systemctl list-unit-files --type=service` filtered by `service_patterns`, then
`systemctl show -p ActiveState,SubState,MainPID,ExecStart,FragmentPath,UnitFileState`.
Without systemd (`/run/systemd/system` missing — containers, sysvinit) the agent reports
`init: none` and falls back to process checks; reload goes through `nginx -s reload`.

## Import Wizard

After discovery the SPA shows `/discovery` with counts (server blocks, domains, certs,
upstreams, PHP versions, FPM services, unknown/invalid files, warnings) and lets the admin:

1. import all supported → every server block with confidence `full` becomes a read-only
   *imported* website record (file stays exactly as it is)
2. pick files individually
3. keep everything read-only (default; nothing to do)
4. review unknown/invalid files (opens the read-only viewer)
5. skip and continue
6. run discovery again

"Import" creates panel records pointing at the original file. It never rewrites it.

A redirect block (`listen 80; return 301 https://...`) is imported together with the
https block it sends to when the target host is one of the https block's names and
their names overlap, so `example.com www.example.com → https://example.com` is one
website, not two.

### Editing an imported site

The website's Configuration tab edits the file in place (`ImportedSiteEditor`):

- the payload carries each of the site's server blocks as its exact text plus a few
  parsed settings; the rest of the file is only listed (`others`)
- blocks mode: each block must still parse as exactly one `server { }`; settings mode
  (body size, certificate, per-location `proxy_pass` and proxy timeouts) changes only
  the lines involved, inserting a directive after `server_name` / the last directive
  when it isn't there
- edits are spliced into the file by byte offset, back to front; nothing outside the
  site's blocks moves except the line numbers after it
- `base_sha256` from the GET must still match the file on disk (422 when it changed),
  and the deployment pins it again (`mustMatch`)
- the first save of a file not yet managed needs `adopt: true`: snapshot + ownership
  `managed`, then the usual pipeline (`nginx -t`, reload, rollback on failure)
- after a successful deploy every virtual host of that file is relocated by its new
  offset, so other imported sites in the same file keep pointing at their block

Websites created in the panel are not edited here; they are rendered from their
settings.

## Run status

| status | meaning |
|---|---|
| `completed` | nginx -T succeeded and every file parsed fully |
| `partial` | nginx loads fine but some files (usually unloaded ones) have syntax errors or were only partly understood |
| `failed` | nginx -T failed (nginx can't load its own config) or nginx wasn't found. The UI shows the stderr, never "done" |

Testing: `tests/Unit/Nginx/*` (parser, splitter, analyzer, capabilities, local) and
`tests/Feature/DiscoveryTest.php`, which replays responses recorded from the real sandbox agent
(`php artisan bn:record-agent`, fixture `tests/Fixtures/agent/sandbox.json`). The recording was
also checked live: discovery + import against the sandbox over the unix socket.
