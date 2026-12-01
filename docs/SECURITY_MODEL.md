# Security model

Better Nginx edits web server config as root. That's a big deal, so the design goal is:
**a full compromise of the Laravel app must not equal root.** It should only be able to do
what the agent's allowlist lets it do, on the paths the root-owned policy file lists.

## Trust boundaries

| Component | Runs as | Can reach |
|-----------|---------|-----------|
| Browser   | —       | panel HTTPS only |
| Panel (FrankenPHP + Laravel), worker, scheduler | `betternginx` (no shell, no sudo) | its own data dir, the agent socket |
| Agent     | `root`  | allowlisted binaries and policy paths |

The `betternginx` user is not in `sudoers`, has `/usr/sbin/nologin` as shell, and owns
only `/var/lib/better-nginx/panel` and `/var/log/better-nginx/panel`. It can write into
two root owned inboxes (`panel-export`, `updates/incoming`, both 2770) that the agent
only reads from with `O_NOFOLLOW`. Full permission table: INSTALLATION.md.

## Agent IPC

- Transport: HTTP/1.1 over a unix socket `/run/better-nginx/agent.sock`, mode `0660`,
  owner `root:betternginx`. Never TCP. Not reachable from the network at all.
- Peer check: the agent reads `SO_PEERCRED` and only accepts uids listed in
  `allowed_uids` (betternginx + root by default).
- Request auth: `X-BN-Timestamp` + `X-BN-Signature = hex(HMAC-SHA256(key, ts + "\n" + body))`.
  Key is 32 random bytes in `/etc/better-nginx/agent.key` (`0640 root:betternginx`).
  Timestamps older than 30s are rejected and each `request_id` is only accepted once
  (60s replay window).
  The socket permission is the real gate; the HMAC is defense in depth (e.g. if someone
  loosens the socket mode by mistake).
- Body limit 8 MiB, strict JSON decoding (unknown fields rejected).

## Operation allowlist

The agent exposes a fixed set of named operations (`nginx.test`, `config.deploy`,
`logs.read`, ...). There is no "run command" operation and no way to pass argv through.
Each operation builds its own argv internally, e.g. `nginx.test` always runs
`<detected nginx binary> -t -c <detected main conf>`; the caller can't choose flags.

Executables the agent may run (resolved to absolute paths at startup, never via a shell):

- the detected nginx binary (`-V`, `-t`, `-T`, `-s reload`, `-c`)
- detected `php-fpm*` binaries (`-v`, `-t`, `-tt`, `-m`, `-i`) and `php*` CLI binaries (`-v`, `-m`, `--ini`)
- `systemctl` (`show`, `list-unit-files`, `list-units`, `is-active`, `reload`, `restart`, `start`, `stop`)
  — only for units matching `service_patterns` (default `nginx`, `openresty`, `angie`,
  `php*-fpm`, `php-fpm*`, `php*-php-fpm`, `better-nginx-*`). `service.control` refuses nginx
  units (they go through `nginx.control`, which tests first) and every `better-nginx*` unit,
  so a compromised panel can't stop the agent; only an update stops and starts the panel
  units, from inside the agent. The panel also runs `php-fpm -t` before starting /
  reloading php-fpm.
- the bundled `frankenphp php-cli artisan` of the current release, as `betternginx` with
  the units' environment, only during an update (migrate, optimize)

No package manager is run. A PHP install workflow (spec 8.5) is **not built**: the agent has
no `apt-get` / `dnf` operation.

## Path policy

`/etc/better-nginx/agent.json` (root:root 0600) lists:

- `read_roots` – where `file.read` / `file.list` may look (nginx conf dir, php conf dirs)
- `write_roots` – where `config.deploy` may write (nginx conf dir, php-fpm pool dirs)
  A `config.deploy` with target `php-fpm` may only write / rename `*.conf` (or
  `*.conf.disabled`) files directly inside the pool dirs of the binary it tests, and only
  reload that binary's own unit; an nginx deploy may not touch pool dirs at all. `php.ini`
  and the rest of `/etc/php` stay read-only. The pool manager only creates `bn-*.conf` and
  refuses names that already exist on disk. Other pool files are only written after the
  user adopts them and edits them in the config editor.
