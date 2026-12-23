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
  check "event route served by SPA" 200 "$(status "$BASE_URL/events/1")"
  check "event photo route served by SPA" 200 "$(status "$BASE_URL/events/some-slug/photo/abc")"
  check "share link route served by SPA" 200 "$(status "$BASE_URL/share/abcdefghijklmnopqrstuvwxyz0123456789ABCDEFG")"
  check "archive route served by SPA" 200 "$(status "$BASE_URL/archive")"
  check "unknown route falls back to SPA" 200 "$(status "$BASE_URL/some/route")"
  check "app shell content" yes "$(curl -s "$BASE_URL/some/route" | grep -q '<app-root' && echo yes || echo no)"
  check "missing asset is a real 404" 404 "$(status "$BASE_URL/missing-file.js")"
  check "robots.txt" 200 "$(status "$BASE_URL/robots.txt")"
fi

# Events are public metadata; photos need a PIN. The smoke test unlocks with the admin PIN.
ADMIN_PIN="${ADMIN_PIN:-1234}"
JAR=/tmp/smoke-cookies
rm -f "$JAR"
events=$(curl -s "$BASE_URL/api/events.php")
check "event list" yes "$(echo "$events" | grep -q '"activeEventId"' && echo yes || echo no)"
check "event PINs hidden from visitors" no "$(echo "$events" | grep -q '"pin":' && echo yes || echo no)"
# First (newest) event that has photos.
event_id=$(echo "$events" | php -r 'foreach (json_decode(stream_get_contents(STDIN), true)["events"] ?? [] as $e) { if ($e["photoCount"] > 0) { echo $e["id"]; break; } }')
check "photo list needs an event" 400 "$(status "$BASE_URL/api/photos.php")"

if [ -n "$event_id" ]; then
  check "locked event without PIN" 401 "$(status "$BASE_URL/api/photos.php?event=$event_id")"
  check "admin PIN unlocks" 200 "$(status -c "$JAR" -H 'Content-Type: application/json' -d "{\"pin\":\"$ADMIN_PIN\",\"admin\":true}" "$BASE_URL/api/session.php")"
  check "session cookie is HttpOnly" yes "$(grep -q '#HttpOnly_' "$JAR" && echo yes || echo no)"
  headers=$(curl -s -b "$JAR" -D - -o /tmp/photos.json -H 'Accept-Encoding: gzip' "$BASE_URL/api/photos.php?event=$event_id")
  check "photo list" 200 "$(echo "$headers" | head -1 | cut -d' ' -f2)"
  check "X-Robots-Tag header" yes "$(echo "$headers" | grep -qi '^x-robots-tag: noindex' && echo yes || echo no)"
  etag=$(echo "$headers" | grep -i '^etag:' | cut -d' ' -f2 | tr -d '\r')
  check "conditional request returns 304" 304 "$(status -b "$JAR" -H 'Accept-Encoding: gzip' -H "If-None-Match: $etag" "$BASE_URL/api/photos.php?event=$event_id")"

  listing=$(gunzip -c /tmp/photos.json 2>/dev/null || cat /tmp/photos.json)
  photo_url=$(echo "$listing" | sed -n 's/.*"url":"\([^"]*\)".*/\1/p' | head -1)
  download_url=$(echo "$listing" | sed -n 's/.*"downloadUrl":"\([^"]*\)".*/\1/p' | head -1)
  filename=$(echo "$listing" | sed -n 's/.*"filename":"\([^"]*\)".*/\1/p' | head -1)
  check "image with PIN" 200 "$(status -b "$JAR" "$BASE_URL/$photo_url")"
  check "image without PIN" 401 "$(status "$BASE_URL/$photo_url")"
  check "thumbnail without PIN" 401 "$(status "$BASE_URL/$(echo "$photo_url" | sed 's/image\.php/thumbnail.php/')")"
  check "download is an attachment" yes "$(curl -s -b "$JAR" -D - -o /dev/null "$BASE_URL/$download_url" | grep -qi '^content-disposition: attachment' && echo yes || echo no)"
  check "direct media URL is blocked" 404 "$(status "$BASE_URL/photobooth/media/processed_full/$filename")"
  check "locate finds the photo's event" yes "$(curl -s "$BASE_URL/api/locate.php?photo=$filename" | grep -q "\"eventId\":$event_id" && echo yes || echo no)"
  check "photo delete needs admin" 403 "$(status -H 'Content-Type: application/json' -d "{\"photo\":\"$filename\",\"action\":\"delete\"}" "$BASE_URL/api/photo.php")"
  check "event changes need admin" 403 "$(status -H 'Content-Type: application/json' -d "{\"id\":$event_id,\"action\":\"delete\"}" "$BASE_URL/api/event.php")"
else
  echo "  skip  no photos available for event/image checks"
