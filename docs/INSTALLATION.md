# Installation

Supported: Ubuntu 22.04 / 24.04, Debian 12 / 13, on `amd64` or `arm64`, with systemd.
All four were installed, updated, rolled back and removed in a privileged systemd
container (`scripts/installer-test.sh`). Not yet on a real VM or cloud server.

The installer never installs, upgrades or replaces nginx or PHP (nginx only with
`--install-nginx`, and only when there is none), never touches existing websites, and
writes a report at the end.

## Quick start

Download the release package, its `.sig` and `install.sh` from wherever you publish
releases (the build script writes all three into `dist/`), then:

```bash
sudo bash install.sh --package better-nginx-1.0.0-linux-amd64.tar.gz
```

At the end it prints the panel address, the admin login and a password that is shown
only once:

```text
Better Nginx 1.0.0 is installed.

  Panel:     https://203.0.113.10:2087
  Login:     admin
  Password:  (20 random characters)
  Report:    /var/log/better-nginx/install-report-<time>.txt
```

The panel uses a self-signed certificate until you give it another one, so the browser
warns once. The report lists the certificate's SHA-256 fingerprint; compare it before
accepting.

## Where the package comes from

| How | Signature check |
|-----|-----------------|
| `--package FILE` (`FILE.sig` next to it) | against the key built into `install.sh`, or `--public-key` |
| `--url https://.../better-nginx-X-linux-ARCH.tar.gz` | downloads the file and its `.sig`, same check |
| `./installer/install.sh` from an unpacked release | **not checked** (the report says so) |

The `install.sh` published by `scripts/build-release.sh` has the release public key
inside it, so the package is never checked with a key that came out of the package.
The key is then installed as `/etc/better-nginx/release.pub.pem` and every later
update is checked against it.

## Options

```text
--port N                 direct HTTPS port (default 2087)
--bind ADDR              address for the direct port (default 0.0.0.0)
--domain NAME            also serve the panel on NAME through nginx
--no-direct-port         with --domain: the direct port only listens on 127.0.0.1
--cert FILE --key FILE   your certificate for the direct port
--open-firewall          allow the port in ufw / firewalld when one is active
--nginx-binary PATH      nginx somewhere unusual
--nginx-conf PATH        main nginx.conf when nginx -V doesn't point to it
--install-nginx          apt-get install nginx when there is no nginx at all
--admin-user NAME        login name (default admin)
--admin-password-file F  use the first line of F instead of a generated password
--reinstall              install over an existing installation (data and keys kept)
--yes                    don't ask
--any-os                 try on an unsupported distribution
```

Without `--open-firewall` an active firewall is left alone and the report says which
port to open.

## The 18 stages

| # | Stage | What happens |
|---|-------|--------------|
| 1 | Operating system | `/etc/os-release` and the CPU; unsupported systems stop here |
| 2 | Dependencies | `tar gzip openssl sha256sum base64 ss runuser getent useradd`; missing ones are installed with `apt-get --no-upgrade` after asking. OpenSSL 3 is required (Ed25519) |
| 3 | Permissions | root, systemd running, 800 MB free in `/opt` and `/var/lib`; detects an existing installation |
| 4 | Existing nginx | binary, version, config path, `nginx -t` (a failing config is reported, not fixed) |
| 5 | Existing PHP | every `php-fpm` binary and its version, read only |
| 6 | Existing SSL | Let's Encrypt lineages and `ssl_certificate` lines, read only |
| 7 | Existing services | nginx / php-fpm units and their state; ports 2087 / 2089 must be free |
| 8 | Capabilities | which optional nginx modules the build has |
| 9 | Runtime | signature check, unpack to `/opt/better-nginx/releases/<v>`, `betternginx` user, FrankenPHP must run |
| 10 | Laravel | `panel.env` (new `APP_KEY`, production, no debug), `runtime.env`, Caddyfile |
| 11 | Frontend | the built SPA must be in the release |
| 12 | SQLite | database created (or kept, with a copy), migrations, caches |
| 13 | Agent | agent key, backup key, release key, `agent.json` policy |
| 14 | Systemd | four units installed and enabled, `better-nginx` command |
| 15 | Permissions | ownership and modes below; refuses world writable program files |
| 16 | Network | panel certificate, units started, firewall note |
| 17 | Administrator | created unless one exists |
| 18 | Verification | units active, `/up` answers on the direct port, agent answers, first discovery (read only), panel domain |

If a stage fails the installer stops, writes the report with the stage it stopped at,
and prints the last lines of the log.

## Files and permissions

| Path | Owner | Mode | What |
|------|-------|------|------|
| `/opt/better-nginx/releases/<v>/` | root | 0755, no group/other write | program files |
| `/opt/better-nginx/current` | root | link | the running release |
| `/etc/better-nginx/agent.json` | root | 0600 | agent policy |
| `/etc/better-nginx/agent.key` | root:betternginx | 0640 | agent request signing key |
| `/etc/better-nginx/backup.key` | root | 0600 | backup encryption key |
| `/etc/better-nginx/panel.env` | root:betternginx | 0640 | Laravel `.env` (APP_KEY) |
| `/etc/better-nginx/runtime.env` | root | 0644 | paths and ports for the units |
| `/etc/better-nginx/release.pub.pem` | root | 0644 | release public key |
| `/etc/better-nginx/tls/panel.key` | root:betternginx | 0640 | panel certificate key |
| `/var/lib/better-nginx/` | root:betternginx | 0750 | data root |
| `/var/lib/better-nginx/panel/` | betternginx | 0750 | database, storage, caches |
| `/var/lib/better-nginx/panel-export/` | root:betternginx | 2770 | panel DB snapshots for backups |
| `/var/lib/better-nginx/updates/incoming/` | root:betternginx | 2770 | uploaded update packages |
| `/var/log/better-nginx/` | root:betternginx | 0750 | agent audit log, install reports |
| `/usr/local/sbin/better-nginx` | root | link | admin command |