- `log_roots` – where `logs.read` may read (default `/var/log/nginx` + dirs from `nginx -V`)

Every path goes through the same check: must be absolute, `filepath.Clean`ed, no NUL,
then the *parent directory* is resolved with `EvalSymlinks` and must still be under a
root. Targets that are symlinks pointing outside the roots are refused. `..` tricks die at
the Clean + resolve step.

Private keys get extra treatment:

- `file.read` refuses any file whose content contains a `PRIVATE KEY-----` PEM header.
- Keys are only ever written by `cert.import` / `acme.issue` into
  `/var/lib/better-nginx/certs/<name>/privkey.pem` (0600 root) and never returned.
- `cert.inspect` returns public metadata only (subject, SANs, issuer, validity, fingerprint).

## Config editor

The editor goes through the same deployment pipeline as everything else; there is no
"write this file" shortcut. A save is refused unless:

- the file is managed (discovered files must be adopted, external changes accepted or
  overwritten first),
- the panel doesn't generate it (website, upstream and `bn-*` pool files are edited through
  their forms, the hook and common files not at all),
- the sha256 the editor opened is still the one on record, so a second tab or an outside
  change is never overwritten silently.

Then the file is written, `nginx -t` (or that binary's `php-fpm -t` for pool files) runs,
and the old content goes back if the test or the reload fails. "Test" runs the same
pipeline with `test_only` and always restores. Files outside the Better Nginx folder get a
warning and a confirmation before they are written in place. Snippets can only be created
and deleted inside `<managed>/snippets/`.

## Website security settings

Per website settings (Security tab) become directives in the site's own file; zones,
`geo` and `map` blocks they need go into the common file in the http block. They are
deployed and rolled back like any other change.

- Path rules are a `map` on `$uri` (normalised by nginx) plus a server level
  `if (...) { return 403; }`, which runs before location matching. A regex location
  for PHP below a protected path can't bypass them the way a nested `location` could.
- The ACME challenge location gets `allow all; auth_basic off;` whenever the site
  restricts access, so renewals keep working. Path rules on `/.well-known/` are refused.
- Basic auth passwords are hashed with SHA-512 crypt (`$6$`, default 5000 rounds,
  because nginx hashes on every request) and written to `<managed>/auth/<slug>.htpasswd`.
  The API never returns hashes: the website endpoint gives names only, and the config
  viewer, diffs and history show `name:(hash hidden)`. Auth files can't be opened in the
  editor. Known limitation: the agent writes the file 0644 like every config file, so
  local users on the host can read the hashes.
- Values that end up inside quoted nginx strings (realm, CSP, Permissions-Policy) are
  refused if they contain line breaks, backslashes, `$` or the quote character used.
- Features are refused when `nginx -V` shows the module was compiled out.

## Logs and monitoring

- Log files are read by the agent only from `log_roots`, with the same path checks as
  every other file operation (clean absolute path, parent resolved, no symlink out of the
  roots). The panel sends a path and gets lines; it can't name a file outside the roots,
  and log contents are never stored in the panel DB. Downloads are audited.
- The stub_status page the panel can add listens on a loopback address only and also
  denies every client but `127.0.0.1` / `::1`. The agent only fetches stub_status from
  a loopback http URL set in the root-owned `agent.json`, never one sent by the panel.

## Updates

- Packages are signed with Ed25519. The `.sig` holds a statement
  `bnrel1 / version / arch / sha256` and its signature, so a valid package can't be renamed
  into another version or architecture, and any changed byte fails the sha256.
- The public key is root owned (`/etc/better-nginx/release.pub.pem`). The panel can put
  files into `updates/incoming` but never chooses the key; the agent copies the files into
  a root-only staging dir first and verifies that copy, so nothing can be swapped between
  the check and the unpacking.
- Unpacking takes plain files and folders under `better-nginx-<v>/` only: links, hard
  links, devices, absolute paths and `..` are refused, setuid / setgid / sticky bits and
  group / world write are dropped, files are created with `O_EXCL`, and there are caps on
  entry count and total size.
- The published `install.sh` carries the public key, so a first install doesn't trust a
  key from inside the package it checks. Installing from an unpacked folder skips the
  check and the report says so.
- Updates never touch nginx or PHP. The panel database is copied before migrations and
  restored if the new release doesn't come up.

## Production hardening (Phase 9 review)

Checked in the systemd container on Ubuntu 22.04 / 24.04 and Debian 12 / 13
(`scripts/installer-test.sh`):

- panel, worker and scheduler run as `betternginx`, the agent as root; the panel units
  have `ProtectSystem=strict`, no capabilities, `NoNewPrivileges`, `PrivateTmp`,
  `PrivateDevices`, a syscall filter and only their data / log dirs writable
- `betternginx` can't read `agent.json` or `backup.key` and can't write `/opt/better-nginx`
- the loopback listener (2089) binds `127.0.0.1` only
- `APP_DEBUG=false`, `APP_ENV=production` in the generated `panel.env`
- API calls from another origin don't get cookie auth (401)
- the agent refuses unknown operations and stopping `better-nginx-*` units
- a tampered package is refused before anything is unpacked

Sanctum treats only same-host requests as stateful (`Sanctum::currentRequestHost()`): the
SPA is served by the panel itself, so the page and the API always share a host, whether
it's opened by IP, hostname or panel domain.

Not done: a third party review, AppArmor / SELinux profiles, running the agent with a
reduced capability set (it needs to write config as root and talk to systemd).

## Audit

- Agent: one JSON line per request in `/var/log/better-nginx/agent-audit.log`
  (time, peer uid, op, sanitized params — content/key fields are replaced by their sha256
  and length — result, duration).
- Panel: `audit_logs` table for every sensitive action (login, failed login, deploy,
  rollback, reload, adopt, cert issue/import, backup/restore, settings change). Login
  failures store the IP and username but never the attempted password.

## Panel authentication

- Single admin account in v1, bcrypt (Laravel default `Hash`), min 10 chars.
- Sanctum SPA (stateful) auth: session cookie `HttpOnly`, `SameSite=Lax`, `Secure` when
  served over HTTPS (always in prod), CSRF via `XSRF-TOKEN` cookie + header.
- Rate limits: login 5/min per IP+username and 20/min per IP; API 120/min per session.
  After 10 failed attempts for a username the account is locked for 15 minutes
  (`users.locked_until`).
- Session lifetime configurable (default 120 min idle), session regenerated on login,
  invalidated on logout and on password change (other sessions are dropped too).

## Secrets at rest

- DNS provider API tokens: `encrypted` cast (APP_KEY), never returned by the API
  (the list shows name, driver and zone only). A token is checked with the provider
  through the agent before it's saved.
- Certificate private keys: written by the agent (`0600`, root) and only referenced by
  path. The panel receives a key once on import and passes it straight to the agent; it is
  not stored in the DB, not echoed in validation errors, and the agent audit log replaces
  any `private_key` / PEM key content with a fingerprint. On renewal the previous pair is
  kept as `.prev` so a refused reload can roll back.
- Backups are encrypted by the agent with AES-256-GCM using `/etc/better-nginx/backup.key`
  (root only). The panel can download the encrypted archive but can't read private keys
  inside it, and its API returns file paths and hashes from the manifest, never contents.
  The panel's own database snapshot is taken only from the export dir, only as a regular
  file with the SQLite header (no symlinks), so the panel user can't get a root-only file
  archived. Restore only takes nginx or PHP config, through the normal deployer, and a
  real restore needs the archive id typed in. See BACKUPS.md.
- `nginx -T` output can contain secrets (auth headers, upstream credentials). It's only
  transferred over the agent socket and stored in the SQLite DB which is `0640` and owned
  by `betternginx`. It's never logged.

## Things we explicitly don't claim

- No WAF. The security module writes real nginx directives (allow/deny, limit_req,
  auth_basic, headers). That's access control and hardening, not a web application firewall.
- No Nginx Plus license. Plus-only features (API, active health checks) only appear if the
  binary actually reports `nginx-plus`.
