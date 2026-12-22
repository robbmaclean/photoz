# Photoz API contracts

Language-independent source of truth for the JSON API (JSON Schema 2020-12).

| Endpoint | Success | Schema |
| --- | --- | --- |
| `GET api/events.php` | `200` events newest first, `activeEventId`, `admin`, `adminExpiresAt`. Admins: all events with `pin`; others: only the current event and the ones their browser unlocked. | [event-list.schema.json](event-list.schema.json) |
| `GET api/photos.php?event={id}` | `200` JSON listing (with `ETag`), or `304 Not Modified` when `If-None-Match` matches. `401 locked` without a PIN unlock. | [photo-list.schema.json](photo-list.schema.json) |
| `GET api/locate.php?photo={filename}` | `200 {"eventId": n}`; `404` while the photo is not uploaded/ready | — |
| `GET api/session.php` | `200` what this browser has unlocked | [session.schema.json](session.schema.json) |
| `POST api/session.php` `{"pin", "eventId"}` / `{"action": "lock"}` | `200` + `Set-Cookie: photoz_session=…` (HttpOnly, SameSite=Strict). `403 wrong_pin`, `429 too_many_attempts` | [session.schema.json](session.schema.json) |
| `POST api/event.php` `{"id", "action": "update", "name", "start", "end", "pin"?}` | `200 {"id"}` (admin only, else `403 forbidden`) | — |
| `POST api/event.php` `{"id", "action": "delete"}` | `200 {"deletedPhotos": n}` (admin only) — deletes the photo files | — |
| `GET api/settings.php` / `POST` with any subset (+ write-only `"adminPin"`) | `200` current settings (admin only, else `403`); `400` with a message for invalid values | [app-settings.schema.json](app-settings.schema.json) |
| `POST api/photo.php` `{"photo", "action": "delete"}` | `200 {"deletedPhotos": n}` (admin only) — deletes one photo, or a collage with its originals | — |
| `GET api/image.php?photo={filename}&v={revision}` | `200` original image (needs the photo's event unlocked, else `401`) | binary |
| `GET api/download.php?photo={filename}&v={revision}` | `200` original image, `Content-Disposition: attachment` (same access rule) | binary |
| `GET api/thumbnail.php?photo={filename}&v={revision}` | `200` JPEG thumbnail (same access rule) | binary |
| any error (`400`, `401`, `403`, `404`, `405`, `429`, `503`, `500`) | JSON error body | [error.schema.json](error.schema.json) |

POST bodies must be `Content-Type: application/json`. All URLs inside responses are **relative to the site root**
(no host name), so the same build works locally and in production. Times are ISO 8601 UTC.

Keeping implementations in sync:

- PHP: `backend/public/api/lib/Photo.php` (`toApi`), `Api.php` (`listEvents`, `sessionResponse`) and
  `Response::error`. `backend/tests/ContractTest.php` validates real API output against these schemas.
- TypeScript: `frontend/src/app/photos/photo.model.ts` and `frontend/src/app/events/event.model.ts`.
  `photo.model.spec.ts` and `event.model.spec.ts` check the interfaces against the schemas and examples.

If you change a schema, update both implementations; the tests will fail until you do.
