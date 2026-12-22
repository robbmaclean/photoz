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

## Working with the owner

- The owner prefers that you **take your best shot and build complete, working solutions with minimal
  back-and-forth**. Ask only when a decision would materially change intended behavior.
- Keep it simple, practical, portable and easy to maintain. Avoid overengineering and new dependencies.
- It is a personal project: committing and pushing directly to `main` is fine when asked. Include the trailer
  `Co-authored-by: Copilot <223556219+Copilot@users.noreply.github.com>` in commits.
- **Write Conventional Commits messages** — they drive the version (see "Versioning & CI/CD"). Choose the type
  deliberately: `feat:` for user-visible features (MINOR), `fix:`/`chore:`/`docs:`/`refactor:`/`test:`/`ci:` for
  everything else (PATCH), `!` or `BREAKING CHANGE:` only for genuinely breaking changes (MAJOR). Remember every
  push to `main` deploys to production.
- Keep the README (and `contracts/` when the API changes) up to date with any change you make.
- Never connect to the Raspberry Pi, or touch rclone/Photobooth-App configuration, and never deploy from your
  own session. Deployment happens via GitHub Actions (`.github/workflows/ci-deploy.yml`) on push to `main` or
  manual dispatch, using
  `production` environment secrets (`SFTP_HOST`, `SFTP_USERNAME`, `SFTP_KNOWN_HOSTS`, `SFTP_PASSWORD` or
  `SFTP_PRIVATE_KEY`). Manual FileZilla upload of `dist/deploy/` is the fallback. The deploy must never delete
  remote files (no `--delete`) and must never touch `photobooth/`.
- Never use real personal photos in tests or upload them anywhere; use generated images (`docker compose run --rm samples`).

## Hard constraints (from the requirements, plus owner decisions since)

- **Docker is the only dev/build/test environment.** Never run or install node, npm, ng, php or composer on the
  host. Use `docker compose ...` for everything. The host is Windows (PowerShell), but nothing may depend on a
  host OS; keep paths relative and scripts inside containers.
- **Production = DreamHost Shared Unlimited**: static Angular build + PHP 8.4 + Apache `.htaccess`. No Node
  server, no database, no WebSockets/SSE, no background processes, no Redis/queues, no paid services.
- **`photobooth/` is externally managed** by Photobooth-App + rclone (may delete/replace files). Never put code,
  config, caches or metadata in it; deployments must never overwrite or remove it. Security rules live in the
  web-root `.htaccess`, not inside `photobooth/`. Uploaded photos are read-only **except** the owner-requested
  admin "delete event" and "delete photo" actions (see Events), which unlink validated files.
- **Requirement changes since docs/requirements.md** (owner decisions, they override the doc):
  events + archive, PIN protection (event PINs + admin PIN — "light security, PIN not password"), admin
  edit/delete of events, deleting photo files on event delete, version in the footer, GitHub Actions deploy,
  guest unlocks that don't expire + admin mode as a short (default 15 min, configurable) layer with a visible Guest/Admin indicator and banner,
  admin menu (header) with Photo archive / App settings / Guest + Admin Login/Logout, separate guest-only and
  admin-only PIN prompts, archive + settings pages admin-only,
  `?pin=` in links, editable event PINs, collage grouping (originals hidden behind collages), admin delete of
  single photos/collages from the viewer, generated dev sample events.
