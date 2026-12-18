#!/bin/sh
# Builds the production deployment artifact in dist/deploy/.
# Runs inside the "build" container: docker compose run --rm build
set -eu

OUT=/dist/deploy

echo "photoz: building Angular application (production)..."
cd /app
npx ng build --configuration production

echo "photoz: assembling $OUT ..."
mkdir -p "$OUT"
# Only clears our own build output folder on the developer machine.
find "$OUT" -mindepth 1 -delete

cp -R /app/dist/frontend/browser/. "$OUT/"
cp /backend-public/.htaccess /backend-public/robots.txt "$OUT/"
mkdir -p "$OUT/api"
cp /backend-public/api/*.php "$OUT/api/"
cp -R /backend-public/api/lib "$OUT/api/lib"
rm -f "$OUT/api/config.local.php"

# Safety net: the artifact must never contain the externally managed photo folder.
if [ -e "$OUT/photobooth" ]; then
  echo "photoz: ERROR - photobooth/ must not be part of the deployment" >&2
  exit 1
fi

echo "photoz: deployment files:"
find "$OUT" -type f | sed "s|^$OUT/|  |" | sort
echo "photoz: done -> dist/deploy/"