The `betternginx` user has no shell and no sudo. It can't read the agent policy or the
backup key, and can't write the program files (all checked by the installer test).

## Panel access

**Direct port** (always): `https://<server>:2087`, served by FrankenPHP with its own
certificate, independent of nginx, so a broken nginx never locks you out.

**Panel domain** (`--domain panel.example.com`): the installer adds an ordinary proxy
website in the panel for that domain, pointing to `127.0.0.1:2089` (a loopback-only
listener). It goes through the normal deployment pipeline (`nginx -t`, reload, rollback
on failure). It starts on plain http; issue a certificate for it on the SSL page like
for any other website. Sign in over the direct port for that first step, or over an SSH
tunnel when you used `--no-direct-port`. Session cookies are `Secure`, so logging in
over plain http doesn't work.

## Existing servers

Nothing is changed in nginx or PHP during the install. Discovery runs once at the end
and only reads (`nginx -T`, `php-fpm -t`). Existing sites show up in the Discovery page
as read only until you adopt them. The installer test checks this with a checksum of
`/etc/nginx`, `/etc/php` and `/var/www` before and after.

## Reinstalling

* **Program present**: refused unless `--reinstall`. With it, the program files are
  replaced, the database is copied first (`database.sqlite.before-reinstall-<time>`),
  keys, `panel.env` and the admin account are kept.
* **Only data left** (after `better-nginx uninstall` without `--purge`): the data, keys
  and admin are picked up again automatically. `APP_KEY` must stay the same, it decrypts
  the stored DNS provider tokens.

## Uninstalling

```bash
sudo better-nginx uninstall                         # program only
sudo better-nginx uninstall --remove-nginx-config   # also the panel's nginx files
sudo better-nginx uninstall --purge                 # also data, keys, logs, user
```

* Default: services, `/opt/better-nginx` and the command are removed. Websites keep
  running because the nginx and PHP-FPM files the panel wrote stay where they are. Data
  and keys stay for a later install.
* `--remove-nginx-config`: the managed folder (`/etc/nginx/better-nginx`) and the include
  hook are saved to `/root/better-nginx-nginx-config-<time>.tar.gz`, removed, and
  `nginx -t` runs. If it fails (something else includes those files) they're put back and
  nothing is removed. Websites created in the panel stop being served.
* `--purge`: refused while nginx still points at certificates or the ACME folder under
  `/var/lib/better-nginx` (deleting them would break nginx on its next reload). Combine
  with `--remove-nginx-config`, or move those sites to other certificates first.

* Firewall: if the installer opened the panel port (`--open-firewall`), that rule is
  closed again, whatever the options. It's recorded in `/etc/better-nginx/firewall` at
  install time, so rules you added yourself are never touched.

A report goes to `/root/better-nginx-uninstall-<time>.txt`.

When the installation is too broken for the `better-nginx` command (say `/opt/better-nginx`
was deleted by hand), use the standalone copy from the release page. It takes the same
options and doesn't need anything from the installed program:

```bash
curl -fsSLO https://github.com/SAMIRKL/better-nginx/releases/latest/download/uninstall.sh
sudo bash uninstall.sh                # or --remove-nginx-config / --purge
```

Run on a server where nothing is left, it says so and exits.

## Building a release

```bash
export BN_SIGNING_KEY=/secure/place/release.key   # Ed25519 private key (PEM)
scripts/build-release.sh 1.0.0 amd64
scripts/build-release.sh 1.0.0 arm64
```

Needs Go, Node, Composer and OpenSSL 3. FrankenPHP is downloaded once per arch and
checked against the sha256 pinned in `scripts/fetch-frankenphp.sh`. Output in `dist/`:
the package, its `.sig`, `install.sh` with the public key built in, and `latest.json`
(the update feed). Changelog text comes from the `## <version>` section of
`CHANGELOG.md` when that file exists.

`BN_SIGNING_KEY` must be the private half of `packaging/release.pub.pem`, otherwise the
build stops. Without `BN_SIGNING_KEY` a development key is created in `.cache/keys/` (git ignored).
Packages signed with it only install where its public half is trusted, i.e. with the
`install.sh` from the same build. See ADMINISTRATION.md for making the real key.

## Testing the installer

```bash
scripts/installer-test.sh ubuntu:24.04   # or ubuntu:22.04, debian:12, debian:13
```

Runs everything in a throwaway privileged container with systemd, never on the host. It
sets up an existing nginx + php-fpm site, then: install, refused second install,
refused tampered update, update and rollback from the command line, update (with a
backup first) and rollback through the panel API, uninstall, reinstall over the kept
data with a panel domain, purge. Version 1.0.1 of the test build carries one extra
migration, to see the update run it and the rollback take it back out.
