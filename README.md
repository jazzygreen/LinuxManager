# sysmgr — NAS admin panel (rewrite)

Plain PHP 8.1+, no dependencies. Same features as the old `systemadmin` panel (info, ZFS, ZFS tuning,
disks/SMART, mounts, Samba, users, cron, netplan, power, setup, report) with the plumbing redone, plus
**Updates** (apt with live output, run as its own systemd job), **Docker** (containers, images, pull,
per-container CPU/memory limits), **Compose stacks** (folders under `COMPOSE_ROOT` from `/etc/sysmgr.conf`,
default `/opt/stacks`; edit, adopt existing, up/down/pull) and **Processes** (your own background
commands as `sysmgr-<name>.service` systemd units, with arguments, environment and live logs).
Overview also shows per-core usage, clock and temperature.

## What changed

| Old | New |
|---|---|
| `www-data ALL=(ALL) NOPASSWD: ALL` | `/etc/sudoers.d/sysmgr` — explicit command allowlist |
| `exec("sudo cp /dev/null …")`, chown dance, (re)create/touch/own buttons | `sysmgr-helper` — a 60-line root script that writes the four managed files atomically with the right owner/mode. The UI picks a *key*, never a path |
| `exec("sudo useradd $username …")` string interpolation | `Shell::run([...argv])` — no shell, argv arrays, structured result (`ok/code/out/err`), every input validated first |
| `preg_split('/ +/')` on `smartctl`, `lsblk`, `ifconfig`, `zpool` output | `smartctl -j`, `lsblk -J`, `ip -j`, `zpool list -Hp`, `/proc/*` — no column counting |
| colon-separated `*.conf` files in the web root | JSON in `/var/www/sysmgr/data/` (private); `bin/migrate-legacy.php` converts the old ones |
| plaintext `admin/admin` in `setupconfig.php`, login block pasted into every page | bcrypt hash in `config.php` (outside web root), one `auth_required()`, CSRF tokens, POST→redirect |
| frameset + popups, inline styles | one layout, nav bar, light/dark CSS, no frameworks |
| `net-tools`, `sysstat`, perl SSL libs | not needed (`ip`, `/proc/stat`) |
| sed'ing `php.ini` for timezone | PHP follows `/etc/timezone` at runtime |
| `/lib/modules-load.d/zfs.conf` for `options zfs …` | `/etc/modprobe.d/zfs.conf` (the place modprobe actually reads options from) |
| mount/unmount buttons that did nothing | implemented (restricted to `/mnt/…`) |

Also new: `testparm` check before `smbd` reload, `netplan generate` on save with `apply` as a separate
deliberate step, importable-pool detection, ARC hit rate, Samba sessions, disk power-on hours, confirm
dialogs on destructive actions, auto-refresh while a scrub runs.

## Layout

```
public/            → /var/www/html/sysmgr/   (index.php, report.php, assets/)
private/
  config.example.php → /var/www/sysmgr/config.php
  src/             → /var/www/sysmgr/src/    (bootstrap, modules, pages/)
  data/            → /var/www/sysmgr/data/   (shares.json, cron.json, nics.json, zfs-params.json)
bin/sysmgr-helper  → /usr/local/sbin/sysmgr-helper
bin/sysmgr-relay   → /usr/local/lib/sysmgr/sysmgr-relay   (run by sysmgrd.service)
etc/sudoers.d/sysmgr → /etc/sudoers.d/sysmgr
etc/systemd/sysmgrd.service → /etc/systemd/system/sysmgrd.service
```

## How a command gets run

```
PHP (Shell::run) ──unix socket /run/sysmgr/relay.sock──▶ sysmgrd (as www-data) ──▶ sudo -n … ──▶ root
```

From Ubuntu 26.04, systemd sandboxes Apache: `/etc/sudoers` is hidden from it (sudo refuses everything),
most of `/proc` is hidden, `/dev` has no disks, and anything it mounts is invisible to the rest of the system.
So PHP does not run commands itself; it hands them to `sysmgrd`, a small Python service running as `www-data`
with no sandbox. The relay is not a privilege boundary: it only runs `sudo -n <command>` (so
`/etc/sudoers.d/sysmgr` is still the single list of what may run as root), a few read-only tools, and reads a
fixed set of `/proc` files. If the socket is absent PHP falls back to running commands directly.
Check it with `systemctl status sysmgrd`; the Setup page shows whether the web server can reach it.

## Install / upgrade

```
sudo ./install.sh          # packages + files + sudoers + smb.conf include + legacy migration
sudo ./install.sh --no-apt # same, skipping apt
```

Then open `http://<nas>/sysmgr/`, go to **Setup**, check everything is green, set a password and tick
*Require login*. Remove the old `www-data ALL=(ALL) NOPASSWD: ALL` line from `/etc/sudoers` with `visudo`.

The old panel files in `/var/www/html/*.php` can be deleted once the migrated shares/cron/nic/zfs rows
look right (the migration never overwrites an existing JSON file).

## Cron report by mail

```
15 14 1,14 * * root curl -s 'http://localhost/sysmgr/report.php?token=<report_token>' \
  | sendemail -f nas@example.com -t you@example.com -u "NAS report" -o message-content-type=html -s smtp:25
```
`report_token` is in `config.php` (install.sh generates one).

## Adding a command

1. Call it through `Shell::run([...])` / `Shell::sudo([...])` with validated arguments.
2. If it needs root, add the exact form to `etc/sudoers.d/sysmgr` and re-run `install.sh`. The only wildcard
   allowed in arguments is a lone `*` as the last argument: sudo-rs (the default sudo from Ubuntu 25.10)
   rejects patterns such as `/dev/*`. If an argument needs checking, add a helper subcommand that validates it
   (see `smart`, `mount`, `unit` in `bin/sysmgr-helper`).
3. If it writes a root-owned file, add a key to `TARGET`/`MODE` in `bin/sysmgr-helper` instead.
4. Long-running jobs (apt, docker pull, compose) use `Shell::spawn()` → a log in `data/`, polled by `pre[data-poll]` in `app.js`.
