# GallerySync integration — design notes, status and procedures

Companion to the owner's plan ([original-gallerysync-plan.md](original-gallerysync-plan.md)), the shared REST
contract ([../contracts/gallerysync-v1.openapi.yaml](../contracts/gallerysync-v1.openapi.yaml)) and the
[README](../README.md). Keep this file current: it is how future sessions (and the plugin project) learn what was
decided and why.

## Permanent requirements (do not regress)

- **The photo booth must always work completely offline.** Nothing in the gallery may be required before the booth
  can capture, process, edit, store or show a QR code. QR tokens are created on the booth. The gallery accepts
  uploads and token registrations days later, out of order, from several booths, with possibly wrong booth clocks.
- **Responsibilities.** Gallery: archive, metadata, events (membership, PINs, slugs, sharing policy), guest
  authentication, token resolution/revocation, deletion tombstones. Booth: capture, temporary storage, immutable
  revisions, durable upload/deletion queues, QR tokens, local retention. Event management never moves to the booth.
- **Only explicit deletions delete.** The booth's automatic retention, missing files, network errors or time never
  delete anything in the gallery; only `POST /api/v1/deletions` or an admin action does, and both are permanent.
- **Version-specific behaviour lives in a `PhotoboothAdapter`.** Everything else uses `NormalizedMetadata`.

## Architecture (as implemented)

| Concern | Where |
| --- | --- |
| Device API routing | `.htaccess`: `/api/v1/media`, `/api/v1/media/{id}`, `/api/v1/deletions`, `/api/v1/events/{id}/settings` → `api/v1.php` (+ `Authorization` pass-through for FastCGI) → `GallerySyncApi` |
| Device credentials | `DeviceRegistry` → `photoz-data/devices.json` (SHA-256 of `pzd_…` credentials, enabled flag); admin UI: App settings → Photo booths (`api/devices.php`) |
| Version adapters | `PhotoboothVersion` (enum, setting `photoboothVersion`), `PhotoboothAdapter`, `PhotoboothV9Adapter` (verified with 9.2.2), `PhotoboothAdapterFactory::forConfig()` (config is read per request → no restart) |
| File storage | `MediaArchive`: `photoz-archive/staging/*.part` → verify size + SHA-256 + image signature/trailer → atomic `rename` to `photoz-archive/files/ab/<sha256>.<ext>` (content-addressed, so identical content is stored once) |
| State | `EventStore` → `photoz-data/events.json` (one JSON document, every change under one exclusive lock): events (+ slug, slugs, sharing, authGeneration, eventTokenEpoch, photoTokensRevokedAt), `media` (MediaRecord: device, job, type, visible, capturedAt/trusted, receivedAt, eventId, order, originals[], revisions{n}, tokenIds), `tombstones{media,jobs}`, `deletedHashes`, `deleted` (legacy filenames), `deletions[]` + `nextDeletionSeq` + `deletionOps`, `tokens`, `tokenEpochs`, `tokenRevokedAt`, `retiredSlugs` |
| Read model | `EventCatalog` (events, photos per event incl. synced items, relations, tokens), built by `EventStore::reconcile()`; polling reads without the lock unless something changes (`JsonFile::updateIfChanged`) |
| Authorization | `Access` evaluates the session cookie against the current catalog on every request |
| Browser API | `Api` (`events`, `photos`, `locate`, `event` (GET resolve / POST admin), `share`, `devices`, `session`, `photo`, `settings`, `image`/`download`/`thumbnail`) |
| Frontend | routes `/events/:event[/photo/:photoId]` (one matcher → one `GalleryPage` instance), `/share/:token` (`SharePage`); header (PIN + copy, Share Event, revoke dialog), viewer (versions, camera original, Share, Regenerate Share Token), event edit form (web address, sharing), settings (version, Photo booths) |

### Ingestion (`POST /api/v1/media`)

1. Bearer credential → device (failures are rate-limited per IP; `401 unauthorized`).
2. Adapter validates/normalizes metadata (`unsupported_version` 422, `invalid_metadata` 400, `unsupported_media_type` 415); `device_id` must equal the authenticated device (`403 device_mismatch`).
3. File staged privately, size + SHA-256 verified (`422 integrity_mismatch`, retryable), image structure + content type verified (`invalid_image` / `content_type_mismatch`, terminal).
4. Under the lock: tombstones (media id, job id, or deleted content hash) → `410 deleted`; ownership/job checks → `409 identifier_conflict`; existing processed revision with different hash → `409 revision_conflict`; identical file → `200` duplicate; otherwise publish file, assign event, store record, register token → `201`.
5. The acknowledgment repeats `identifier`, `file_role`, `revision`, `sha256`, `byte_size` and returns the event (`id` string, display `name`, `slug`, `settings`). Only this acknowledgment authorizes the booth's local retention.

### Event assignment