- **Security:** treat `?photo=` filenames as identifiers, not paths; prevent traversal and symlink escape; photos
  are only reachable through the API after a PIN unlock (`photobooth/` is always 404); no stack traces, absolute
  paths or config exposure; nothing executable in the media directory; noindex everywhere; no analytics/tracking.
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
  - Routes (`app.routes.ts`): `''` → `home/home-page` (redirects to `/events/{activeEventId}`; with `?photo=` it
    polls `api/locate.php` until the photo's event is known, then `/events/{id}?photo=…`, with the waiting /
    timeout / "Keep waiting" UI); `events/:id` → `gallery/gallery-page`; `archive` → `archive/archive-page`; `settings` → `settings/settings-page` (both admin-only:
    they render an admin `pin-prompt` until `events.admin()`).
  - `photos/photo.model.ts` — TS mirror of the contract. `photo-api.ts` — native `fetch` of
    `photos.php?event={id}` with `If-None-Match`/304 (`cache: 'no-store'`); ETag is per event and **reset on any
    error** (else a re-unlocked event gets a 304 with an empty list). `photo-store.ts` — polling store for one event
    (`start(eventId)` switches events and ignores late responses via a generation counter; never overlapping
    requests; exponential back-off; `status` = loading/ready/error/**locked**(401)/**not-found**(404) — locked and
    not-found stop polling until `refresh()`; hidden tabs only pause once content is shown, so the first load and
    the post-unlock load always run). `photo-list.ts` — `mergePhotos` (reuses unchanged objects so DOM/images are
    not re-rendered), `comparePhotos` (takenAt desc, filename desc), `findRequestedPhoto`.
  - `events/` — `event.model.ts` (TS mirror of event-list/session schemas), `event-api.ts` (events, locate,
    session unlock/lock, update/delete; JSON POSTs), `event-store.ts` (app-wide signals: events, activeEventId,
    admin, `currentEventId` set by the gallery for the header; every `load()` is a fresh request and only the
    newest response wins), `event-format.ts` (all dates in the booth time zone via `Intl`: `eventTitle` = name or
    astronomical season + year, `eventDate` MM/DD/YYYY, `crossesMidnight` (from first/last photo) for the `+`
    marker, tooltip, durations, `groupByYear`, `toZonedInput`/`fromZonedInput` for `datetime-local` editing).
  - `gallery/gallery-page.*` — route inputs `id`, `photo`, `pin`. With `?pin=` it first calls `unlock(pin, id)`
    (errors ignored → PIN prompt), strips `pin` from the URL (`replaceUrl`), then starts the store. Sets the page
    title and `currentEventId`; shows `shared/pin-prompt` when locked, "doesn't exist" when not-found. The grid
    shows `galleryPhotos` = photos **without `collageId`** (originals hidden); prev/next use that list. Viewer gets
    `originals` (for a collage), `collage` (for an original) and `canDelete` (= admin); `openPhoto` pushes history
    (collage ⇄ original), `deletePhoto` confirms, calls `api/photo.php`, closes the viewer and refreshes.
    Justified-row grid (CSS `--ar` flex sizing, no cropping), incremental rendering, Safari scroll-anchor fallback,
    in-event deep-link waiting state machine (timeout effect depends only on a boolean computed).
  - `archive/archive-page.*` — events grouped by year (`12/12/2026+ Title (n photos)`, `Current` badge, lock icon
    when not unlocked, native `title` tooltip with start/end/duration). Admin-only page: PIN shown ("No PIN" for
    open events), shared `events/event-edit-form` (name, start, end in booth time, PIN 4–12 digits or empty = open
    event; `updateEvent` pin `undefined` = unchanged, `''` = remove), delete with `confirm()`. The same form opens
    in a dialog from the ✏️ button next to the event title in the app header (admin + gallery route only).
  - `settings/` — `settings-api.ts` + `settings-page` (admin-only App settings form; admin PIN is write-only).
  - `shared/pin-prompt.ts` — digits-only PIN form: `<app-pin-prompt admin>` = admin sign-in (admin PIN only),
    `[eventId]` = guest sign-in (that event's PIN only); `shared/icon.ts` inline SVGs
    (add new icons there, e.g. shield/key/settings/chevron-down/logout/lock).
  - `app.ts` — header: Photoz + event title (vertically **centered**, `.app-title { align-items: center }`), live
    status, **access menu button** (always shown: amber `Admin` + shield / grey `Guest` + key / key only = nobody;
    guest = `events.unlockedEventIds()` contains the current event, open events have no guest state).
    **Admin banner** under the header while admin ("Admin mode · … until 7:07 AM" +
    **Exit admin mode** → `session.php {action: lock}`); an effect reloads events/photos when `adminExpiresAt`
    passes so the UI falls back to guest access. Menu (`aria-haspopup=menu`; closes on document click/Escape;
    arrow keys move focus), owner-specified labels: admin → Photo archive, App settings; then **Guest Login** /
    **Guest Logout** (only on an event page for an event with a PIN), then **Admin Login** / **Admin Logout**.
    Login items open one sign-in `<dialog>` (`signIn` = 'guest' | 'admin'). Footer: "🔒 Admin" sign-in (hidden
    while admin — the old footer "Admin" button that silently signed out confused the owner), version.
  - `viewer/` — `<dialog>` viewer, Download, Share, admin **Delete**; for a collage the stage scrolls
    (`.with-originals`): collage sized to leave a peek, then an "Original photos (n)" grid (open + download);
    for an original a "View collage" button in the bar.
  - **URL is the viewer state**: `/events/{id}?photo={id}` (bound with `withComponentInputBinding`). Opening from
    the gallery pushes history (close = `Location.back()`); stepping uses `replaceUrl`; closing a direct deep link
    navigates without `photo` using `replaceUrl`. Share links / QR use `/?photo={filename}[&pin=…]`; `home-page`
    forwards `pin` to the event route.
  - `photos/photo-list.ts` `mergePhotos` treats a photo as changed when `revision`, `collageId` or `originalIds`
    differ (originals are uploaded before their collage, so `collageId` appears later without a new revision).
- `backend/public/` mirrors the production web root (minus the Angular build):
  - `.htaccess` — HTTPS redirect for real domains, dotfile block, **everything under `photobooth/` → 404**,
    allow-list `api/(photos|events|locate|session|event|photo|settings|image|download|thumbnail).php` (add any
    new endpoint here), rest of `api/` → 404, SPA
    fallback to `index.html` (asset-like misses get a real 404), `SetHandler default-handler` + sandbox CSP under
    `/photobooth/`, security + `X-Robots-Tag` headers, caching (hashed bundles immutable, `index.html` no-cache).
  - `api/config.php` (+ optional server-only `api/config.local.php`, never deployed; the admin PIN is normally
    changed via the App settings page → `dataDir/settings.json`, which overrides both) —
    `mediaDir`, `apiUrl`, `cacheDir` (`<site>/../photoz-cache`), `dataDir` (`<site>/../photoz-data`), `adminPin`
    (default `1234` = `Config::DEFAULT_ADMIN_PIN`), `timeZone`, `eventEndHour` 6, `eventPinDigits` 4,
    `adminSessionMinutes` 15, `eventSessionDays` 400, `newEventPin`, `collageWindowSeconds` 30, PIN throttling, upload/thumbnail settings.
  - `api/lib/` (blocked by its own `.htaccess`): `PhotoLibrary` (discovery, filename allow-list regex, no `..`,
    no symlinks, realpath must stay in mediaDir; doesn't cache "invalid" for files changed < 60 s ago),
    `ImageValidator`, `MetadataCache`, `Thumbnailer`, `JsonFile` (locked read-modify-write of a JSON file, atomic
    rename, only rewrites when changed), `Event`/`EventCatalog`/`EventStore` (see Events), `CollageGrouper` (see Collages),
    `Settings` (see App settings), `Config`, `Session` (signed
    cookie; signing key + `createdAt` in `dataDir/session-key.json`), `PinGuard` (throttling), `Request` (testable
    request value), `Api` (endpoint logic returning `Response`), `Response`, `bootstrap.php` (`photoz_handle()`).
  - Each endpoint file is one line: `photoz_handle('<Api method>')`.
- `contracts/` — `photo-list`, `event-list`, `session`, `error`, `app-settings` schemas + `examples/`. Changing the API means
  updating the schema, PHP (`Photo::toApi` / `Api`), TS models and examples; `ContractTest.php`,
  `photo.model.spec.ts` and `event.model.spec.ts` enforce it.
- `tools/` — `build-deploy.sh` (assembles `dist/deploy/`, stamps the version, fails if `photobooth/` would be
  included), `smoke-test.sh` (≈36 HTTP checks incl. PIN unlock with `ADMIN_PIN`, default 1234; uses PHP to parse
  JSON), `make-sample-photos.php` (dev sample events, see Commands).
- Sample photos are generated, not committed (Git doesn't keep mtimes, and events/collages depend on them).
  `photobooth/` locally is git-ignored except placeholders.

### Events (photo bursts) — `EventStore`
- Data: `dataDir/events.json` = `{"nextId", "events": [{id, name, start, end, pin}], "deleted": {"<filename>": ts}}`
  (Unix timestamps). No background job: `reconcile($photos)` runs under the file lock on every listing request
  (`events.php`, `photos.php`, `locate.php`) and on first run back-fills events for all existing photos.
- Rules (owner's spec): photos sorted oldest first; a photo belongs to the event whose `[start, end]` contains it
  (latest start wins). A photo **after the newest event's end** creates a new event: `start` = photo time,
  `end` = `eventEndHour`:00 on the **next calendar day** in `timeZone` (DST-safe), `name` = '' (UI falls back to
  "Season Year"), PIN = `newEventPin` if set (4–12 digits, ≠ admin PIN) else random `eventPinDigits`, `id` =
  incrementing `nextId`. At the same time the previous newest event's `end` **shrinks to its last photo**. Photos
  older than the newest end but outside every range (only after manual edits) are "unassigned" (admin sees a count).
- `update()` changes name/start/end and optionally the PIN. `delete()` unlinks the event's photo files (only
  validated files directly inside realpath(mediaDir), via `Api::fileDeleter()`), records their filenames in
  `deleted` (re-uploads by sync stay hidden and never start events) and removes the event; ids are never reused.
  `deletePhotos()` does the same for individual photos (`api/photo.php`, admin; a collage takes its originals).
- Image/download/thumbnail access uses the read-only `eventForPhoto()` (no reconcile) for speed.
- `events.php` `photoCount` = gallery items (collages count once, originals not counted).

### Collages — `CollageGrouper` (generic, owner's rule)
- Per event: the **standard size** is the most common `min×max` dimension pair (orientation-independent; ties →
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
- Cookie `photoz_session` = base64url(JSON `{a: adminUntil, e: {id: until}}`) + "." + HMAC-SHA256; `HttpOnly;
  SameSite=Strict; Path=/`, `Secure` on HTTPS. POSTs require `Content-Type: application/json` (CSRF defence).
- The public default admin PIN `1234` only works from private/loopback IPs (dev/preview) or during the first 24 h
  after `session-key.json` was created on a server; otherwise `403 forbidden`. The deploy workflow warns (doesn't
  fail) if `1234` still unlocks the live site. The owner wants 4-digit PINs ("not super secure"): don't force
  longer PINs.
- `PinGuard` (`dataDir/pin-attempts.json`): check + verify + record happen in ONE locked `JsonFile::update`
  (no parallel-request bypass); 8 failures per IP per 15 min; 30 failures site-wide per hour → site-wide lockout
  1 h doubling per repeat (max 24 h, escalation forgotten after a quiet day); a correct PIN never resets counters.
  Uses `REMOTE_ADDR` only (never trust `X-Forwarded-For`).
- Public without PIN: `events.php` (only the current event + events this browser unlocked; admins get all with
  PINs), `locate.php` (event id of a filename). **Open events** (pin `''`, set by an admin clearing the PIN) are
  viewable by everyone: `Api::canView()` = pin empty or session unlock; `events.php` returns `open` per event and
  the header shows no Guest chip for them. An empty PIN never unlocks anything via `session.php`. Everything image-related returns 401 until unlocked; image
  responses are `Cache-Control: private`.

### App settings — `Settings` + `api/settings.php` (admin only)
- Editable keys: `adminPin` (write-only), `adminSessionMinutes` 1–1440, `eventSessionDays` 1–400, `eventEndHour`
  0–23, `collageWindowSeconds` 0–600, `newEventPin` ('' or 4–12 digits, ≠ admin PIN). Saved to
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
- Processed photos/collages sync to `photobooth/media/processed_full/`. Raw captures (`camera_original`,
  `unprocessed_original`) are never public. Photobooth-App previews/thumbnails are not synced, hence server thumbnails.
- QR "Manual Public Link" = `https://photoz.robbmaclean.com/?photo={filename}`.
- Production paths: web root `/home/photozrm/photoz.robbmaclean.com/`, cache `/home/photozrm/photoz-cache/`,
  data `/home/photozrm/photoz-data/` (events.json, settings.json, session-key.json, pin-attempts.json — back up
  events.json and settings.json).

## Versioning & CI/CD

- **Workflow** `.github/workflows/ci-deploy.yml`, triggers: push to `main` and `workflow_dispatch` (any branch).
  No PR trigger. Jobs: `test-and-build` (checkout `fetch-depth: 0` → `gittools/actions/gitversion/setup@v5.0.0`
  with `versionSpec: 7.0.x` → `gitversion/execute@v5.0.0` → docker image build → tests → build → smoke test →
  upload artifact with `include-hidden-files: true`) and `deploy` (environment `production`,
  `permissions: contents: write`, lftp SFTP upload, live-site check incl. version meta, then tag).
- **GitVersion 7** (`GitVersion.yml`, v7 schema: top-level `workflow:` + `calculation:`): `GitHubFlow/v1` preset,
  `next-version: 1.0.0`, `main` in `ContinuousDeployment` mode (clean `X.Y.Z`, no `-N`), other branches give
  `X.Y.Z-<branch>.N`. Bump regexes = Conventional Commits (+ native `+semver:` keywords). Note `+semver: none`
  does NOT prevent the PATCH bump on main (main always increments). Outputs used: `semVer`, `shortSha`.
- **Tagging:** after a verified deploy, `gh api repos/$GITHUB_REPOSITORY/git/refs` creates lightweight tag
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

## Definition of done for any change

1. Frontend and backend tests pass in Docker; add focused tests for new/changed behavior.
2. `docker compose run --rm build` succeeds; for backend/.htaccess changes also run the preview + smoke test.
3. For UI changes, check the dev server in a browser at phone (≈390 px) and desktop widths.
4. README/contracts updated; nothing from `photobooth/`, `dist/`, secrets or real photos committed.
5. Report honestly what was verified; never claim tests or builds passed unless they actually ran.

## Gotchas learned so far

- Shell scripts must stay LF (`.gitattributes` enforces `*.sh eol=lf`); CRLF breaks them in containers.
- `frontend/.angular` must be a Docker volume (bind-mounted cache breaks Vitest on Windows).
- `node_modules` lives in a Docker volume; the entrypoint re-runs `npm ci` when `package-lock.json` changes.
  If dependencies get weird: `docker compose down -v` then `docker compose up --build`.
- Apache `mod_deflate` appends `-gzip` to ETags; `Api::etagMatches` normalizes this (don't remove it).
- Browser devtools/automation may label bodiless 304 poll responses as "aborted"; that is expected.
- `actions/upload-artifact` skips hidden files by default; the workflow sets `include-hidden-files: true` so `.htaccess` files are deployed (don't remove it).
- Angular's `Location.path()` on event routes returns e.g. `/events/1?photo=x`.
- **PowerShell string edits:** never put JS/TS template literals (`${...}`) or `$vars` inside double-quoted
  PowerShell strings — they are silently interpolated to empty. Use the edit tool or single-quoted here-strings.
- **Docker Desktop bind mounts on Windows** can return stale content right after a file is replaced (`sed -i` then
  `grep`) and expose a file's final size/timestamps before all bytes arrive. Build scripts stamp in memory and
  write once; `PhotoLibrary` doesn't cache "incomplete" for recently changed files.
- **Browser automation tabs are often "hidden"** (`document.hidden === true`): polling pauses there by design.
  The store still performs the first load and the post-unlock load, but background polls won't run.
- Copied photos keep their old mtime, so they join an old event; set a current timestamp to simulate a new event.
- **Owner confusion to avoid:** never make a button that looks like navigation silently sign the user out (the old
  footer "Admin" did that and looked like data loss). Sign-out lives in the admin banner and admin menu, clearly
  labelled.
- **Owner workflow:** work on a feature branch (currently `feature/events`, not merged to `main` yet — merging
  deploys a MINOR bump since commits are `feat:`). Commit with Conventional Commits; the owner pushes/publishes
  branches himself via VS Code unless he asks you to push.
- The smoke test needs at least one event with photos; it unlocks with `ADMIN_PIN` (default 1234 — fine because
  the preview is reached from a private Docker IP).
- If Docker commands fail with `dockerDesktopLinuxEngine` pipe errors, Docker Desktop stopped: start
  `C:\Program Files\Docker\Docker\Docker Desktop.exe` and wait for `docker info` to succeed.
