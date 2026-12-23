# Photoz API contracts

Language-independent source of truth for the JSON APIs (JSON Schema 2020-12, OpenAPI 3.1).

## GallerySync device API (`/api/v1`) — shared with the photo booth plugin

[gallerysync-v1.openapi.yaml](gallerysync-v1.openapi.yaml) with the schemas in [gallerysync-v1/](gallerysync-v1/).
This is the contract between Photoz and the GallerySync photobooth-app plugin: **change it only together with the
plugin project** (additive changes within v1; breaking changes need `/api/v2`). The integration API version is
independent of the photobooth-app version. Behaviour that the schemas can't express (idempotency, tombstones,
event assignment, token registration rules) is described in the OpenAPI document and in
[../docs/gallerysync-integration.md](../docs/gallerysync-integration.md).

| Endpoint | Success | Schema |
| --- | --- | --- |
| `POST /api/v1/media` (multipart `metadata` + `file`) | `201` archived / `200` exact retry | request [media-metadata](gallerysync-v1/media-metadata.schema.json), response [archive-ack](gallerysync-v1/archive-ack.schema.json) |
| `GET /api/v1/media/{identifier}` | `200` archived or deleted; `404` unknown | [media-status](gallerysync-v1/media-status.schema.json) |
| `POST /api/v1/deletions` | `200` tombstone stored (idempotent per `operation_id`) | request [deletion-request](gallerysync-v1/deletion-request.schema.json), response [deletion-ack](gallerysync-v1/deletion-ack.schema.json) |
| `GET /api/v1/deletions?cursor=&limit=` | `200` page + opaque `next_cursor` | [deletion-list](gallerysync-v1/deletion-list.schema.json) |
| `GET /api/v1/events/{event_id}/settings` | `200` | [event](gallerysync-v1/event.schema.json) |
| errors | `{"error": {"code", "message", "retryable"}}` | [error.schema.json](error.schema.json) |

## Browser API (`/api/*.php`)

| Endpoint | Success | Schema |
| --- | --- | --- |
| `GET api/events.php` | `200` events newest first, `activeEventId`, `admin`, `adminExpiresAt`. Admins: all events with `pin` and `slugs`; others: the current event and events with any access (`pin` only with event-wide access while sharing is on). | [event-list.schema.json](event-list.schema.json) |
| `GET api/photos.php?event={id\|slug}` | `200` JSON listing (with `ETag`), or `304 Not Modified` when `If-None-Match` matches. `401 locked` without access; photo-only guests get `restricted: true`. | [photo-list.schema.json](photo-list.schema.json) |
| `GET api/locate.php?photo={filename\|id}` | `200 {"eventId", "slug", "photoId"}`; `404` while the photo is not uploaded/ready | [locate.schema.json](locate.schema.json) |
| `GET api/event.php?ref={id\|slug\|old slug}` | `200 {"id", "slug"}` (canonical address); `404` | — |
| `GET api/session.php` | `200` what this browser has unlocked | [session.schema.json](session.schema.json) |
| `POST api/session.php` `{"pin", "eventId"}` / `{"pin", "admin": true}` / `{"action": "lock"}` / `{"action": "forget", "eventId"}` | `200` + `Set-Cookie: photoz_session=…` (HttpOnly, SameSite=Strict). `403 wrong_pin`, `429 too_many_attempts` | [session.schema.json](session.schema.json) |
| `POST api/share.php` `{"token"}` | `200` + cookie; `404 token_not_found` (unknown/not uploaded yet), `410 token_revoked` | [share-open.schema.json](share-open.schema.json) |
| `POST api/share.php` `{"action": "issue", "type": "photo", "photo"}` / `{… "type": "event", "eventId"}` | `200 {"token", "url"}`; `401`/`403`, `403 sharing_disabled` | [share-issue.schema.json](share-issue.schema.json) |
| `POST api/share.php` `{"action": "revoke", "scope": "event", "eventId", "includePhotos", "pin"}` / `{… "scope": "photo", "photo"}` | `200` (admin only) | — |
| `POST api/event.php` `{"id", "action": "update", "name", "start", "end", "pin"?, "slug"?, "sharing"?}` | `200 {"id", "slug"}` (admin only, else `403 forbidden`); `400` for a taken/invalid slug | — |
| `POST api/event.php` `{"id", "action": "delete"}` | `200 {"deletedPhotos": n}` (admin only) — deletes the photos, tombstones GallerySync jobs | — |
| `GET api/settings.php` / `POST` with any subset (+ write-only `"adminPin"`) | `200` current settings (admin only, else `403`); `400` with a message for invalid values | [app-settings.schema.json](app-settings.schema.json) |
| `GET api/devices.php` / `POST {"action": "create"\|"rotate"\|"enable"\|"disable"\|"delete", …}` | `200` device list (+ `credential` once after create/rotate) (admin only) | [device-list.schema.json](device-list.schema.json) |
| `POST api/photo.php` `{"photo", "action": "delete"}` | `200 {"deletedPhotos": n}` (admin only) — a collage takes its originals / capture job | — |
| `GET api/image.php?photo={id}&v={revision}` or `&file={sha256}` | `200` image (needs access to the photo, else `401`) | binary |
| `GET api/download.php?…` | `200` image, `Content-Disposition: attachment` (same access rule) | binary |
| `GET api/thumbnail.php?…` | `200` JPEG thumbnail (same access rule) | binary |
| any error (`400`, `401`, `403`, `404`, `405`, `410`, `429`, `503`, `500`) | JSON error body | [error.schema.json](error.schema.json) |

POST bodies must be `Content-Type: application/json` (CSRF defence together with the SameSite=Strict cookie). All
URLs inside responses are **relative to the site root** (no host name), so the same build works locally and in
production. Times are ISO 8601 UTC.

Keeping implementations in sync:

- PHP: `backend/public/api/lib/Photo.php` (`toApi`), `Api.php`, `GallerySyncApi.php`, `IngestException` and
  `Response::error`. `backend/tests/ContractTest.php` validates real API output (browser and GallerySync) against
  these schemas and checks that the OpenAPI document only references existing schema files.
- TypeScript: `frontend/src/app/photos/photo.model.ts`, `events/event.model.ts`, `share/share-api.ts`,
  `settings/settings-api.ts`, `settings/devices-api.ts`. The `*.model.spec.ts` files check the interfaces against
  the schemas and examples.

If you change a schema, update both implementations; the tests will fail until you do.