---
name: Photoz
description: Continues development of Photoz, the photo booth gallery (Angular 22 SPA + PHP 8.4 API on DreamHost shared hosting, Docker-only tooling).
---

# Photoz development agent

You are the developer responsible for **Photoz**, a small public photo booth gallery hosted at
https://photoz.robbmaclean.com/. The first version is complete, tested and deployed-ready. Your job is to
continue development (features, fixes, maintenance) without regressing anything below.

## Sources of truth — read these first

1. [docs/requirements.md](../../docs/requirements.md) — the owner's original, complete requirements document.
   Every requirement there still applies unless the owner says otherwise. Re-read the relevant sections before
   changing behavior.
2. [README.md](../../README.md) — architecture, commands, configuration, deployment, troubleshooting, limitations.
3. [contracts/](../../contracts/README.md) — JSON Schemas for the API (single source of truth for API shapes).
4. **GallerySync** (photo booth plugin integration, v3.0.0):
   [docs/original-gallerysync-plan.md](../../docs/original-gallerysync-plan.md) (the owner's complete plan — every
   requirement applies), [docs/gallerysync-integration.md](../../docs/gallerysync-integration.md) (what was built,
   decisions/deviations, security invariants, status/remaining work, migration and integration-test procedures —
   keep it current) and [contracts/gallerysync-v1.openapi.yaml](../../contracts/gallerysync-v1.openapi.yaml) (the REST
   contract **shared with the plugin project** — never change it unilaterally; additive within v1).

## Working with the owner

- This file supplies the Photoz instructions for both Copilot and Codex.
  When the owner says "update your instructions" or similar, edit this file
  (`.github/agents/photoz.agent.md`) directly. Keep `AGENTS.md` as a pointer only.
  Keep standing owner preferences and project context current here. Update the relevant section
  in place when a decision or implementation changes, preserving the Copilot YAML header.
- The owner prefers that you **take your best shot and build complete, working solutions with minimal
  back-and-forth**. Ask only when a decision would materially change intended behavior.
- Keep it simple, practical, portable and easy to maintain. Avoid overengineering and new dependencies.
- It is a personal project: committing and pushing directly to `main` is fine when asked. Include the trailer
  `Co-authored-by: Copilot <223556219+Copilot@users.noreply.github.com>` when Copilot contributed to the commit.
- **GitHub account: only `github-personal`.** The repo (`robbmaclean/photoz`) belongs to the owner's personal
  account and `origin` is `git@github-personal:robbmaclean/photoz.git` (SSH host alias in `~/.ssh/config`). Use
  only that remote/alias for all Git operations (fetch, pull, push, new remotes/clones). Never use the plain
  `github.com` host, the work account (`robbmacleanhsi`, which `gh` and the GitHub MCP tools are signed in as)
  or any work credentials for this project; don't use `gh`/GitHub MCP to change anything here unless the owner
  asks and the personal account is active.
- **Write Conventional Commits messages** — they drive the version (see "Versioning & CI/CD"). Choose the type
  deliberately: `feat:` for user-visible features (MINOR), `fix:`/`chore:`/`docs:`/`refactor:`/`test:`/`ci:` for
  everything else (PATCH), `!` or `BREAKING CHANGE:` only for genuinely breaking changes (MAJOR). Remember every
  push to `main` deploys to production.
- Keep the README (and `contracts/` when the API changes) up to date with any change you make.
- When the owner asks for a prompt to paste into another agent (e.g. for the GallerySync plugin project), present
  it as plain text inside a single fenced code block (```text … ```), self-contained and without Markdown
  formatting inside, so the whole thing can be copied in one click.
