#!/bin/sh
# HTTP smoke test for a running Photoz site (Apache + PHP, no Angular dev server).
#
#   docker compose --profile preview up -d --build preview
#   docker compose run --rm smoke                       # tests http://preview
#   docker compose run --rm -e BASE_URL=http://backend smoke   # API/media rules only
#
# Requires at least one photo in photobooth/media/processed_full/.
set -u

BASE_URL="${BASE_URL:-http://preview}"
FRONTEND="${FRONTEND:-yes}"
failures=0

check() { # description expected actual
  if [ "$2" = "$3" ]; then
    echo "  ok    $1"
  else
    echo "  FAIL  $1 (expected $2, got $3)"
    failures=$((failures + 1))
  fi
}
status() { curl -s -o /dev/null -w '%{http_code}' "$@"; }

echo "Smoke testing $BASE_URL"

if [ "$FRONTEND" = "yes" ]; then
  check "index served at /" 200 "$(status "$BASE_URL/")"
  check "QR deep link served by SPA" 200 "$(status "$BASE_URL/?photo=example.jpg")"
  check "unknown route falls back to SPA" 200 "$(status "$BASE_URL/some/route")"
  check "app shell content" yes "$(curl -s "$BASE_URL/some/route" | grep -q '<app-root' && echo yes || echo no)"
  check "missing asset is a real 404" 404 "$(status "$BASE_URL/missing-file.js")"
  check "robots.txt" 200 "$(status "$BASE_URL/robots.txt")"
fi

headers=$(curl -s -D - -o /tmp/photos.json -H 'Accept-Encoding: gzip' "$BASE_URL/api/photos.php")
check "photo list" 200 "$(echo "$headers" | head -1 | cut -d' ' -f2)"
check "X-Robots-Tag header" yes "$(echo "$headers" | grep -qi '^x-robots-tag: noindex' && echo yes || echo no)"
etag=$(echo "$headers" | grep -i '^etag:' | cut -d' ' -f2 | tr -d '\r')
check "conditional request returns 304" 304 "$(status -H 'Accept-Encoding: gzip' -H "If-None-Match: $etag" "$BASE_URL/api/photos.php")"

photo_url=$(gunzip -c /tmp/photos.json 2>/dev/null || cat /tmp/photos.json)
photo_url=$(echo "$photo_url" | sed -n 's/.*"url":"\([^"]*\)".*/\1/p' | head -1)
download_url=$(gunzip -c /tmp/photos.json 2>/dev/null || cat /tmp/photos.json)
download_url=$(echo "$download_url" | sed -n 's/.*"downloadUrl":"\([^"]*\)".*/\1/p' | head -1)
if [ -n "$photo_url" ]; then
  check "approved image is public" 200 "$(status "$BASE_URL/$photo_url")"
  check "download is an attachment" yes "$(curl -s -D - -o /dev/null "$BASE_URL/$download_url" | grep -qi '^content-disposition: attachment' && echo yes || echo no)"
else
  echo "  skip  no photos available for image checks"
fi

check "path traversal rejected" 400 "$(status "$BASE_URL/api/download.php?photo=..%2Fapi%2Fconfig.php")"
check "unknown photo is 404" 404 "$(status "$BASE_URL/api/download.php?photo=does-not-exist.jpg")"
check "POST rejected" 405 "$(status -X POST "$BASE_URL/api/photos.php")"
check "api config not public" 404 "$(status "$BASE_URL/api/config.php")"
check "api library not public" 403 "$(status "$BASE_URL/api/lib/Api.php")"
check "dotfiles not public" 403 "$(status "$BASE_URL/.htaccess")"
check "photobooth listing disabled" 404 "$(status "$BASE_URL/photobooth/")"
check "photobooth other folders blocked" 404 "$(status "$BASE_URL/photobooth/media/camera_original/x.jpg")"
check "rclone partial files blocked" 404 "$(status "$BASE_URL/photobooth/media/processed_full/x.jpg.abc123.partial")"
check "scripts in media dir never run" 404 "$(status "$BASE_URL/photobooth/media/processed_full/x.php")"

if [ "$failures" -gt 0 ]; then
  echo "$failures check(s) failed"
  exit 1
fi
echo "All smoke checks passed"