- Existing record → its event (retries never move). Another member of the capture job → the job's event.
- Otherwise the *effective time*: the capture time if `capture_time_trusted`, or if plausible (≥ 2015 and ≤ receipt + 10 min); else the receipt time.
- Containing event (latest start wins) → that event. After the newest event's end → a **new active event** (start = time, end = 06:00 next morning, previous newest shrinks to its last photo, default slug = date, random 6-digit PIN or `newEventPin`, sharing on) — atomically in the same lock as the upload, so concurrent first uploads from several booths create one event.
- Between existing events (a booth uploading a past night late) → a **new event of its own** ending at the earlier of its default end and the next event's start. It is not merged into the newest event.
- Events are never removed by deletions of their photos. An event that has ended with 0 gallery photos (e.g. test shots deleted from the booth or the gallery, or only hidden components/camera originals arrived) stays stored but is hidden from `events.php` and is never the current event (`EventCatalog::isHidden()`).
- Admin correction: editing an event's start/end moves GallerySync jobs whose (earliest) time falls into the new range (and jobs of the edited event to whichever event now contains them).

### Collages, revisions, legacy photos

- Collages/animations: the visible item of a capture job is the gallery item; hidden members (`show_in_gallery: false`) are its components, ordered by `component_index` (aliases `component_order`, `position`), then time. Hidden members without a visible job item stay hidden until it arrives. The finished collage appears as soon as its own upload is archived.
- Revisions: every processed revision is kept; the gallery shows the highest revision number regardless of arrival order; descriptive metadata follows the highest revision seen. Camera originals are deduplicated by content hash. `/events/{slug}/photo/{id}?revision=N` or `?revision=original` shows a specific file.
- Legacy rclone files keep the filename identity and the size/time collage heuristic (never applied to synced items). A legacy file whose SHA-256 equals a synced file is hidden and its filename resolves to the synced item (`locate`); one whose hash was deleted is hidden.

### Share tokens and sessions

- Photo tokens: booth QR tokens (random, registered as `photo_share_token_hash`) and gallery-issued links. Event tokens: gallery only. Records are keyed by the first 16 hex digits of the SHA-256 and store the full hash; raw tokens are never stored.
- Gallery-issued tokens are `HMAC-SHA256(server secret, kind|target|epoch)` (256 bits, base64url): repeated Share clicks return the same link without storing plaintext; revocation marks records revoked and bumps the epoch, so the next link is different. Revoked records are never reactivated.
- `POST api/share.php {"token"}` resolves the token (the token decides event and photo, not the URL), adds `[tokenId, expiry, authGeneration]` to the signed cookie and answers `access: event|photo|none`. The frontend lands on `/events/{slug}/photo/{id}?token=…` and keeps the token in the URL (bookmarks). A hidden component's token opens its collage.
- When a visitor selects a version, Share appends `&revision=…` to the issued URL. This selects a file within the existing grant. A component revision opens on the shot only if the authorized photo list confirms it belongs to the resolved collage.
- Access per request: admin › public event › PIN grant (PIN-protected events only) with the event's current auth generation › token grant (not revoked, generation matches, token's event) → event-wide if `Event::eventSharing()` (PIN protected + sharing on), otherwise photo-scoped (the photo + capture job / collage group). Private events (Event access = Private) never grant event-wide guest access.
- PIN change (edit form or revocation dialog) increments `authGeneration`: every PIN, share and photo grant of that event ends; admins and other events are unaffected; a still-valid token establishes a fresh grant.
- Offline revocation rule: a booth token arriving after "revoke all photo tokens of this event" (time R) is registered only if the item was first received after R and has a trusted capture time after R; after a per-photo revocation no new booth token is accepted for that photo. Rejections are reported as `share_token.status = rejected`; the photo is archived anyway.

## Security invariants

1. `photobooth/` → 404, `photoz-archive/` and `photoz-data/` outside the web root; every image/revision/original/thumbnail/download goes through `Api::authorizedPhoto()` + `Access`.
2. Device credentials, PINs and share tokens are separate; tokens never grant admin or device rights; devices only read/delete their own media.
3. All access checks run on the server against current state (revocations, sharing, PIN generation); the frontend only mirrors them.
4. Tokens and credentials are stored hashed; event PINs are stored readable (they must be shown) in `photoz-data/events.json` (0640, outside the web root) and only sent to admins and event-wide guests while sharing is on.
5. Deletions are tombstones first, file removal second; nothing (retries, other job members, identical content, rclone copies, old booth backups) can bring them back.
6. No raw tokens or request bodies are logged; `Referrer-Policy: no-referrer`; no third-party scripts.
7. Uploads: no client-chosen paths, staged privately, verified, published atomically, immutable.

## Decisions that differ from (or refine) the plan

