# Administration

Day to day work happens in the panel. This page covers the server side: the
`better-nginx` command, updates, keys and what to look at when something is off.

## The `better-nginx` command

```text
better-nginx status                   versions, services, ports, last update
better-nginx update FILE.tar.gz       install a signed release (FILE.tar.gz.sig next to it)
             [--allow-downgrade] [--yes]
better-nginx rollback [--yes]         back to the release before the last update
better-nginx history                  past updates and rollbacks
better-nginx reset-password [USER]    new password for the administrator
better-nginx restart                  restart panel, worker and scheduler
better-nginx logs [UNIT]              follow the journal of the Better Nginx units
better-nginx uninstall [options]      see INSTALLATION.md
```

Everything except `status` and `logs` needs root.

## Services

| Unit | Runs as | Does |
|------|---------|------|
| `better-nginx-agent` | root | the only privileged part; unix socket, fixed operations |
| `better-nginx-panel` | betternginx | FrankenPHP: `:2087` (TLS) and `127.0.0.1:2089` |
| `better-nginx-worker` | betternginx | queue: discovery, deployments, certificates, backups |
| `better-nginx-scheduler` | betternginx | metrics every minute, renewals, scheduled backups |

All four are hardened with systemd sandboxing. The three panel units see the file
system read only except `/var/lib/better-nginx`, `/var/log/better-nginx` and
`/run/better-nginx`, have no capabilities and can't gain privileges. The agent keeps a
writable file system (it writes nginx and PHP-FPM config) but no new privileges,
private `/tmp`, no kernel tunables or modules.

The panel refuses to stop its own units, and so does the agent: `service.control`
rejects every `better-nginx*` unit. Use `systemctl` on the server for those.

## Updates

### How an update runs

1. The package and its `.sig` land in `/var/lib/better-nginx/updates/incoming/`
   (upload in the panel, download from the feed, or `better-nginx update`).
2. The agent copies both into a root-only staging folder (no symlinks followed) and
   checks the Ed25519 signature against `/etc/better-nginx/release.pub.pem`. The signature
   covers the version, the architecture and the sha256 of the whole file, so a package
   can't be renamed into another version or changed afterwards.
3. Panel only: a backup of the nginx and PHP config, certificates and the panel database
   (on by default; the update stops if it fails).
