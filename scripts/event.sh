#!/bin/sh
# Called by ISPmanager after a website or an account was changed (panel/ispmgr_mod_autoinstallssl.xml). It must never
# hold up or change the panel's own work: no output, nothing waited for. The installer fills in @PHP@.
exec </dev/null >/dev/null 2>&1
case "$PARAM_func" in
  webdomain.edit|webdomain.delete)
    # also called when the form is only opened, and for the plugin's own installs
    [ "$PARAM_sok" = ok ] && [ "$HTTP_USER_AGENT" != AutoInstallSSL-plugin ] && [ -n "$PARAM_owner" ] || exit 0
    set -- site "$PARAM_owner" "$PARAM_name" ;;
  user.resume|user.delete) [ -n "$PARAM_elid" ] || exit 0; set -- run "$PARAM_elid" ;;
  *) exit 0 ;;
esac
setsid env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin LANG=C @PHP@ /usr/local/autoinstallssl/bin/event.php "$@" &
exit 0
