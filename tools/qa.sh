#!/bin/bash
# qa.sh [core|lint|unit|install|all] - builds and checks the plugin on the ISPmanager dev server, with its own PHP.
# QA_HOST / QA_KEY come from the environment or tools/qa.env (not in git).
set -euo pipefail
cd "$(dirname "$0")/.."
[ -f tools/qa.env ] && . tools/qa.env
HOST="${QA_HOST:?set QA_HOST or create tools/qa.env}"; KEY="${QA_KEY:?set QA_KEY or create tools/qa.env}"
WHAT="${1:-all}"
S() { ssh -i "$KEY" -o BatchMode=yes -o LogLevel=ERROR "$HOST" "$@"; }
want() { [ "$WHAT" = "$1" ] || [ "$WHAT" = all ]; }
if want core; then
  . ./core.lock
  git -C "$CORE_REPO" archive --format=tar "$CORE_REF" src templates tests locales VERSION packaging pages | S 'mkdir -p ispdev && rm -rf ./ispdev/core && mkdir ispdev/core && tar -xf - -C ispdev/core && cd ispdev/core && php tests/run.php 2>&1 | tail -n 5'
fi
[ "$WHAT" = core ] && exit 0
bash tools/build.sh
tar -czf - -C dist/build . | S 'mkdir -p ispdev && rm -rf ./ispdev/build && mkdir ispdev/build && tar -xzf - -C ispdev/build'
if want lint; then
  python tools/i18n.py
  S 'cd ispdev/build && { find . \( -name "*.php" -o -name "*.inc" \) -print0 | xargs -0 -P 2 -n 1 php -l >/dev/null || exit 1; }; bash -n scripts/install.sh && bash -n scripts/uninstall.sh && sh -n scripts/event.sh && php -r "exit(@simplexml_load_file(\"panel/ispmgr_mod_autoinstallssl.xml\") ? 0 : 1);" && echo "lint OK"'
fi
if want unit; then
  tar -czf - tests/unit scripts/event.sh | S 'rm -rf ./ispdev/unit && mkdir ispdev/unit && tar -xzf - -C ispdev/unit && sudo php ispdev/unit/tests/unit/run.php "$HOME/ispdev/build"'
fi
if want install; then S 'sudo bash ispdev/build/scripts/install.sh'; fi
