#!/bin/bash
# Installs or updates AutoInstall SSL for ISPmanager. Run as root from the unpacked package:  bash scripts/install.sh
# The plugin's own data (/usr/local/autoinstallssl/data) and the customers' certificates and lists are kept.
# Folders are named in full wherever something is removed, never through a variable.
set -euo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
SRC=$(cd "$(dirname "$0")/.." && pwd)
DIR=/usr/local/autoinstallssl
MGR=/usr/local/mgr5
fail() { echo "AutoInstall SSL was not installed: $1" >&2; exit 1; }

[ "$(id -u)" = 0 ] || fail "please run this as root."
[ -x "$MGR/sbin/mgrctl" ] && [ -e "$MGR/etc/ispmgr.conf" ] || fail "ISPmanager 6 was not found on this server."
[ -f "$SRC/core/src/Autoload.php" ] && [ -f "$SRC/VERSION" ] || fail "the package is not complete."
[ "$SRC" != "$DIR" ] || fail "please run it from the unpacked package, not from $DIR."
for tool in runuser setsid timeout; do command -v $tool >/dev/null || fail "$tool is missing (package util-linux / coreutils)."; done

# a PHP 8.1 or later with what the plugin needs: the system's, or one of ISPmanager's own (/opt/phpNN)
PHP=""
for bin in /usr/bin/php8.4 /usr/bin/php8.3 /usr/bin/php8.2 /usr/bin/php8.1 /usr/bin/php /opt/php84/bin/php /opt/php83/bin/php /opt/php82/bin/php /opt/php81/bin/php; do
  [ -x "$bin" ] || continue
  if "$bin" -d auto_prepend_file= -r 'exit(PHP_VERSION_ID >= 80100 && !array_diff(["curl","openssl","mbstring","json","posix"], array_map("strtolower", get_loaded_extensions())) && function_exists("proc_open") ? 0 : 1);' >/dev/null 2>&1; then
    PHP=$(readlink -f "$bin"); break
  fi
done
[ -n "$PHP" ] || fail "no PHP 8.1 or later with curl, openssl, mbstring and posix was found. Install PHP 8.4 in ISPmanager (Software configuration), then run this again."

# the new code goes in as a whole; data/ stays
install -d -m 0755 -o root -g root "$DIR"
rm -rf /usr/local/autoinstallssl/.new
install -d -m 0755 "$DIR/.new"
cp -r "$SRC/bin" "$SRC/core" "$SRC/panel" "$SRC/scripts" "$SRC/VERSION" "$DIR/.new/"
chown -R root:root "$DIR/.new"
find "$DIR/.new" -type d -exec chmod 0755 {} +
find "$DIR/.new" -type f -exec chmod 0644 {} +
rm -rf /usr/local/autoinstallssl/bin /usr/local/autoinstallssl/core /usr/local/autoinstallssl/panel /usr/local/autoinstallssl/scripts /usr/local/autoinstallssl/VERSION
for part in bin core panel scripts VERSION; do mv "$DIR/.new/$part" "$DIR/$part"; done
rmdir /usr/local/autoinstallssl/.new

install -d -m 0755 -o root -g root "$DIR/data"
install -d -m 0700 -o root -g root "$DIR/data/relay"
[ -f "$DIR/data/config.json" ] || printf '{"environment":"production"}\n' > "$DIR/data/config.json"
chmod 0644 "$DIR/data/config.json"

# where the panel listens (each page the panel opens notes it again)
if [ ! -s "$DIR/data/panel-address" ]; then
  ADDR=$(ss -ltnH 2>/dev/null | awk '$4 ~ /:1500$/ {print $4; exit}')
  case "$ADDR" in ''|0.0.0.0:*|\*:*|\[::\]:*) ADDR="$(hostname -I | awk '{print $1}'):1500" ;; esac
  echo "$ADDR" > "$DIR/data/panel-address"
fi

INI='-d auto_prepend_file= -d auto_append_file= -d open_basedir= -d display_errors=0 -d log_errors=1 -d error_log='
for pair in addon:open.php cgi:gate.php; do
  target="$MGR/${pair%%:*}/autoinstallssl"
  install -d -m 0755 "$MGR/${pair%%:*}"
  printf '#!/bin/sh\n# AutoInstall SSL for ISPmanager\nexec %s %s %s/bin/%s\n' "$PHP" "$INI" "$DIR" "${pair##*:}" > "$target.new"
  chown root:root "$target.new"; chmod 0700 "$target.new"; mv -f "$target.new" "$target"
done

sed "s|@PHP@|$PHP $INI|" "$DIR/scripts/event.sh" > "$MGR/addon/autoinstallssl_event.new"
chown root:root "$MGR/addon/autoinstallssl_event.new"; chmod 0700 "$MGR/addon/autoinstallssl_event.new"; mv -f "$MGR/addon/autoinstallssl_event.new" "$MGR/addon/autoinstallssl_event"

UM=$((RANDOM % 60)); UU=$((RANDOM % 60)); UH=$((RANDOM % 5 + 1))
cat > /etc/cron.d/autoinstallssl <<CRON
# AutoInstall SSL for ISPmanager: background runs (one job per customer, as that customer)
*/5 * * * * root $PHP $INI $DIR/bin/scheduler.php >/dev/null 2>&1
$UM 4 * * * root $PHP $INI $DIR/bin/scheduler.php --sites >/dev/null 2>&1
$UU $UH * * * root $PHP $INI $DIR/bin/update.php check --auto >/dev/null 2>&1
CRON
chmod 0644 /etc/cron.d/autoinstallssl

# the menu entry last: only once everything behind it is in place
if ! cmp -s "$DIR/panel/ispmgr_mod_autoinstallssl.xml" "$MGR/etc/xml/ispmgr_mod_autoinstallssl.xml"; then
  install -m 0644 -o root -g root "$DIR/panel/ispmgr_mod_autoinstallssl.xml" "$MGR/etc/xml/ispmgr_mod_autoinstallssl.xml"
  timeout 60 "$MGR/sbin/mgrctl" -m ispmgr exit >/dev/null 2>&1 || true   # the panel reads its menus when it starts; it starts again by itself
fi
echo "AutoInstall SSL $(cat "$DIR/VERSION") is installed (PHP: $PHP). Open ISPmanager and choose AutoInstall SSL in the menu."
