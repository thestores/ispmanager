#!/bin/bash
# build.sh - assembles the plugin into dist/build/: this project's files plus the shared core, taken from the cPanel
# plugin's repository at the exact commit named in core.lock. The adapter (lib/Ispmanager) goes inside the core's src/
# so the core's autoloader finds it.
set -euo pipefail
cd "$(dirname "$0")/.."
. ./core.lock
rm -rf ./dist/build
mkdir -p dist/build/core
cp -r bin panel scripts VERSION dist/build/
git -C "$CORE_REPO" archive "$CORE_REF" src VERSION locales templates/cpanel templates/parts pages/cpanel/assets | tar -x -C dist/build/core
cd dist/build/core
# cPanel's own code stays behind; its home-bound validation file writer is panel-independent and used here
find ./src/Cpanel -type f ! -name ProofFile.php ! -name ProofException.php -delete
rm -f ./src/Web/CpanelApp.php ./src/Web/WhmApp.php
mv pages/cpanel/assets assets && rmdir pages/cpanel pages
cp -r ../../../lib/Ispmanager src/Ispmanager
cp -r ../../../templates/ispmanager templates/ispmanager
mkdir -p locales-ispmanager
for own in ../../../locales/*.php; do
  code=$(basename "$own" .php)
  cp "$own" "locales-ispmanager/$code.php"
  mv "locales/$code.php" "locales/$code.core.inc"
  printf '<?php\n\ndeclare(strict_types=1);\n\n// built: the shared core'"'"'s texts and the ISPmanager plugin'"'"'s own\nreturn (require __DIR__ . '"'"'/../locales-ispmanager/%s.php'"'"') + (require __DIR__ . '"'"'/%s.core.inc'"'"');\n' "$code" "$code" > "locales/$code.php"
done
echo "$CORE_REF" > CORE_REF
echo "built $(cat ../VERSION) with core $(cat VERSION) @ $CORE_REF"
