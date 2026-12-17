#!/bin/bash
# sysmgr installer / upgrader for Ubuntu (22.04+). Idempotent — safe to re-run.
#   sudo ./install.sh            install/upgrade
#   sudo ./install.sh --no-apt   skip package installation
set -euo pipefail
cd "$(dirname "$0")"

WEB_ROOT=/var/www/html/sysmgr      # public (index.php, report.php, assets)
PRIV_ROOT=/var/www/sysmgr          # private (config.php, data/, src/)
WEB_USER=www-data

[[ $EUID -eq 0 ]] || { echo "run as root"; exit 1; }

if [[ "${1:-}" != "--no-apt" ]]; then
  echo "== packages"
  apt-get install -y --no-install-recommends \
    apache2 php libapache2-mod-php php-xml \
    zfsutils-linux zfs-auto-snapshot samba smartmontools netplan.io cron sudo python3
fi

echo "== root helper + sudoers"
install -o root -g root -m 0755 bin/sysmgr-helper /usr/local/sbin/sysmgr-helper
# Check the rules BEFORE they go live: a file with a syntax error in /etc/sudoers.d can break sudo.
sudoers_tmp="$(mktemp)"
install -o root -g root -m 0440 etc/sudoers.d/sysmgr "$sudoers_tmp"
if ! visudo -cf "$sudoers_tmp"; then
  rm -f "$sudoers_tmp"
  echo "ERROR: this system's sudo rejected etc/sudoers.d/sysmgr (see above). /etc/sudoers.d/sysmgr was left as it was." >&2
  exit 1
fi
install -o root -g root -m 0440 "$sudoers_tmp" /etc/sudoers.d/sysmgr
rm -f "$sudoers_tmp"
# the old blanket rule, if present, is no longer needed
if grep -qs "^www-data ALL=(ALL) NOPASSWD: ALL" /etc/sudoers; then
  echo "   NOTE: /etc/sudoers still contains 'www-data ALL=(ALL) NOPASSWD: ALL' — remove it with visudo."
fi

echo "== command relay"
# Runs the panel's commands outside Apache's systemd sandbox (needed on Ubuntu 26.04+, harmless before).
install -D -o root -g root -m 0755 bin/sysmgr-relay /usr/local/lib/sysmgr/sysmgr-relay
sed "s/@WEB_USER@/$WEB_USER/g" etc/systemd/sysmgrd.service > /etc/systemd/system/sysmgrd.service
chmod 0644 /etc/systemd/system/sysmgrd.service
systemctl daemon-reload
systemctl enable --quiet sysmgrd.service
systemctl restart sysmgrd.service

[[ -f /etc/sysmgr.conf ]] || printf '# sysmgr helper settings\nCOMPOSE_ROOT=/opt/stacks\nMOUNT_ROOT=/mnt\n' > /etc/sysmgr.conf
mkdir -p "$(. /etc/sysmgr.conf; echo "$COMPOSE_ROOT")"

echo "== files"
mkdir -p "$WEB_ROOT" "$PRIV_ROOT/data"
cp -r public/. "$WEB_ROOT/"
cp -r private/src "$PRIV_ROOT/"
if [[ ! -f "$PRIV_ROOT/config.php" ]]; then
  cp private/config.example.php "$PRIV_ROOT/config.php"
  # unique report token for cron access
  sed -i "s/CHANGE-ME-REPORT-TOKEN/$(head -c 24 /dev/urandom | base64 | tr -dc A-Za-z0-9 | head -c 32)/" "$PRIV_ROOT/config.php"
  echo "   created $PRIV_ROOT/config.php — set a password on the Setup page before enabling login"
fi
chown -R root:"$WEB_USER" "$WEB_ROOT" "$PRIV_ROOT"
chmod -R u=rwX,g=rX,o= "$PRIV_ROOT"
chown "$WEB_USER":"$WEB_USER" "$PRIV_ROOT/config.php" "$PRIV_ROOT/data"
chmod 0640 "$PRIV_ROOT/config.php"
chmod 0750 "$PRIV_ROOT/data"

echo "== samba include"
if ! grep -qE '^\s*include\s*=\s*/etc/samba/shares.conf' /etc/samba/smb.conf; then
  printf '\n# sysmgr-managed shares\ninclude = /etc/samba/shares.conf\n' >> /etc/samba/smb.conf
fi
[[ -f /etc/samba/shares.conf ]] || install -o root -g root -m 0644 /dev/null /etc/samba/shares.conf

echo "== groups"
getent group zfs >/dev/null || groupadd zfs

echo "== legacy config migration"
if [[ -f /var/www/html/shareconfig.conf || -f /var/www/html/cronconfig.conf || -f /var/www/html/nicconfig.conf || -f /var/www/html/zfsconfig.conf ]]; then
  php bin/migrate-legacy.php /var/www/html "$PRIV_ROOT/data"
  chown "$WEB_USER":"$WEB_USER" "$PRIV_ROOT"/data/*.json 2>/dev/null || true
fi

systemctl reload apache2

echo "== self-test (as $WEB_USER)"
sleep 1
if ! runuser -u "$WEB_USER" -- /usr/bin/python3 /usr/local/lib/sysmgr/sysmgr-relay --selftest; then
  echo "   WARNING: the self-test failed (see the line above). Check: systemctl status sysmgrd" >&2
fi
echo
echo "Done. Open http://$(hostname -I | awk '{print $1}')/sysmgr/ and check the Setup page."