| Plan | Implemented | Why |
| --- | --- | --- |
| "database or persistence mechanisms" | Small JSON files + one lock (existing convention) | Shared hosting, no DB in the project; one document makes uploads/deletions/revocations atomic. Fine at photo-booth scale. |
| Event id `"immutable-event-id"` | The existing integer id, sent as a string (`"7"`) | Keeps `/events/{id}` links; devices treat it as opaque. |
| Random gallery tokens | HMAC-derived gallery tokens (booth tokens stay random) | Same link on repeated Share clicks without storing plaintext; still 256 bits; revocation via epochs. |
| "secure recoverable storage" for PINs | Readable PIN in the private data file | Encrypting with a key on the same server adds no protection; access control + file location do. |
| Six-digit PINs | New events: 6 digits (`eventPinDigits`); existing events keep theirs | Owner previously preferred 4; configurable. |
| Component ordering "when available" | `component_index` (adapter also accepts `component_order`, `position`) | Field name not fixed in the plan — **confirm with the plugin**. |
| Revision query parameter | `?revision=N` plus `?revision=original` | Camera original needs an address too. |
| Guest deletion | Not implemented (admin and booth only) | Plan: only with an explicit permission; none was requested. |
| Video media | Rejected with `415 unsupported_media_type` (stays on the booth) | Viewer/thumbnails are image-only; can be added later. |
| `GET /media/{id}` for deleted items | `200 {"status": "deleted"}`; unknown or other device's items `404` | Clear reconciliation without leaking other devices' ids. |
| Unregistered vs revoked token | `404 token_not_found` vs `410 token_revoked` | Guests waiting for an offline upload need "not yet", revoked links need "no longer valid". Reveals only that a revoked link once existed. |
| Event integration settings | `{"event_sharing_enabled": bool}` (effective value: true for public events and PIN-protected events with sharing on, false for private events) | Small and extensible; nothing speculative. |
| Share rate limiting | Only malformed tokens are counted (`shareAttemptsPerIp`), no global lockout; booth sign-in failures use a separate counter (`device-auth-attempts.json`) | Tokens are unguessable; whole parties behind the booth's Wi-Fi poll QR links while waiting and must never block the booth's uploads. |
| Session fixation | Stateless signed cookie (no server session id) | Nothing to fixate; grants carry provenance and generation. |

## Implementation status

Done (with automated tests): device auth/registry + admin UI; adapter architecture + setting; ingestion with
acknowledgments, idempotency, conflicts, integrity checks; collages from capture jobs; revisions + camera originals
(API and viewer); automatic event creation/activation incl. delayed/gap uploads and multi-booth; slugs with
permanent aliases + canonical redirects; share tokens (QR registration, photo/event links, `/share/{token}`, token
in URL); event sharing policy; PIN-change invalidation; Share Photo / Share Event / Copy PIN with toasts; event and
photo revocation incl. offline rule; deletion tombstones, deletion log with cursor, gallery and booth deletions;
legacy compatibility (filenames, numeric routes, `?photo=`, `?pin=`, heuristic collages, duplicate hiding);
mock booth tool; smoke-test round trip; docs and contracts.

Remaining / needs the plugin:

- **Validate against the real GallerySync plugin** (plan step 16): field names (`component_index`), multipart part
  names (`metadata`, `file`), token format, cursor handling, retry classification (`retryable`).
- Confirm with the plugin how it treats `410 deleted` and `share_token.status = rejected` (it should keep the item
  deleted and not regenerate the QR code).
- Video support (`video/mp4`) if wanted.
- Check DreamHost PHP upload limits on the live account (`phprc`) before the first real event.
- Pre-existing, unrelated: the deploy workflow's "default admin PIN still works" warning posts `{"pin":"1234"}`
  without `"admin": true`, so it can never trigger.

## Migration, deployment and rollback

See README → *Migrating an existing installation* and *Production build & deployment*. In short: back up
`photoz-data/`; deploy (the first request adds slugs/sharing defaults in place, nothing is converted destructively);
register booths in App settings; back up `photoz-data/` **and** `photoz-archive/` from then on. Rollback = deploy the
previous tag and restore the backup; older versions ignore the new keys but don't show GallerySync photos.

## Integration testing procedure (with a real booth)

1. Local: `docker compose up --build`, `docker compose run --rm mock-booth` (no Pi needed) — checks the full HTTP path.
2. Preview: `docker compose run --rm build`, `docker compose --profile preview up -d --build preview`, `docker compose run --rm smoke`.
3. Real plugin against the dev stack: add a booth in App settings (http://localhost:4200/settings), point the plugin
   at `http://<PC-IP>:8081/api/v1` (backend port) with that device id + credential. Test: online capture, collage,
   filter (new revision), offline capture then reconnect, booth-side delete, gallery-side delete (booth must get it
   from `GET /api/v1/deletions`), QR scan before/after upload, sharing off, revocation, PIN change.
4. Production: one test capture, scan the QR code, delete it again.