fi
check "path traversal rejected" 400 "$(status "$BASE_URL/api/download.php?photo=..%2Fapi%2Fconfig.php")"
check "unknown photo is 404" 404 "$(status "$BASE_URL/api/download.php?photo=does-not-exist.jpg")"
check "unknown event is 404" 404 "$(status "$BASE_URL/api/photos.php?event=999999")"
check "POST to listing rejected" 405 "$(status -X POST "$BASE_URL/api/photos.php?event=1")"
check "api config not public" 404 "$(status "$BASE_URL/api/config.php")"
check "api library not public" 403 "$(status "$BASE_URL/api/lib/Api.php")"
check "dotfiles not public" 403 "$(status "$BASE_URL/.htaccess")"
check "photobooth listing disabled" 404 "$(status "$BASE_URL/photobooth/")"
check "photobooth other folders blocked" 404 "$(status "$BASE_URL/photobooth/media/camera_original/x.jpg")"
check "rclone partial files blocked" 404 "$(status "$BASE_URL/photobooth/media/processed_full/x.jpg.abc123.partial")"
check "scripts in media dir never run" 404 "$(status "$BASE_URL/photobooth/media/processed_full/x.php")"
check "no-referrer policy (share tokens in URLs)" yes "$(curl -s -D - -o /dev/null "$BASE_URL/api/events.php" | grep -qi '^referrer-policy: no-referrer' && echo yes || echo no)"
check "unknown share token is 404" 404 "$(status -H 'Content-Type: application/json' -d '{"token":"abcdefghijklmnopqrstuvwxyz0123456789ABCDEFG"}' "$BASE_URL/api/share.php")"
check "device management needs admin" 403 "$(status "$BASE_URL/api/devices.php")"
check "GallerySync API needs a device credential" 401 "$(status -X POST "$BASE_URL/api/v1/media")"
check "GallerySync API rejects wrong credentials" 401 "$(status -H 'Authorization: Bearer pzd_wrong_wrong_wrong_wrong' "$BASE_URL/api/v1/deletions")"
check "GallerySync unknown route" 404 "$(status "$BASE_URL/api/v1/nope")"

# Full GallerySync round trip (creates a throw-away device, uploads one generated image, deletes it again).
# Skip with SMOKE_UPLOAD=no (e.g. against a live site).
if [ "${SMOKE_UPLOAD:-yes}" = "yes" ]; then
  ADMIN_JAR=/tmp/smoke-admin
  curl -s -o /dev/null -c "$ADMIN_JAR" -H 'Content-Type: application/json' -d "{\"pin\":\"$ADMIN_PIN\",\"admin\":true}" "$BASE_URL/api/session.php"
  device_id="smoke-$(date +%s)"
  credential=$(curl -s -b "$ADMIN_JAR" -H 'Content-Type: application/json' -d "{\"action\":\"create\",\"name\":\"Smoke test\",\"deviceId\":\"$device_id\"}" "$BASE_URL/api/devices.php" \
    | php -r 'echo json_decode(stream_get_contents(STDIN), true)["credential"]["token"] ?? "";')
  check "admin can register a device" yes "$([ -n "$credential" ] && echo yes || echo no)"
  php -r '$i = imagecreatetruecolor(320, 240); imagefill($i, 0, 0, imagecolorallocate($i, random_int(0, 255), 80, 160)); imagestring($i, 5, 20, 20, "smoke " . bin2hex(random_bytes(4)), imagecolorallocate($i, 255, 255, 255)); imagejpeg($i, "/tmp/smoke.jpg");'
  sha=$(sha256sum /tmp/smoke.jpg | cut -d' ' -f1)
  size=$(wc -c < /tmp/smoke.jpg | tr -d ' ')
  media_id=$(php -r '$h = bin2hex(random_bytes(16)); echo substr($h, 0, 8), "-", substr($h, 8, 4), "-", substr($h, 12, 4), "-", substr($h, 16, 4), "-", substr($h, 20);')
  meta="{\"device_id\":\"$device_id\",\"photobooth_version\":\"9.2.2\",\"identifier\":\"$media_id\",\"job_identifier\":\"$media_id\",\"revision\":1,\"media_type\":\"image\",\"show_in_gallery\":true,\"captured_at\":\"$(date -u +%Y-%m-%dT%H:%M:%SZ)\",\"capture_time_trusted\":true,\"file_role\":\"processed\",\"filename\":\"smoke.jpg\",\"content_type\":\"image/jpeg\",\"byte_size\":$size,\"sha256\":\"$sha\"}"
  ack=$(curl -s -w '\n%{http_code}' -H "Authorization: Bearer $credential" -F "metadata=$meta" -F "file=@/tmp/smoke.jpg;type=image/jpeg" "$BASE_URL/api/v1/media")
  check "GallerySync upload is archived (Authorization header reaches PHP)" 201 "$(echo "$ack" | tail -1)"
  check "archival acknowledgment repeats the hash" yes "$(echo "$ack" | grep -q "\"sha256\":\"$sha\"" && echo yes || echo no)"
  check "exact retry is acknowledged without duplicates" 200 "$(status -H "Authorization: Bearer $credential" -F "metadata=$meta" -F "file=@/tmp/smoke.jpg;type=image/jpeg" "$BASE_URL/api/v1/media")"
  check "booth deletion" 200 "$(status -H "Authorization: Bearer $credential" -H 'Content-Type: application/json' -d "{\"operation_id\":\"$media_id\",\"device_id\":\"$device_id\",\"scope\":\"media\",\"identifier\":\"$media_id\"}" "$BASE_URL/api/v1/deletions")"
  check "deleted media cannot be uploaded again" 410 "$(status -H "Authorization: Bearer $credential" -F "metadata=$meta" -F "file=@/tmp/smoke.jpg;type=image/jpeg" "$BASE_URL/api/v1/media")"
  curl -s -o /dev/null -b "$ADMIN_JAR" -H 'Content-Type: application/json' -d "{\"action\":\"delete\",\"id\":\"$device_id\"}" "$BASE_URL/api/devices.php"
  check "removed device can no longer upload" 401 "$(status -H "Authorization: Bearer $credential" "$BASE_URL/api/v1/deletions")"
fi

if [ "$failures" -gt 0 ]; then
  echo "$failures check(s) failed"
  exit 1
fi
echo "All smoke checks passed"
