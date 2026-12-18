# Photoz API contracts

Language-independent source of truth for the JSON API (JSON Schema 2020-12).

| Endpoint | Success | Schema |
| --- | --- | --- |
| `GET api/photos.php` | `200` JSON listing (with `ETag`), or `304 Not Modified` when `If-None-Match` matches | [photo-list.schema.json](photo-list.schema.json) |
| `GET api/download.php?photo={filename}&v={revision}` | `200` original image, `Content-Disposition: attachment` | binary |
| `GET api/thumbnail.php?photo={filename}&v={revision}` | `200` JPEG thumbnail (or `302` to the original) | binary |
| any error (`400`, `404`, `405`, `503`, `500`) | JSON error body | [error.schema.json](error.schema.json) |

All URLs inside responses are **relative to the site root** (no host name), so the
same build works locally and in production.

Keeping implementations in sync:

- PHP: `backend/public/api/lib/Photo.php` (`toApi`) and `Response::error`.
  `backend/tests/ContractTest.php` validates real API output against these schemas.
- TypeScript: `frontend/src/app/photos/photo.model.ts`.
  `frontend/src/app/photos/photo.model.spec.ts` checks the interface fields against the
  schema and validates `examples/photo-list.example.json`.

If you change a schema, update both implementations; the tests will fail until you do.
