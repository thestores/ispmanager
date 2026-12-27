#!/bin/bash
# Manual check, run on the ISPmanager dev server (sudo): adds a token and places the order through the real page, as a
# browser would.   [PROOF=dns] [MORE='NAME *.NAME'] [WWW=1] [ANYWAY=1] [KEYTYPE=ecdsa-prime256v1] [RECORD=id] [VIEW=1] walk-enroll.sh USER DOMAIN < token        The token is never printed.
set -uo pipefail
EXTRA=(); for n in ${MORE:-}; do EXTRA+=(--data-urlencode "more[]=$n"); done; [ -n "${WWW:-}" ] && EXTRA+=(-d www=1); [ -n "${ANYWAY:-}" ] && EXTRA+=(-d anyway=1)
U="$1"; DOMAIN="$2"; TOK="$(cat)"
B="https://$(cat /usr/local/autoinstallssl/data/panel-address)"; P="$B/mancgi/autoinstallssl"
O="$(mktemp)"; trap 'rm -f "$O"' EXIT
export K=$(openssl rand -hex 16); sudo --preserve-env=K /usr/local/mgr5/sbin/mgrctl -m ispmgr -e 'key=$K' session.newkey username="$U" >/dev/null
S=$(curl -sk -d "func=auth&username=$U&key=$K&out=json" "$B/ispmgr" | python3 -c 'import json,sys; print(json.load(sys.stdin)["doc"]["auth"]["$id"])')
T=$(curl -sk -H "Cookie: ispmgrses5=$S" "$B/ispmgr?func=autoinstallssl&out=xml&auth=$S" | grep -o '<page>[^<]*' | cut -c7-)
CK=$(curl -sk -D - -o /dev/null "$B$T" | tr -d '\r' | sed -n 's/^Set-Cookie: \(autoinstallssl=[^;]*\).*/\1/ip')
get()  { curl -sk -m 295 -H "Cookie: $CK" -o "$O" -w '%{http_code} %{time_total}s ' "$@"; }
# a form's answer sends the browser on to the page that was kept for one view
send() { get "$@"; local to; to=$(grep -o 'location.replace("[^"]*")' "$O" | cut -d'"' -f2 | sed 's#\\/#/#g; s#\\u0026#\&#g'); [ -n "$to" ] && get "$B$to"; }
txt()  { python3 -c 'import re,sys; s=open(sys.argv[1]).read(); s=re.sub(r"(?s)<(style|script)[^>]*>.*?</\1>","",s); print(re.sub(r"\s+"," ",re.sub(r"<[^>]*>"," ",s))[40:40+int(sys.argv[2])])' "$O" "${1:-600}" | sed "s/${TOK:-no-token}/<token>/g"; }
field() { grep -o 'name="sp_form" value="[0-9a-f]*"' "$O" | grep -o '[0-9a-f]\{64\}' | head -1; }
ID="${RECORD:-}"
if [ -z "$ID" ]; then
  echo "== add"; get "$P?page=add"; send --data-urlencode "sp_form=$(field)" --data-urlencode "token=$TOK" "$P?page=add"
  ID=$(grep -o 'page=configure&amp;id=[0-9a-f]\{16\}' "$O" | head -1 | grep -o '[0-9a-f]\{16\}$')
  echo "record ${ID:-NONE}"; [ -z "$ID" ] && { txt 900; exit 1; }
fi
if [ -z "${VIEW:-}" ]; then
  echo "== configure"; get "$P?page=configure&id=$ID"
  echo "domains offered: $(grep -o 'name="domain" value="[^"]*"' "$O" | cut -d'"' -f4 | tr '\n' ' ')"
  send --data-urlencode "sp_form=$(field)" --data-urlencode "domain=$DOMAIN" -d proof="${PROOF:-auto}" -d first_name=Test -d last_name=Sandbox --data-urlencode "email=test@example.com" --data-urlencode "phone=+37100000000" -d key_type="${KEYTYPE:-rsa-2048}" "${EXTRA[@]}" "$P?page=configure&id=$ID"; txt 900
fi
echo "== view"; get "$P?page=view&id=$ID"; txt 900
echo "RECORD=$ID"
