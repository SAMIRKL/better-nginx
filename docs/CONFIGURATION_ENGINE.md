# Configuration engine

How config gets from "admin clicked Save" to "nginx is running it" without ever leaving the
server broken.

## Building config

- Templates live in `templates/` (repo root). Each is the *body* of a server block — the
  part that differs per app type — with a meta header:
  ```
  # template: laravel@1
  # type: php
  # label: Laravel
  # description: ...
  # fields: root, php        <- what the form must ask for (root / php / proxy)
  # websocket: on            <- optional, template always upgrades connections
  ```
  `TemplateRepository::sync()` loads them into `site_templates` (name + version).
- `TemplateRenderer` syntax: `{{ var }}` (must be a single safe nginx token: no whitespace,
  `;` `{` `}` quotes `#` `$` or backslash), `{{{ raw }}}` (custom directives, checked by our
  parser and nginx -t instead), `{{#if x}}…{{else}}…{{/if}}`, `{{#each list}}…{{ this }}…{{/each}}`.
  Block tags alone on a line leave no blank line behind.
- `WebsiteConfigBuilder` wraps the body with what every site shares: `listen` (IPv6 optional,
  http2 as `http2 on;` on nginx ≥ 1.25.1, otherwise the `listen … http2` flag), `server_name`,
  TLS (cert + key paths from the certificate record, never key contents), logs
  (`/var/log/nginx/<slug>.{access,error}.log`), `client_max_body_size`, custom directives, and
  the ACME location (`^~ /.well-known/acme-challenge/` → agent's acme webroot). With a
  certificate and "redirect to HTTPS", port 80 only answers ACME and redirects.
- Custom websites are the admin's whole server block; we add only the banner.
- Banner (no timestamp, so rebuilding an unchanged site gives an identical file and an empty diff):
  ```
  # Managed by Better Nginx. Changes made here are detected as outside edits.
  # website: 12 (blog-example-com) template: laravel@1
  ```
- Shared http-level bits (`map $http_upgrade $connection_upgrade_bn`) live in
  `<managed>/sites/00-better-nginx-common.conf`, written with the first site. It sits in
  `sites/` because that glob is the one every integration mode includes.
- A website remembers `template` + `template_version`. Re-generating an old site with a newer
  template version (with diff first) is not built yet — no template has a v2 so far.

### Website lifecycle

`WebsiteManager` turns website actions into deployments (`trigger = website`, subject = the
website, `diagnostics.meta.intent` = create/update/enable/disable/delete/clone).

- create: record is saved as `pending`, the file deployed; success → `enabled`, failure →
  `error` (with `settings.last_error`) so the admin sees what happened. Refused before writing
  (our parser, path rules) → the record is removed and the API answers 422.
- update: the previous attributes and domains are kept in the deployment meta; if nginx -t or
  the reload fails the agent restores the old file and the record is put back too, so the panel
  never describes config that isn't live.
- enable/disable: rename `x.conf` ⇄ `x.conf.disabled`.
- delete: removes the managed file. The document root is never touched. Imported (not managed)
  websites only lose the panel record; a website whose first deploy never reached the disk is
  removed without a deployment.
- Domain conflicts block create/update/clone: a domain on another enabled/pending website, or
  in a server block nginx actually loads (from the last discovery). Server blocks in files nginx
  doesn't load are only a warning.

## The pipeline

`DeploymentService::deploy(ChangeSet $changes, ...)` — used by websites, pools, editor,
rollback, adoption, security rules. Nothing writes config any other way.

| # | stage | where | what happens |
|---|-------|-------|--------------|
| 1 | Prepare  | panel | build the ChangeSet: list of `{path, action, content, expected_sha256}`; create `deployment_history` row (`pending`) |
| 2 | Validate | panel | parse every new file with our parser; reject on syntax error; check paths are inside the managed area (or adopted); compute diff |
| 3 | Backup   | panel+agent | read current content of each target (agent `file.read`/`file.stat`), store a `config_snapshots` row with *before* contents |
| 4 | Stage    | agent | take `flock` on `/run/better-nginx/deploy.lock`; compare current sha256 to `expected_sha256` → `conflict` if someone changed the file meanwhile |
| 5 | Deploy   | agent | write each file to `path.bn-tmp-<rand>`, `fsync`, `rename` over the target (atomic on the same fs), keep the old bytes in memory |
| 6 | Test     | agent | `nginx -t -c <main conf>` with the detected binary |
| 7 | Apply    | agent | reload: `systemctl reload <unit>` when systemd manages nginx, else `nginx -s reload` |
| 8 | Verify   | agent | unit still `active` (or master pid alive) and the reload didn't log an `[emerg]` |
| 9 | Audit    | panel | update `deployment_history`, `config_operations`, `configuration_files.sha256`, `audit_logs`, notification on failure |

Failure handling (agent does it inside the same lock, so nobody sees a half state):

- test fails → restore old bytes (or remove newly created files), run `nginx -t` again to
  confirm the restored tree is good, return `failed_test` with the stderr
- reload/verify fails → restore, test, reload again, return `failed_reload` + diagnostics
  + whether the restore succeeded
- if even the restore test fails (tree was already broken before us) we say so explicitly
  (`restore_status: "restored_but_invalid"`) — that's never reported as success

Dry run: `test_only: true` runs stages 4–6 and then always restores. That's what
`POST /api/v1/config/test` and the "Validate" button in the editor use.

## Snapshots and rollback

- Every deployment stores before/after content per file (`config_snapshots` +
  `config_snapshot_files`). Unchanged sites aren't copied — we never snapshot the whole tree.
- Rollback = new deployment whose ChangeSet is "put these files back to snapshot N's
  *before* content", with `expected_sha256` = the hashes after snapshot N. If someone
  changed those files since, rollback reports a conflict instead of clobbering.

## External change detection

`config:detect-drift` runs every 5 minutes (and before every deploy): for every managed or
adopted file, agent `file.stat` returns sha256 + mtime. A mismatch flips the file to
`external`, raises a notification, and blocks deploys touching that file until the admin
either *accepts* the disk version (re-adopt, snapshot first) or *overwrites* it
(explicit confirm, also snapshot first).

## Concurrency

- Agent-level `flock` serializes deploys across workers/requests.
- `expected_sha256` per file catches edits made by humans/other tools between "load in
  editor" and "save".
- Panel-side `Cache::lock('deploy')` keeps two queued deploy jobs from interleaving their
  DB bookkeeping.

## Implementation notes

- Panel side: `app/Services/Config/` — `ChangeSet`, `DeploymentService` (prepare = stages 1–3,
  execute = 4–9 via `DeployConfigJob`), `ManagedLayout` (integration point), `DriftDetector`,
  `ConfigAdopter`, `LineDiff`. Status values: `succeeded`, `tested`, `failed_validation`,
  `failed_test`, `failed_reload`, `failed_write`, `conflict`, `failed` (agent refused / down,
  nothing written).
- For managed and external files `configuration_files.sha256` + `content` are *our* version
  (last deployed / adopted). Discovery and drift only update `disk_sha256`, so an outside edit
  never silently becomes the managed version.
- Overwriting an external file is a change flagged `overwrite`; the file stays `external` until
  that deployment succeeds, and the outside version is kept as the snapshot's *before*.
- Writes to a symlink (e.g. an adopted `sites-enabled/x`) update the link's destination; the
  link stays a link. The destination must be inside the write roots too.
- The hook is only added when no loaded file already includes the managed dir (otherwise nginx
  would load every site twice).

Tests: `tests/Unit/Config/LineDiffTest.php`, `tests/Unit/Config/TemplateRendererTest.php`,
`tests/Feature/WebsiteTest.php`, `tests/Feature/ConfigEngineTest.php` (fake disk with
the agent's precondition rules), `agent/internal/files/deploy_test.go`, and a live run against
the sandbox (adopt → outside edit → drift → diff → overwrite → rollback → conflicting rollback;
one site per template created and curled; website create → edit → broken edit rolled back →
disable → enable → clone → delete over the HTTP API).