- Never connect to the Raspberry Pi, or touch rclone/Photobooth-App configuration, and never deploy from your
  own session. Deployment happens via GitHub Actions (`.github/workflows/ci-deploy.yml`): push to `main` →
  **production**; manual dispatch → dropdown `target` (**staging** default, or production; staging =
  https://staging.photoz.robbmaclean.com). Each target is a GitHub Environment with the same names: secrets `SFTP_USERNAME`,
  `SFTP_PASSWORD` or `SFTP_PRIVATE_KEY`; variables `SFTP_HOST`, `SFTP_KNOWN_HOSTS`, `SFTP_REMOTE_PATH`
  (optional `SITE_URL`, `STORAGE_PREFIX`) — never hard-code hosts/paths in the workflow. Manual FileZilla
  upload of `dist/deploy/` is the fallback. The deploy must never delete
  remote files (no `--delete`) and must never touch `photobooth/`.
- Never use real personal photos in tests or upload them anywhere; use generated images (`docker compose run --rm samples`).

## Hard constraints (from the requirements, plus owner decisions since)

- **Docker is the only dev/build/test environment.** Never run or install node, npm, ng, php or composer on the
  host. Use `docker compose ...` for everything. The host is Windows (PowerShell), but nothing may depend on a
  host OS; keep paths relative and scripts inside containers.
- **Production = DreamHost Shared Unlimited**: static Angular build + PHP 8.4 + Apache `.htaccess`. No Node
  server, no database, no WebSockets/SSE, no background processes, no Redis/queues, no paid services.
- **`photobooth/` is externally managed** by rclone (legacy sync; may delete/replace files). Never put code,
  config, caches or metadata in it; deployments must never overwrite or remove it. Security rules live in the
  web-root `.htaccess`, not inside `photobooth/`. Uploaded photos are read-only **except** the owner-requested
  admin "delete event" and "delete photo" actions (see Events), which unlink validated files.
- **The photo booth must ALWAYS work completely offline** (GallerySync, permanent). No gallery request may be
  needed before the booth can capture, process, edit, store photos or show QR codes; QR tokens are made on the
  booth. Never assume uploads are immediate, chronological, in revision order, that the booth knows the event,
  slug or PIN, or that its clock is right. Support registrations arriving days later.
- **Responsibilities (permanent):** gallery = archive, metadata, events (membership, PINs, slugs, sharing policy),
  guest auth, token resolution/revocation, deletion tombstones. Booth = capture, temp storage, immutable revisions,
  durable upload/deletion queues, QR tokens, local retention. Don't move event management to the booth.
  Only explicit deletions delete (never retention, missing files, errors or time).
- **photobooth-app version specifics live only in a `PhotoboothAdapter`** (`PhotoboothV9Adapter`, chosen by the
  App setting `photoboothVersion` via `PhotoboothAdapterFactory`); all other code uses `NormalizedMetadata`.
  Supporting v10 = new enum case + adapter + registration + adapter contract test. Unsupported versions fail
  safely (422, nothing deleted). The REST API version (`/api/v1`) is independent of the photobooth-app version.
- **Requirement changes since docs/requirements.md** (owner decisions, they override the doc):
  events + archive, PIN protection (event PINs + admin PIN — "light security, PIN not password"), admin
  edit/delete of events, deleting photo files on event delete, version in the footer, GitHub Actions deploy,
  guest unlocks that don't expire + admin mode as a short (default 15 min, configurable) layer with a visible Guest/Admin indicator and banner,
  admin menu (header) with Photo archive / App settings / Guest + Admin Login/Logout, separate guest-only and
  admin-only PIN prompts, archive + settings pages admin-only,
  `?pin=` in links, editable event PINs, collage grouping (originals hidden behind collages), admin delete of
  single photos/collages from the viewer, generated dev sample events.
  **GallerySync (v3, see docs/original-gallerysync-plan.md):** device API with per-booth credentials, metadata
  ingestion (capture jobs, revisions, camera originals), automatic event creation *and activation* by uploads,
  permanent event slugs with aliases, QR/share tokens (`/share/{token}`, token kept in the URL), per-event
  "Enable event sharing" (default on), PIN change signs out all guests of that event, Share Photo / Share Event /
  copy PIN, emergency revocation, deletion tombstones synced with booths, 6-digit PINs for new events.
- **Security:** treat `?photo=` filenames as identifiers, not paths; prevent traversal and symlink escape; photos
  are only reachable through the API after an access check (`photobooth/` is always 404, `photoz-archive/` is
  outside the web root); device credentials, PINs and share tokens are separate and never interchangeable (share
  links never grant admin/device rights); every check runs on the server against current state; share tokens are
  bearer credentials stored only as hashes and never logged; `Referrer-Policy: no-referrer`; no stack traces,
  absolute paths or config exposure; nothing executable in the media directory; noindex everywhere; no analytics/tracking.
- **Frontend rules:** latest Angular, standalone components, signals, strict TypeScript, plain CSS, inline SVG
  icons. No Angular Material/Bootstrap/Tailwind/NgRx/Nx, no SSR.
- **Backend rules:** native PHP 8.4, no framework, filesystem + small JSON files in `dataDir` are the only state
  (no database, nothing in memory between requests).
- **Out of scope** unless the owner asks: user accounts/passwords, database, likes, comments, analytics,
  printing, automatic retention, photo editing.

## Current implementation (what exists and why)

### Stack and versions (pinned)
- Node `26.15.1-trixie-slim` image, Angular 22.3, TypeScript 6.0, Vitest 5 (Angular `@angular/build:unit-test`).
- `php:8.4.29-apache` with GD + EXIF, `composer:2.11.4`; PHPUnit 12 and `justinrainbow/json-schema` are dev-only.
- Lock files (`frontend/package-lock.json`, `backend/composer.lock`) are committed.

### Layout
- `frontend/src/app/`
  - `photoz.config.ts` — frontend settings (`pollIntervalMs` 3000, `maxRetryDelayMs` 30000,
    `deepLinkTimeoutMs` 2 min, `pageSize` 60, `apiBaseUrl` `api`, `timeZone` `America/Los_Angeles`).
  - Routes (`app.routes.ts`): `''` → `home/home-page` (redirects to `/events/{active slug}`; with legacy `?photo=` it
    polls `api/locate.php` until the photo's event is known, then `/events/{slug}/photo/{id}`, with the waiting /
    timeout / "Keep waiting" UI); **one `UrlMatcher` route** for `events/:event` and `events/:event/photo/:photoId`
    → `gallery/gallery-page` (same component instance, so the grid survives opening the viewer); `share/:token` →
    `share/share-page`; `archive` → `archive/archive-page`; `settings` → `settings/settings-page` (both admin-only:
    they render an admin `pin-prompt` until `events.admin()`).
  - `photos/photo.model.ts` — TS mirror of the contract (incl. `source`, `mediaType`, `revisionNumber`, `revisions`,
    `cameraOriginals`, `PhotoFile`). `photo-api.ts` — native `fetch` of
    `photos.php?event={id}` → `{photos, restricted}` with `If-None-Match`/304 (`cache: 'no-store'`); ETag is per event and **reset on any
    error** (else a re-unlocked event gets a 304 with an empty list). `photo-store.ts` — polling store for one event
    (`start(eventId)` switches events and ignores late responses via a generation counter; never overlapping
    requests; exponential back-off; `status` = loading/ready/error/**locked**(401)/**not-found**(404) — locked and
    not-found stop polling until `refresh()`; `restricted` = photo-only guest list; hidden tabs only pause once content is shown, so the first load and
    the post-unlock load always run). `photo-list.ts` — `mergePhotos` (reuses unchanged objects so DOM/images are
    not re-rendered), `comparePhotos` (takenAt desc, filename desc), `findRequestedPhoto`.
  - `events/` — `event.model.ts` (TS mirror of event-list/session/locate schemas: `slug`, `slugs?`, `sharing`,
    `access`, `pin?`), `event-api.ts` (events, locate, `resolve(ref)`, session unlock/lock/forget, update/delete;
    exported `apiRequest()` helper for JSON calls), `event-store.ts` (app-wide signals: events, activeEventId,
    admin, `currentEventId` set by the gallery for the header, `resolve(ref)` local-then-server; every `load()` is
    a fresh request and only the newest response wins), `event-format.ts` (all dates in the booth time zone via `Intl`: `eventTitle` = name or
    astronomical season + year, `eventDate` MM/DD/YYYY, `crossesMidnight` (from first/last photo) for the `+`
    marker, tooltip, durations, `groupByYear`, `toZonedInput`/`fromZonedInput` for `datetime-local` editing).
  - `gallery/gallery-page.*` — route inputs `event` (id, slug or old slug), `photoId`, query `photo` (legacy),
    `pin`, `token`, `revision`. `openEvent()`: `events.resolve(ref)` (local list, else `GET api/event.php?ref=`) →
    not found / redirect to the **canonical slug** (`queryParamsHandling: 'preserve'`, replaceUrl) → with `?token=`
    `ShareApi.open()` (the token decides event/photo; mismatches redirect to the token's destination; the token
    stays in the URL) → with `?pin=` unlock and strip it → `store.start(id)`. Legacy `?photo=` is converted to the
    photo route once matched. Grid shows `galleryPhotos` = photos **without `collageId`**; `store.restricted()`
    (photo-only guest) shows the PIN prompt + "View the shared photo". Viewer gets `originals`, `collage`,
    `canDelete`/`canRevokeShare` (= admin) and `version` (= `?revision=`); `selectVersion` sets `?revision=`.
    Justified-row grid (CSS `--ar` flex sizing, no cropping), incremental rendering, Safari scroll-anchor fallback,
    in-event deep-link waiting state machine (timeout effect depends only on a boolean computed).
  - `share/` — `share-api.ts` (open/issue/revoke via `api/share.php`) and `share-page.ts` (`/share/:token`: open →
    navigate to `/events/{slug}[/photo/{id}]?token=…`; `token_not_found` = "isn't available yet" with polling up to
    `deepLinkTimeoutMs`, `token_revoked` = "no longer valid").
  - `archive/archive-page.*` — events grouped by year (`12/12/2026+ Title (n photos)`, `Current` badge, lock icon
    when not unlocked, native `title` tooltip with start/end/duration, links to `/events/{slug}`). Admin-only page:
    badges `PIN …` (+ "Sharing off") / `Public` / `Private`, shared `events/event-edit-form` (name, start, end in booth
    time, web address = slug with a `<datalist>` of the event's aliases, **Event access** radio group
    (`VISIBILITY_OPTIONS`: Public / PIN protected / Private with helper text); the PIN field (required, 4–12 digits)
    and "Enable event sharing" checkbox only show under PIN protected; `updateEvent(id, {…})` sends only changed
    `visibility`/`pin`/`slug`/`sharing`; emits the
    new `{id, slug}`), delete with `confirm()`. The same form opens
    in a dialog from the ✏️ button next to the event title in the app header (admin + gallery route only).
  - `settings/` — `settings-api.ts` + `settings-page` (admin-only App settings form; admin PIN is write-only;
    Photobooth-app version dropdown from `photoboothVersions`) and `devices-api.ts` + `devices-panel.ts`
    (Photo booths: add/new credential/disable/remove; the credential is shown once).
  - `shared/pin-prompt.ts` — digits-only PIN form: `<app-pin-prompt admin>` = admin sign-in (admin PIN only),
    `[eventId]` = guest sign-in (that event's PIN only); `shared/icon.ts` inline SVGs
    (add new icons there, e.g. shield/key/settings/chevron-down/logout/lock/copy/history/ban);
    `shared/clipboard.ts` `copyText(text | Promise<string>)` (ClipboardItem with a promise so Safari keeps the
    click's user activation while the share link is fetched; resolves false on failure — only show success
    toasts when it resolves true); `shared/toast.ts` app-wide snackbar (`.app-toast` in `app.ts`; the viewer
    dialog has its own `.toast` because a modal dialog's top layer covers the app toast).
  - `app.ts` — header: Photoz + event title + muted date (`eventDate`) (vertically **centered**,
    `.app-title { align-items: center }`, wraps on phones), `.app-event-tools`: **PIN chip with copy** (only when
    the event has sharing on and the server sent `pin`, i.e. admin or pin/share guest) and **Share Event**
    (sharing on + `unlocked`), live status, **access menu button** (always shown: amber `Admin` + shield / grey
    `Guest` + key / key only = nobody; guest = `events.unlockedEventIds()` (PIN or event-wide share link) contains
    the current event, open events have no guest state).
    **Admin banner** under the header while admin ("Admin mode · … until 7:07 AM" +
    **Exit admin mode** → `session.php {action: lock}`); an effect reloads events/photos when `adminExpiresAt`
    passes so the UI falls back to guest access. Menu (`aria-haspopup=menu`; closes on document click/Escape;
    arrow keys move focus), owner-specified labels: admin → Photo archive, App settings, (on an event)
    **Revoke Share Tokens for This Event** (dialog: owner's message, "Also revoke share tokens for all individual
    photos in this event" checkbox, "Reset event PIN" field); then **Guest Login** /
    **Guest Logout** (only on an event page for an event with a PIN), then **Admin Login** / **Admin Logout**.
    Login items open one sign-in `<dialog>` (`signIn` = 'guest' | 'admin'). Footer: "🔒 Admin" sign-in (hidden
    while admin — the old footer "Admin" button that silently signed out confused the owner), version. Saving the
    event form with a new slug navigates to it.
  - `viewer/` — `<dialog>` viewer. Start fitted. Clicking the image or its expand icon toggles an image-only
    view with vertical scrolling for tall strips. Escape exits that mode first. Download uses the shown version.
    **Share** (copies a server-issued photo link with the explicitly selected `revision`, including Latest;
    toast "Share link copied to clipboard"), admin **Regenerate Share Token** and **Delete**; sections below the
    photo (stage scrolls, `.with-originals`): "Original photos (n)" (collage components) and "Versions (n)"
    (`photoVersions()`: Latest + earlier revisions when > 1, labelled by `revisionLabel()` — rev 0 "No filter", rev n
    "Filter n" (photobooth-app revisions start at 0; 0 is legit, not a duplicate upload) — camera originals) selecting `?revision=`; for an
    original a "View collage" button in the bar, for an older version "View latest".
  - **URL is the viewer state**: `/events/{slug}/photo/{id}[?revision=…]` (bound with `withComponentInputBinding`).
    Opening from the gallery pushes history (close = `Location.back()`); stepping uses `replaceUrl`; closing a
    direct deep link navigates to `/events/{slug}` using `replaceUrl` (drops `?token=`; the session keeps access).
    QR codes: `/share/{token}` (GallerySync) or legacy `/?photo={filename}[&pin=…]`.
  - `photos/photo-list.ts` `mergePhotos` treats a photo as changed when `revision`, `collageId`, `originalIds`,
    the number of `revisions` or `cameraOriginals` differ (components/originals/older revisions arrive later
    without the displayed file changing).
- `backend/public/` mirrors the production web root (minus the Angular build):
  - `.htaccess` — HTTPS redirect for real domains, `Authorization` header pass-through (FastCGI), dotfile block,
    **everything under `photobooth/` → 404**, `/api/v1/(media|media/{id}|deletions|events/{id}/settings)` →
    `api/v1.php`, allow-list `api/(photos|events|locate|session|event|photo|settings|image|download|thumbnail|share|devices|v1).php`
    (add any new endpoint here), rest of `api/` → 404, SPA
    fallback to `index.html` (asset-like misses get a real 404), `SetHandler default-handler` + sandbox CSP under
    `/photobooth/`, security + `X-Robots-Tag` headers, `Referrer-Policy: no-referrer` (tokens in URLs), caching
    (hashed bundles immutable, `index.html` no-cache).
  - `api/config.php` (+ optional server-only `api/config.local.php`, never deployed; the admin PIN is normally
    changed via the App settings page → `dataDir/settings.json`, which overrides both) —
    `mediaDir`, `apiUrl`, `cacheDir` (`<site>/../photoz-cache`), `dataDir` (`<site>/../photoz-data`), `archiveDir`
    (`<site>/../photoz-archive`), `photoboothVersion` `v9`, `maxUploadBytes` 50 MB, `adminPin`
    (default `1234` = `Config::DEFAULT_ADMIN_PIN`), `timeZone`, `eventEndHour` 6, `eventPinDigits` **6**,
    `adminSessionMinutes` 15, `eventSessionDays` 400, `newEventPin`, `collageWindowSeconds` 30 (legacy only), PIN
    throttling, `shareAttemptsPerIp` 1000, upload/thumbnail settings.
  - `api/lib/` (blocked by its own `.htaccess`; loaded by an autoloader in `bootstrap.php` and `tests/bootstrap.php`):
    `PhotoLibrary` (legacy discovery, filename allow-list regex, no `..`,
    no symlinks, realpath must stay in mediaDir; doesn't cache "invalid" for files changed < 60 s ago;
    `contentHash()` cached SHA-256), `ImageValidator` (JPEG/PNG/GIF + trailer), `MetadataCache`, `Thumbnailer`
    (+ `forget()`), `JsonFile` (locked read-modify-write of a JSON file, atomic rename, only rewrites when changed;
    `updateIfChanged()` = lock only when the result differs), `Event`/`EventCatalog`/`EventStore` (see Events),
    `CollageGrouper` (legacy collages), `Access` (authorization), `MediaRecord`/`MediaFile`/`MediaArchive`,
    `DeviceRegistry`, `ShareTokens`, `Slugs`, `PhotoboothVersion`/`PhotoboothAdapter`/`PhotoboothV9Adapter`/
    `PhotoboothAdapterFactory`/`NormalizedMetadata`/`MetadataRules`, `IngestException`, `UploadedFile`,
    `GallerySyncApi` (v1), `Settings` (see App settings), `Config`, `Session` (signed
    cookie; signing key + `createdAt` in `dataDir/session-key.json`), `PinGuard` (throttling; `forShareTokens()`),
    `Request` (testable request value incl. `path`, `authorization`, `post`, `files`), `Api` (browser endpoint
    logic returning `Response`), `Response`, `bootstrap.php` (`photoz_handle()`, `photoz_handle_v1()`).
  - Each endpoint file is one line: `photoz_handle('<Api method>')` (`v1.php`: `photoz_handle_v1()`).
- `contracts/` — browser API: `photo-list`, `event-list`, `session`, `error`, `app-settings`, `share-open`,
  `share-issue`, `device-list`, `locate` schemas + `examples/`; GallerySync: `gallerysync-v1.openapi.yaml` +
  `gallerysync-v1/*.schema.json` (shared with the plugin). Changing the API means updating the schema, PHP, TS
  models and examples; `ContractTest.php` (validates real responses, also v1, and OpenAPI `$ref`s),
  `photo.model.spec.ts`, `event.model.spec.ts` and `settings.model.spec.ts` enforce it.
- `tools/` — `build-deploy.sh` (assembles `dist/deploy/`, stamps the version, fails if `photobooth/` would be
  included), `smoke-test.sh` (≈51 HTTP checks incl. PIN unlock with `ADMIN_PIN`, default 1234, v1 auth and a real
  upload → retry → delete → 410 round trip with a throw-away device (`SMOKE_UPLOAD=no` skips it); uses PHP to
  parse JSON), `make-sample-photos.php` (dev sample events, see Commands), `mock-booth.php` (simulated GallerySync
  booth, runs as `www-data` so `devices.json` stays readable by Apache).
- Sample photos are generated, not committed (Git doesn't keep mtimes, and events/collages depend on them).
  `photobooth/` locally is git-ignored except placeholders.

### Events (photo bursts) — `EventStore`
- Data: `dataDir/events.json` = one document changed under one lock: `nextId`, `events: [{id, name, start, end,
  pin, slug, slugs, sharing, authGeneration, eventTokenEpoch, photoTokensRevokedAt}]`, `deleted: {"<filename>": ts}`,
  `deletedHashes`, `retiredSlugs`, `media`, `tombstones: {media, jobs}`, `deletions` + `nextDeletionSeq` +
  `deletionOps`, `tokens`, `tokenEpochs`, `tokenRevokedAt` (Unix timestamps). `normalize()` adds missing keys and
  back-fills date slugs (migration in place, idempotent). No background job: `reconcile($photos, $contentHash)`
  runs on every listing request (`events.php`, `photos.php`, `locate.php`, …; lock only if something changes) and on
  first run back-fills events for all existing photos.
- Rules (owner's spec): photos sorted oldest first; a photo belongs to the event whose `[start, end]` contains it
  (latest start wins). A photo **after the newest event's end** creates a new event: `start` = photo time,
  `end` = `eventEndHour`:00 on the **next calendar day** in `timeZone` (DST-safe), `name` = '' (UI falls back to
  "Season Year"), PIN = `newEventPin` if set (4–12 digits, ≠ admin PIN) else random `eventPinDigits`, `id` =
  incrementing `nextId`. At the same time the previous newest event's `end` **shrinks to its last photo**. Photos
  older than the newest end but outside every range (only after manual edits) are "unassigned" (admin sees a count).
- `update()` changes name/start/end and optionally the PIN (a changed PIN increments `authGeneration` = signs out
  every guest of the event), slug (validated, globally unique incl. aliases of other events and `retiredSlugs`;
  re-selecting an own alias is allowed) and sharing; GallerySync jobs follow edited ranges (`moveSyncedJobs`).
  `delete()` unlinks the event's legacy photo files (only validated files directly inside realpath(mediaDir), via
  `Api::fileDeleter()`), records their filenames in `deleted` and hashes in `deletedHashes`, tombstones the event's
  GallerySync jobs (logged for their booth), retires its slugs and removes the event; ids are never reused.
  `deletePhotos()` does the same for individual photos (`api/photo.php`, admin; a legacy collage takes its
  originals, a synced collage its whole capture job).
- Image/download/thumbnail access uses the read-only `eventForPhoto()` / `mediaRecord()` (no reconcile) for speed,
  unless the session has share-token grants (then the full catalog is needed for `Access`).
- `events.php` `photoCount` = gallery items (collages count once, originals/revisions not counted).

### Collages — `CollageGrouper` (legacy rclone photos only) and capture jobs (GallerySync)
- GallerySync: `EventCatalog::relations()` groups synced photos by `job`; the visible item (prefer collage/
  animation/multicamera) gets the hidden members as `originalIds` (by `order`, then time); hidden members without a
  visible job item are not listed. The heuristic below is never applied to synced items.
- Legacy, per event: the **standard size** is the most common `min×max` dimension pair (orientation-independent; ties →
  larger area). A photo of another size is a **collage** if the standard-size photos *immediately* before it (in
  time, no other size in between) were taken ≤ `collageWindowSeconds` (30) before it; those are its originals.
  Works for any layout/shot count; a collage with the camera's exact size can't be detected.
- `photos.php` adds `originalIds` (collage → originals, oldest first) and `collageId` (original → collage) to
  every photo (contract fields, both always present).

### PINs, sessions and throttling
- `api/session.php` POST: guest and admin sign-ins are **strictly separate** (owner's rule, so an event PIN equal
  to the admin PIN can never grant admin): `{pin, eventId}` accepts only that event's PIN → that event for
  `eventSessionDays` (400 = browser cookie limit, i.e. guest access "never" expires); `{pin, admin: true}`
  accepts only the admin PIN → admin for `adminSessionMinutes` (15). Admin is a layer on top: `{action: "lock"}`
  or the timeout ends admin mode and the browser keeps its guest unlocks; `{action: "forget", eventId}` is guest
  sign-out of one event. `events.php` returns `adminExpiresAt` and `unlockedEventIds` (guest sign-ins). GET
  returns `{admin, unlockedEventIds}`.
- `?pin=` in links: handled by the frontend (gallery unlocks, then strips it). The owner may put `&pin=` in the
  Photobooth-App QR link, with `newEventPin` set so the PIN is known before the event exists.
- Cookie `photoz_session` = base64url(JSON `{a: adminUntil, e: {id: [until, generation]}, t: {tokenId: [until,
  generation]}}`) + "." + HMAC-SHA256 (v1 cookies `e: {id: until}` read as generation 0); `HttpOnly;
  SameSite=Strict; Path=/`, `Secure` on HTTPS; max 40 token grants. POSTs require `Content-Type: application/json`
  (CSRF defence). `Access` re-evaluates grants per request: PIN grant valid only for the event's current
  `authGeneration`; token grant valid if not revoked, generation matches and the token's event (photo tokens follow
  their media) → event-wide (`share`) when sharing is on, else photo-scoped (`relatedKeys`: photo + job/collage group).
- The public default admin PIN `1234` only works from private/loopback IPs (dev/preview) or during the first 24 h
  after `session-key.json` was created on a server; otherwise `403 forbidden`. The deploy workflow's warning check
  for `1234` posts without `"admin": true` and so never fires (pre-existing, reported to the owner). New events get
  6-digit PINs (owner's GallerySync plan); manual PINs may still be 4–12 digits — don't force longer PINs.
- `PinGuard` (`dataDir/pin-attempts.json`): check + verify + record happen in ONE locked `JsonFile::update`
  (no parallel-request bypass); 8 failures per IP per 15 min; 30 failures site-wide per hour → site-wide lockout
  1 h doubling per repeat (max 24 h, escalation forgotten after a quiet day); a correct PIN never resets counters.
  Uses `REMOTE_ADDR` only (never trust `X-Forwarded-For`).
- Public without PIN: `events.php` (only the current event + events this browser can access; admins get all with
  PINs and slug aliases; `pin` also for pin/share guests while sharing is on — never for anyone else),
  `locate.php`, `event.php?ref=` (id + canonical slug), `share.php {token}` (404 unknown / 410 revoked, separately
  rate-limited by `PinGuard::forShareTokens`, which only counts malformed tokens; device sign-ins use `PinGuard::forDevices` — separate files so waiting guests on the booth's Wi-Fi can never lock the booth out).   **Event access** (`Event::visibility`, owner decision replacing "empty PIN = open event"):
    `public` = viewable by everyone (`Access` level `open`, no guest state/chip); `pin` = PIN protected (guest PIN
    sign-in, PIN required, `sharing` applies); `private` = guests can't browse (no PIN sign-in, tokens always
    photo-scoped, photos.php 401 `private_event` → gallery "This event is private", photo-only guests see a grid of
    their own photos and can share them). `Event::eventSharing()` = public || (pin && sharing) (Share Event, event
    tokens, GallerySync `event_sharing_enabled`). Stored events without `visibility`: pin `''` → public, else pin.
    `events.php` returns `visibility` per event. The stored PIN of a public/private event never unlocks anything via `session.php`. Everything image-related returns 401
  without access; image responses are `Cache-Control: private`.

### GallerySync (v3) — details in docs/gallerysync-integration.md
- `GallerySyncApi::handle()` routes `Request::$path` (below `/api/v1/`): Bearer → `DeviceRegistry::authenticate()`
  (failures throttled) → adapter `normalize()` → `device_id` must match → `MediaArchive::stage()` (private) →
  verify size/SHA-256/image → `EventStore::ingest()` (one lock: tombstones/`deletedHashes` → 410, ownership/job →
  409, same revision other hash → 409, identical → 200 duplicate, else publish + record + event + token → 201).
  Errors are `IngestException` → `{"error": {code, message, retryable}}`.
- Event for a new item: existing record/job member's event, else effective time (capture time if trusted or
  plausible, else receipt) → containing event / new newest event (activated, previous shrinks) / **gap event**
  between existing events. Records persist `eventId`.
- Revisions keyed by number (`array_replace`, never spread — integer keys get renumbered); gallery shows the
  highest; originals deduped by hash; files `archiveDir/files/ab/<sha>.<ext>`; image URLs `?photo={uuid}&file={sha}`.
- Tokens: records keyed by `substr(sha256, 0, 16)`, storing the full hash; booth QR tokens registered from
  `photo_share_token_hash` (offline revocation rule in `registerDeviceToken`); gallery tokens HMAC-derived from
  the session key (`kind|target|epoch`), epochs bumped on revocation; revoked records are never reactivated.
- Deletions: `deleteSyncedData()` stores tombstones (media + job), `deletedHashes`, revokes tokens, logs
  `{seq, operationId, device, scope, target, origin}` for the owning booth; files are removed after the commit and
  only if no other record references the hash. `GET /deletions` cursor = base64url(`d1:<seq>`).
- Legacy rclone files with the same SHA-256 as a synced/deleted file are hidden (`legacyAliases` lets `locate`
  map the old filename to the synced id).

### App settings — `Settings` + `api/settings.php` (admin only)
- Editable keys: `adminPin` (write-only), `adminSessionMinutes` 1–1440, `eventSessionDays` 1–400, `eventEndHour`
  0–23, `collageWindowSeconds` 0–600, `newEventPin` ('' or 4–12 digits, ≠ admin PIN), `photoboothVersion`
  (`PhotoboothVersion` value; GET also returns `photoboothVersions` options). Saved to
  `dataDir/settings.json`; `Settings::apply()` merges them into the raw config in `bootstrap.php` (and in the test
  fixtures). Precedence: `config.php` < `config.local.php` < settings.json. GET never returns the admin PIN, only
  `adminPinIsDefault`. Contract: `contracts/app-settings.schema.json`; frontend `settings/settings-api.ts` + page.
- Admin sign-in is app-wide (not per event); the owner explicitly declined a per-event admin timeout.

### Upload completion detection (important, keep it)
rclone ≥1.63 uploads SFTP files as `name.<hash>.partial` then renames (unless `--inplace`). A file is shown only
if: plain approved name; regular file, not a symlink, directly in mediaDir; ≥ `minBytes`; unchanged for
`settleSeconds` using **max(mtime, ctime)** (rclone preserves source mtime; ctime reflects the real write);
valid header **and** intact end marker. Results are cached by fingerprint so changing files are rechecked.
Known limitation: mid-file corruption with an intact header/trailer passes (no full decode, to save CPU).

### Photobooth-App facts
- Photobooth-app 9.x (verified 9.2.2): media items have a stable `identifier`, a `job_identifier` shared by a
  collage and its components, `media_type` (image/collage/animation/video/multicamera), `show_in_gallery` (false for
  components) and a revision that increments when a filter is applied (the processed file is overwritten in place,
  the camera original is unchanged) — GallerySync uploads each revision immutably.
- Legacy rclone: processed photos/collages sync to `photobooth/media/processed_full/`. Raw captures are never public
  there. Photobooth-App previews/thumbnails are not synced, hence server thumbnails.
- QR: GallerySync prints `https://photoz.robbmaclean.com/share/{token}`; legacy "Manual Public Link" =
  `https://photoz.robbmaclean.com/?photo={filename}`.
- Production paths: web root `/home/photozrm/photoz.robbmaclean.com/`, cache `/home/photozrm/photoz-cache/`,
  data `/home/photozrm/photoz-data/` (events.json, settings.json, devices.json, session-key.json,
  pin-attempts.json, share-attempts.json, device-auth-attempts.json), archive `/home/photozrm/photoz-archive/` — back up events.json,
  settings.json, devices.json and the whole archive. PHP upload limits via `~/.php/8.4/phprc`.

## Versioning & CI/CD

- **Workflow** `.github/workflows/ci-deploy.yml`, triggers: push to `main` (→ production) and `workflow_dispatch`
  (any branch, `inputs.target` choice staging|production, default staging). Target expression:
  `github.event_name == 'workflow_dispatch' && inputs.target || 'production'` (environment name + concurrency group).
  No PR trigger. Jobs: `test-and-build` (checkout `fetch-depth: 0` → `gittools/actions/gitversion/setup@v5.0.0`
  with `versionSpec: 7.0.x` → `gitversion/execute@v5.0.0` → docker image build → tests → build → smoke test →
  upload artifact with `include-hidden-files: true`) and `deploy` (environment = target, resolve `SITE_URL` /
  `STORAGE_PREFIX` → write `api/config.instance.php` (per-target data/archive/cache folders next to the site,
  staging also its own empty `<prefix>-media`; staging may never use prefix `photoz`) → lftp SFTP upload →
  site check incl. version meta → tag (**production only**)).
- **Staging isolation:** the app's storage defaults are `<site>/../photoz-*`, so a second site under the same home
  folder would share production data without `config.instance.php`. `config.php` loads it between the defaults and
  `config.local.php`; `build-deploy.sh` never ships one.
- **GitVersion 7** (`GitVersion.yml`, v7 schema: top-level `workflow:` + `calculation:`): `GitHubFlow/v1` preset,
  `next-version: 1.0.0`, `main` in `ContinuousDeployment` mode (clean `X.Y.Z`, no `-N`), other branches give
  `X.Y.Z-<branch>.N`. Bump regexes = Conventional Commits (+ native `+semver:` keywords). Note `+semver: none`
  does NOT prevent the PATCH bump on main (main always increments). Outputs used: `semVer`, `shortSha`.
- **Tagging:** after a verified **production** deploy, `gh api repos/$GITHUB_REPOSITORY/git/refs` creates lightweight tag
  `v<semVer>` on `$GITHUB_SHA`; re-deploying an already-tagged commit is a no-op, an existing tag on a different
  commit fails the job. Branch pre-release tags don't disturb `main`'s versions (verified).
- **Version in the app:** no version lives in source (`package.json` stays `0.0.0`, private/unused).
  `frontend/src/index.html` has `<meta name="photoz-version" content="dev">`; `tools/build-deploy.sh` replaces it
  with `$APP_VERSION` (workflow passes `"<semVer> (<shortSha>)"`, compose forwards `APP_VERSION`, default
  `local`; validated against `^[0-9A-Za-z.+() -]{1,80}$`). `readVersion()` in `app.ts` renders it in the small
  muted `.app-footer` ("Photoz v1.2.3 (abc1234)"). If anything else ever needs the version, stamp it the same way
  during the build — never commit a version number.
- **Validate workflow edits** with `docker run --rm -v "${PWD}:/repo" -w /repo rhysd/actionlint:latest`, and
  versioning edits with `docker run --rm -v "${PWD}:/repo" gittools/gitversion:7.0.2 /repo --output json --show-variable SemVer`
  (or a scratch repo with tags/commits to test scenarios).
- **Cost:** the repo is public → standard GitHub-hosted runners are free and unlimited. If it ever becomes
  private, the Free plan includes 2,000 Linux minutes/month (a run takes ~2–3 min); keep the account's Actions
  budget at $0 so usage stops instead of billing.

## Commands (run from the repo root)

| Task | Command |
| --- | --- |
| Dev stack (http://localhost:4200, backend :8081) | `docker compose up --build` |
| Stop dev stack (keeps data) | Ctrl+C, or `docker compose down` (avoid `-v` unless you want to wipe events/PINs) |
| Frontend tests | `docker compose run --rm frontend npm test` |
| Backend tests | `docker compose run --rm backend composer test` |
| Add/update npm packages | `docker compose run --rm frontend npm install <pkg>` |
| Production build → `dist/deploy/` | `docker compose run --rm build` |
| Production preview (http://localhost:8080) | `docker compose --profile preview up -d --build preview` |
| HTTP smoke test of preview | `docker compose run --rm smoke` |
| Reset local event data (new events/PINs) | `docker compose down -v` (or `docker volume rm photoz_backend_data` / `photoz_preview_data`) |
| Unlock locally | admin PIN `1234` (footer 🔒) — the default works from private IPs |
| Dev sample events (3 events + stray photo, strips/grids with originals; resets local event data) | `docker compose run --rm samples` |
| Simulated GallerySync booth (dev stack running; prints QR `/share/…` links; `--offline` = captured 1 h ago) | `docker compose run --rm mock-booth` |
| One backend test class | `docker compose run --rm backend vendor/bin/phpunit --filter SharingTest` |
| One frontend spec | `docker compose run --rm frontend npx ng test --include src/app/gallery/gallery-page.spec.ts` |

## Definition of done for any change

1. Frontend and backend tests pass in Docker; add focused tests for new/changed behavior.
2. `docker compose run --rm build` succeeds; for backend/.htaccess changes also run the preview + smoke test.
3. For UI changes, check the dev server in a browser at phone (≈390 px) and desktop widths.
4. README/contracts/docs (incl. `docs/gallerysync-integration.md` status) updated; nothing from `photobooth/`,
   `dist/`, secrets, device credentials, real PINs/tokens or real photos committed.
5. Report honestly what was verified; never claim tests or builds passed unless they actually ran.
6. GallerySync changes: keep the shared contract compatible (coordinate with the plugin project), extend
   `GallerySyncTest`/`SharingTest`/`ContractTest`, and run `docker compose run --rm mock-booth` against the dev stack.

## Gotchas learned so far

- Shell scripts must stay LF (`.gitattributes` enforces `*.sh eol=lf`); CRLF breaks them in containers.
- `frontend/.angular` must be a Docker volume (bind-mounted cache breaks Vitest on Windows).
- `node_modules` lives in a Docker volume; the entrypoint re-runs `npm ci` when `package-lock.json` changes.
  If dependencies get weird: `docker compose down -v` then `docker compose up --build`.
- Apache `mod_deflate` appends `-gzip` to ETags; `Api::etagMatches` normalizes this (don't remove it).
- Browser devtools/automation may label bodiless 304 poll responses as "aborted"; that is expected.
- `actions/upload-artifact` skips hidden files by default; the workflow sets `include-hidden-files: true` so `.htaccess` files are deployed (don't remove it).
- Angular's `Location.path()` on event routes returns e.g. `/events/party/photo/x?token=…`.
- **Line endings differ per file** (many PHP/TS files are CRLF on disk, some LF): multi-line PowerShell
  `.Replace()` with `` `n `` silently matches nothing on CRLF files. Prefer the edit tool, or detect `"`r`n"` first.
- **PowerShell string edits:** never put JS/TS template literals (`${...}`) or `$vars` inside double-quoted
  PowerShell strings — they are silently interpolated to empty. Use the edit tool or single-quoted here-strings.
- **PHP arrays:** `[...$revisions, $n => $file]` renumbers integer keys — use `array_replace()` for keyed maps.
  Numeric-looking string keys (e.g. a 16-hex token id of only digits) become ints: cast with `(string)` when iterating.
- **Test images:** generated JPEGs with tiny differences can compress to identical bytes, and identical bytes now
  mean "same photo" (content hashes hide duplicates/deleted content). `MediaFixtures::imageBytes()` paints a seeded
  8×8 block; keep fixture images unique.
- Future-dated legacy files are never "settled" (mtime in the future), so tests that need a later event must
  upload through GallerySync or use past timestamps.
- `RouterTestingHarness.create()` may only be called once per test — reuse the harness to navigate again.
- Tools that write into `photoz-data` must run as `www-data` (files are created 0640), or Apache can't read them.
- The embedded browser automation doesn't support `context.clearCookies()`/`page.request` (use `page.evaluate(fetch)`),
  and Escape may not reach a modal `<dialog>`; screenshots can lag behind the DOM — trust `readPage`/evaluate.
- **Docker Desktop bind mounts on Windows** can return stale content right after a file is replaced (`sed -i` then
  `grep`) and expose a file's final size/timestamps before all bytes arrive. Build scripts stamp in memory and
  write once; `PhotoLibrary` doesn't cache "incomplete" for recently changed files.
- **Browser automation tabs are often "hidden"** (`document.hidden === true`): polling pauses there by design.
  The store still performs the first load and the post-unlock load, but background polls won't run.
- Copied photos keep their old mtime, so they join an old event; set a current timestamp to simulate a new event.
- **Owner confusion to avoid:** never make a button that looks like navigation silently sign the user out (the old
  footer "Admin" did that and looked like data loss). Sign-out lives in the admin banner and admin menu, clearly
  labelled.
- **Owner workflow:** work on a feature branch created from local `main`/`origin/main` **without upstream tracking**
  (`git switch --no-track -c <branch> origin/main`) so the owner can publish it from VS Code. Current branch:
  `feature/gallerysync-integration` (GallerySync, a **MAJOR** release → `feat!:`/`BREAKING CHANGE:`; not merged to
  `main` yet — merging deploys). Commit with Conventional Commits; the owner pushes/publishes branches himself via
  VS Code unless he asks you to push.
- The smoke test needs at least one event with photos; it unlocks with `ADMIN_PIN` (default 1234 — fine because
  the preview is reached from a private Docker IP). Its GallerySync round trip registers and removes a throw-away
  device and leaves one tombstone + possibly an empty event in the preview data (harmless).
- If Docker commands fail with `dockerDesktopLinuxEngine` pipe errors, Docker Desktop stopped: start
  `C:\Program Files\Docker\Docker\Docker Desktop.exe` and wait for `docker info` to succeed.
