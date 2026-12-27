#!/bin/bash
# Removes AutoInstall SSL from ISPmanager. Websites and their certificates keep working. The customers' lists and keys
# (~/.sslplugin) stay, and so do the plugin's settings (/usr/local/autoinstallssl/data).
# Folders are named in full wherever something is removed, never through a variable.
set -euo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
[ "$(id -u)" = 0 ] || { echo "Please run this as root." >&2; exit 1; }
rm -f /usr/local/mgr5/etc/xml/ispmgr_mod_autoinstallssl.xml /usr/local/mgr5/cgi/autoinstallssl /usr/local/mgr5/addon/autoinstallssl /usr/local/mgr5/addon/autoinstallssl_event /etc/cron.d/autoinstallssl
timeout 60 /usr/local/mgr5/sbin/mgrctl -m ispmgr exit >/dev/null 2>&1 || true
rm -rf /run/autoinstallssl /var/lib/autoinstallssl-update
rm -rf /usr/local/autoinstallssl/bin /usr/local/autoinstallssl/core /usr/local/autoinstallssl/panel /usr/local/autoinstallssl/scripts /usr/local/autoinstallssl/VERSION
echo "AutoInstall SSL was removed. Certificates on websites were not touched. Its settings are still in /usr/local/autoinstallssl/data."
