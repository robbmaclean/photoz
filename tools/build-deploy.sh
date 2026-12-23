#!/bin/sh
# Builds the production deployment artifact in dist/deploy/.
# Runs inside the "build" container: docker compose run --rm build
set -eu

OUT=/dist/deploy

echo "photoz: building Angular application (production)..."
cd /app
npx ng build --configuration production

# The version is never stored in source: CI passes it in (GitVersion), local builds say "local".
APP_VERSION="${APP_VERSION:-local}"
if ! printf '%s' "$APP_VERSION" | grep -Eq '^[0-9A-Za-z.+() -]{1,80}$'; then
  echo "photoz: ERROR - invalid APP_VERSION '$APP_VERSION'" >&2
  exit 1
fi
# Stamp in memory and write the result once (re-reading a just-replaced file through a
# Docker Desktop bind mount can return stale content).
INDEX_HTML=$(sed "s|<meta name=\"photoz-version\" content=\"[^\"]*\">|<meta name=\"photoz-version\" content=\"$APP_VERSION\">|" /app/dist/frontend/browser/index.html)
case "$INDEX_HTML" in
  *"<meta name=\"photoz-version\" content=\"$APP_VERSION\">"*) echo "photoz: version $APP_VERSION" ;;
  *) echo "photoz: ERROR - version not stamped" >&2; exit 1 ;;
esac

echo "photoz: assembling $OUT ..."
mkdir -p "$OUT"
# Only clears our own build output folder on the developer machine.
find "$OUT" -mindepth 1 -delete

cp -R /app/dist/frontend/browser/. "$OUT/"
printf '%s\n' "$INDEX_HTML" > "$OUT/index.html"
cp /backend-public/.htaccess /backend-public/robots.txt "$OUT/"
mkdir -p "$OUT/api"
cp /backend-public/api/*.php "$OUT/api/"
cp -R /backend-public/api/lib "$OUT/api/lib"
rm -f "$OUT/api/config.local.php" "$OUT/api/config.instance.php"

# Safety net: the artifact must never contain the externally managed photo folder.
if [ -e "$OUT/photobooth" ]; then
  echo "photoz: ERROR - photobooth/ must not be part of the deployment" >&2
  exit 1
fi

echo "photoz: deployment files:"
find "$OUT" -type f | sed "s|^$OUT/|  |" | sort
echo "photoz: done -> dist/deploy/"