4. Unpacked into `/opt/better-nginx/releases/<v>` (only plain files and folders under the
   package's top folder; links, devices and `..` are refused, setuid bits dropped).
5. Panel, worker and scheduler stop. Websites keep running: nginx and PHP-FPM are not
   touched, restarted or updated.
6. The panel database is copied to `updates/snapshots/`.
7. `current` switches to the new release (one rename), the Laravel caches are reset,
   migrations run as `betternginx`.
8. The units start; the update waits up to 90 s for `/up` and all three units active.
9. Success: the package leaves the inbox, old releases are pruned (the running one, the
   previous one and one older stay), and the agent restarts itself on the new binary (a few seconds; new
   updates and rollbacks are refused until then).

If any step after the stop fails, `current` goes back, the database copy is restored, and
the old units start again. The history records whether that worked
(`rolled_back: true`). If even that fails, both releases and both databases are still on
disk; see Troubleshooting.

### Rollback

`better-nginx rollback` or the panel's Updates page (type `rollback` to confirm) brings
back the release before the last update **and the panel database from before that
update**. Changes made in the panel since then are lost; the database as it was just
before the rollback is kept in `updates/snapshots/<time>-<v>-to-rollback/`. Nginx and
PHP-FPM files the panel deployed in the meantime are not rolled back (use the
deployment history or a backup for those).

Only the last update can be rolled back, and only while it's still the running release.

### Update feed

By default the panel reads `latest.json` of the newest GitHub release
(`https://github.com/SAMIRKL/better-nginx/releases/latest/download/latest.json`). The
Updates page checks it when it opens, and once a day the panel leaves a notification
when a newer version is out (once per version). Nothing is installed without you.

`BN_UPDATE_FEED_URL` in `/etc/better-nginx/panel.env` changes that, followed by
`better-nginx restart`:

- empty: the official releases (default)
- `off`: no checks at all; packages are uploaded by hand or installed with
  `better-nginx update <file>`
- `https://<your host>/better-nginx/latest.json`: your own feed, `dist/latest.json` from
  the build with the package and `.sig` next to it

The panel trusts nothing in the feed: the download is checked against the feed's sha256,
and then by the agent against the release key like any upload. There is no automatic
update.

## Keys

| File | Used for | If lost |
|------|----------|---------|
| `/etc/better-nginx/agent.key` | panel to agent request signatures | `better-nginx-agent keygen -force -group betternginx`, restart all four units |
| `/etc/better-nginx/backup.key` | backup encryption (AES-256-GCM) | **existing backups can't be decrypted**; keep a copy off the server |
| `/etc/better-nginx/panel.env` `APP_KEY` | sessions, stored DNS provider tokens | DNS tokens must be entered again |
| `/etc/better-nginx/release.pub.pem` | checking updates | copy the public key from your release build again |
| `/etc/better-nginx/tls/panel.*` | the direct port's certificate | delete both and re-run the installer with `--reinstall` |

### The release signing key

The installer and the agent only accept packages signed by the private half of
`release.pub.pem`. Make it once, on a machine that is not a web server, and keep it
offline:

```bash
openssl genpkey -algorithm ed25519 -out release.key
chmod 600 release.key
openssl pkey -in release.key -pubout -out release.pub.pem
```

The public half is committed as `packaging/release.pub.pem`. Build with
`BN_SIGNING_KEY=/path/to/release.key scripts/build-release.sh <version>`; the build
refuses a key that doesn't match the committed public key. The public key goes into
every package and into the published `install.sh`.

To change the key on servers that are already installed, copy the new public key to
`/etc/better-nginx/release.pub.pem` (root, 0644) on each of them. A package with a
different key than the installed one is refused by updates, and `install.sh --reinstall`
keeps the installed key and warns.

## Troubleshooting

**Panel doesn't answer.** `better-nginx status`, then `journalctl -u better-nginx-panel -n 50`.
Port in use or the certificate unreadable show up there. Laravel's own log is
`/var/lib/better-nginx/panel/storage/logs/`.

**"Agent is not reachable".** `systemctl status better-nginx-agent`. The agent refuses to
start when `agent.json` isn't owned by root or is group/world writable; the journal says
which. The socket is `/run/better-nginx/agent.sock` (0660 root:betternginx).

**An update failed and didn't roll back.** Look at `better-nginx history`: the steps say
how far it got. To go back by hand:

```bash
systemctl stop better-nginx-worker better-nginx-scheduler better-nginx-panel
ls /opt/better-nginx/releases                     # pick the old one
ln -sfn releases/<old> /opt/better-nginx/current.new && mv -T /opt/better-nginx/current.new /opt/better-nginx/current
ls /var/lib/better-nginx/updates/snapshots        # <time>-<old>-to-<new>
cp /var/lib/better-nginx/updates/snapshots/<that>/database.sqlite* /var/lib/better-nginx/panel/
chown betternginx: /var/lib/better-nginx/panel/database.sqlite*
rm -f /var/lib/better-nginx/panel/cache/*.php
systemctl restart better-nginx-agent better-nginx-panel better-nginx-worker better-nginx-scheduler
```

**An update says "interrupted".** The agent stopped while it ran (reboot, kill). The state
is kept; check `better-nginx status` and use the steps above if the panel doesn't come up.

**Forgot the password.** `sudo better-nginx reset-password admin`. It also clears the
lockout after too many failed logins.

**Install report and logs.** `/var/log/better-nginx/install-report-*.txt` and
`install-log-*.txt` (root only). The agent's audit log is
`/var/log/better-nginx/agent-audit.log`, one JSON line per request.
