#!/bin/bash
# Manual check, run on the ISPmanager dev server (sudo): opens pages of the plugin as USER, as a browser would.
#   walk-pages.sh USER 'page=settings' 'page=log' ...            prints the text of each page ('' = the first page)
#   POST='action|page=settings|field=value&...' walk-pages.sh USER    sends one form first (action = its FormGuard name)
set -uo pipefail
U="$1"; shift
B="https://$(cat /usr/local/autoinstallssl/data/panel-address)"; P="$B/mancgi/autoinstallssl"
O="$(mktemp)"; trap 'rm -f "$O"' EXIT
export K=$(openssl rand -hex 16); /usr/local/mgr5/sbin/mgrctl -m ispmgr -e 'key=$K' session.newkey username="$U" >/dev/null
S=$(curl -sk -d "func=auth&username=$U&key=$K&out=json" "$B/ispmgr" | python3 -c 'import json,sys; print(json.load(sys.stdin)["doc"]["auth"]["$id"])')
T=$(curl -sk -H "Cookie: ispmgrses5=$S" "$B/ispmgr?func=autoinstallssl&out=xml&auth=$S" | grep -o '<page>[^<]*' | cut -c7-)
CK=$(curl -sk -D - -o /dev/null "$B$T" | tr -d '\r' | sed -n 's/^Set-Cookie: \(autoinstallssl=[^;]*\).*/\1/ip')
txt() { python3 -c 'import re,sys,html; s=open(sys.argv[1]).read(); s=re.sub(r"(?s)<(style|script)[^>]*>.*?</\1>","",s); print(html.unescape(re.sub(r"\s+"," ",re.sub(r"<[^>]*>"," ",s)))[:int(sys.argv[2])])' "$O" "${LEN:-700}"; }
if [ -n "${POST:-}" ]; then
  IFS='|' read -r ACTION QUERY FIELDS <<< "$POST"
  MARK=$(python3 -c 'import hmac,hashlib,sys; s=hmac.new(sys.argv[1].encode(),b"autoinstallssl-forms",hashlib.sha256).hexdigest(); print(hmac.new(s.encode(),("sslplugin|%s|%s"%(sys.argv[2],sys.argv[3])).encode(),hashlib.sha256).hexdigest())' "${CK#*=}" "$U" "$ACTION" 2>/dev/null)
  # hash_hmac(algo, data, key): the key is the cookie, the data the fixed word
  curl -sk -H "Cookie: $CK" -H "Origin: $B" -o "$O" --data "sp_form=$MARK&$FIELDS" "$P?$QUERY"
  to=$(grep -o 'location.replace("[^"]*")' "$O" | cut -d'"' -f2 | sed 's#\\/#/#g; s#\\u0026#\&#g'); [ -n "$to" ] && curl -sk -H "Cookie: $CK" -o "$O" "$B$to"
  echo "== after $ACTION"; txt
fi
for q in "$@"; do curl -sk -H "Cookie: $CK" -o "$O" -w "== ${q:-first page} %{http_code} %{time_total}s\n" "$P?$q"; txt; done
