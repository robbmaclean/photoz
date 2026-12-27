# Photoz

A small, mobile-friendly photo booth gallery for **https://photoz.robbmaclean.com/**.

Photo booths running Photobooth-App 9.x upload to Photoz on DreamHost — either with the **GallerySync** plugin
(HTTPS REST API with full metadata: capture jobs, revisions, deletions, QR share tokens) or, for older setups,
with rclone/SFTP into `photobooth/media/processed_full/`. Photoz groups photos into **events** (one per
photo-booth night, created automatically), shows the current event newest first, updates live without a browser
refresh, opens full-size photos with **Download** and **Share** buttons, and opens the right photo directly from
the booth's QR code (`/share/{token}`, or the older `/?photo={filename}`) — waiting for it if the upload hasn't
finished yet. Older events are in the **Photo archive** (admin menu).

> **PIN-protected gallery:** photos are only visible after entering the event's PIN, opening a share link/QR code,
> or the admin PIN. Images are never served directly from `photobooth/` or the archive. `robots.txt`, `noindex`
> meta/headers ask search engines not to index the site.
>
> **GallerySync:** the shared REST API contract is [contracts/gallerysync-v1.openapi.yaml](contracts/gallerysync-v1.openapi.yaml);
> design decisions, status, security invariants and the migration/integration procedure are in
> [docs/gallerysync-integration.md](docs/gallerysync-integration.md); the owner's plan is
> [docs/original-gallerysync-plan.md](docs/original-gallerysync-plan.md).

## Quick reference

| Task | Command |
|---|---|
| Start development | `docker compose up --build` → http://localhost:4200/ |
| Run tests | `docker compose run --rm frontend npm test` and `docker compose run --rm backend composer test` |
| Production build | `docker compose run --rm build` → **`dist/deploy/`** |
| Production preview + check | `docker compose --profile preview up -d preview`, then `docker compose run --rm smoke` |
| Simulate a GallerySync booth | `docker compose run --rm mock-booth` (dev stack running) → prints QR share links |

### Deploying to DreamHost

**Automatically:** every push to `main` runs tests, builds and deploys via GitHub Actions — see
[Automated deployment](#automated-deployment-github-actions). **Manually** (fallback):

1. Run the production build.
2. In FileZilla, turn on **Server → Force showing hidden files** (so `.htaccess` uploads).
3. Upload the *contents* of `dist/deploy/` to `/home/photozrm/photoz.robbmaclean.com/`. Overwrite when asked,
   but never delete or sync remote files.
4. Check that `https://photoz.robbmaclean.com/photobooth/` returns 404 and `/api/events.php` returns JSON.
5. GallerySync booths: admin menu → **App settings → Photo booths → Add photo booth**, then enter the device id
   and credential in the plugin. (rclone booths: Manual Public Link `https://photoz.robbmaclean.com/?photo={filename}`.)

See [Production build & deployment](#production-build--deployment) for details.

### Events & PINs cheatsheet

| What | How |
| --- | --- |
| Event | One photo-booth "burst". A photo taken after the newest event's **end** starts a new event automatically (no setup on the booth): start = that photo, end = **6:00 AM Pacific the next morning**, empty name, random **6-digit** PIN (or `newEventPin`), next id, web address = the date (`/events/2026-12-22`, `-2` if taken), event sharing **on**. GallerySync uploads get the event in their archival acknowledgment. |
| Previous event | Shrinks automatically to end at its last photo when a new event starts. |
| Late uploads | A booth that was offline uploads later: photos join the event their capture time belongs to; if that falls between two events they get an event of their own (never silently the newest one). All photos of one capture job (collage + shots + revisions) stay in one event. |
| Default page | `/` → the newest event (`/events/{slug}`), skipping ended events without photos. Header shows the name (or the season fallback e.g. `Fall 2026`) and the date. |
| Empty events | An event that has **ended with 0 photos** (all of its photos were deleted) is kept in `events.json` but hidden everywhere (archive, event list, default page). A later photo in its time range makes it reappear. |
| Web addresses | `/events/{slug}`, `/events/{slug}/photo/{id}` (`?revision=1` or `?revision=original` for other versions). Old addresses keep working: `/events/{id}`, earlier slugs and `/?photo={filename}` redirect to the current address. |
| QR codes | GallerySync booths print `/share/{token}` (made offline on the booth). It waits for the upload, signs the guest in according to the event's sharing setting and lands on `/events/{slug}/photo/{id}?token=…` (the token stays so a bookmark works without the PIN). rclone booths: `/?photo={filename}`, optionally `&pin={event PIN}` (removed from the address bar after use). |
| Share links | Viewer **Share** copies a photo link (works even with sharing off: then it shows only that photo). Header **Share Event** copies an event link (only while sharing is on). Repeated clicks give the same link until it is revoked. |
| Event sharing | Per PIN-protected event (edit form, default on; public events can always be shared, private events never). **On:** share links and QR codes sign guests in to the whole event; guests see the PIN (with a copy button) and **Share Event**. **Off:** share links only show the shared photo (and its originals/versions); the rest asks for the PIN; the PIN is never sent to non-admins. Turning it off doesn't revoke links — turning it on again restores them. |
| Collages | GallerySync: from the capture job (the finished collage is shown; its shots and camera originals are under it, in shot order). rclone photos: a photo whose size differs from the event's usual size, uploaded ≤ 30 s after same-size shots, is a collage. |
| Full screen | The detail page opens with the whole image in view. Click or tap the loaded image or its upper-right expand icon to enlarge it. Scroll down to see the rest of a tall strip. Tap the exit icon or the image, or press Escape, to return to the details. |
| Versions | **No filter** is revision 0. Each filter adds a numbered revision. Select a thumbnail to pin that revision or camera original in the URL. **Share** copies a link that opens the selection, even if a newer filter arrives later. The **×** on the selected thumbnail clears the selection and follows the latest version again. |
| Archive (admin) | Admin menu → **Photo archive** → events by year: `12/12/2026+ Name (n photos)`; `+` = went past midnight; hover = start/end/duration; badges **PIN 123456** (+ "Sharing off"), **Public** or **Private**. |
| Access menu | The key/badge button in the header shows 🔑 (nobody), **Guest** (this event: PIN or share link) or **Admin**. Its menu offers **Guest Login/Logout** (PIN-protected events) and **Admin Login/Logout**; admins also get **Photo archive**, **App settings** and (on an event) **Revoke Share Tokens for This Event**. |
| Guest vs admin PIN | Separate prompts: guest prompts (gallery, **Guest Login**, `?pin=`) accept only the event's PIN; admin prompts (**Admin Login**, footer **🔒 Admin**, archive/settings) accept only the admin PIN. |
| Event PIN | Unlocks one event in that browser for good (400 days, the browser maximum). **Changing it signs out every guest of that event** (PIN, share-link and photo-link sign-ins); valid share links work again right away. |
| Revoke share links | Emergency: admin menu → **Revoke Share Tokens for This Event** (all event links; optionally all photo links/QR codes of the event; optionally a new PIN). Viewer → **Regenerate Share Token** (admin) revokes one photo's links and QR code. Revoked links never come back. |
| Event access | Per event (edit form → **Event access**, new events are **PIN protected**). **Public:** anyone with the link sees every photo, no PIN. **PIN protected:** guests need the event PIN (6 digits for new events, required while this option is selected); QR codes/photo links still show their photo without it, and **Enable event sharing** decides whether they unlock the whole event. **Private:** guests can't browse the event at all (no PIN prompt, no Guest Login); QR codes/photo links show only their own photos, which they can share with their own links; only admins see the whole event. Switching away from PIN protected keeps the stored PIN, and switching back restores earlier PIN sign-ins. Events that had an empty PIN before this setting existed are **Public**. |
| Edit the event in view | As admin, the ✏️ next to the event name in the header opens the same edit form as the archive (name, start/end, web address, event access, PIN, event sharing). |
| Admin PIN | Default **`1234`** — works locally, but on the server only for the first 24 h: set your own (App settings)! Header menu → **Admin Login** (or footer **🔒 Admin**) to sign in. Unlocks everything, shows each event's PIN, enables ✏️ edit, 🗑️ delete event, and **Delete** in the photo viewer. A banner shows admin mode with **Exit admin mode**; it also ends after **15 minutes** (configurable). Either way you drop back to your guest access. |

| App settings (admin) | Admin sign-in duration, guest access duration, new-event end hour, PIN for new events, collage window (rclone only), **Photobooth-app version**, change admin PIN, **Photo booths** (GallerySync device credentials). Saved on the server and used immediately. |
| Photo booths | App settings → **Add photo booth** shows a device id + credential **once**; enter both in the GallerySync plugin. **New credential** / **Disable** / remove stop the old credential immediately. |
| Change admin PIN | Admin menu → **App settings** → Change admin PIN (or `api/config.local.php`: `<?php return ['adminPin' => '4826'];`). |
| Known PIN for new events | **App settings** → PIN for new events, so an rclone QR link's `&pin=` works from the first photo. |
| Delete event / photo | Deletes the files from the server (a collage takes its whole capture job with it, including versions and originals) and revokes their share links. Deletions are permanent tombstones: the booth is told (GallerySync) and neither retries, old booth backups nor rclone copies bring them back. Cannot be undone. |
| Booth deletions | Deleting on the booth (GallerySync) deletes in the gallery too. The booth's automatic cleanup of archived photos never deletes anything online. |
| Event data | `/home/photozrm/photoz-data/` (events, media metadata, tokens, devices, settings) and `/home/photozrm/photoz-archive/` (GallerySync files), both outside the web root. **Back both up.** |
| Dev sample events | `docker compose run --rm samples` — 3 events + a stray photo (which becomes its own event), photo strips/grids with their originals; resets local event data. `docker compose run --rm mock-booth` then adds a GallerySync collage job + filtered photo. |

### Versioning cheatsheet

Versions are calculated by [GitVersion](https://gitversion.net/) from Git tags + commit messages
([Conventional Commits](https://www.conventionalcommits.org/)). Never edit a version number anywhere.

| Commit message (since the last deploy) | Next version (from `v1.4.2`) |
| --- | --- |
| `fix: …`, `chore: …`, `docs: …`, anything else | `1.4.3` (PATCH) |
| `feat: …` / `feat(viewer): …` | `1.5.0` (MINOR) |
| `feat!: …`, `fix!: …`, or a `BREAKING CHANGE: …` line in the body | `2.0.0` (MAJOR) |
| `+semver: minor` / `+semver: major` anywhere in the message | same as above (alternative syntax) |

- The highest bump among all commits since the last tag wins; several commits still bump only once.
- Each successful **production** deploy tags the commit `vX.Y.Z` (pre-release `vX.Y.Z-branch.N` for manual branch deploys to production). Staging deploys are not tagged.
- The version (+ short commit SHA) is shown in the page footer, e.g. `Photoz v1.4.3 (abc1234)`.
  Dev server shows `dev`; local `docker compose run --rm build` shows `local`.
- Preview locally: `docker run --rm -v "${PWD}:/repo" gittools/gitversion:7.0.2 /repo --output json --show-variable SemVer`
- Config: [GitVersion.yml](GitVersion.yml). Version history: the repo's **Tags** page.

The original requirements live in [docs/requirements.md](docs/requirements.md). Copilot and Codex share
[the Photoz instructions](.github/agents/photoz.agent.md). In Copilot, select **Photoz** in the chat agent
picker. In Codex, start a new session in this repository. The root [AGENTS.md](AGENTS.md) directs Codex
to read the same file. Ask either assistant to update the Photoz instructions to change them for both.

## Contents

- [Technology stack](#technology-stack) · [Architecture](#architecture) · [Repository structure](#repository-structure)
- [Development](#development) · [Testing](#testing) · [Production build & deployment](#production-build--deployment)
- [Configuration](#configuration) · [API contract](#api-contract) · [Upload completion detection](#upload-completion-detection)
- [Security & privacy](#security--privacy) · [Troubleshooting](#troubleshooting) · [Known limitations](#known-limitations)

## Technology stack

| Layer | Choice |
| --- | --- |
| Frontend | Angular 22 (standalone components, signals, zoneless, Router), TypeScript 6 (strict), plain CSS, inline SVG icons. No UI libraries. |
| Backend | PHP 8.4, no framework, no database. GD (thumbnails) and EXIF extensions. |
| Web server | Apache with a single `.htaccess` (same file in development, preview and production). |
| Tooling | Docker + Docker Compose only: Node.js 26 LTS, npm, Angular CLI, Vitest, PHP, Composer, PHPUnit all run in containers. |

## Architecture

```
Browser (Angular SPA)  routes: /  ·  /events/{slug}[/photo/{id}]  ·  /share/{token}  ·  /archive  ·  /settings
   │  polls GET api/photos.php?event={id} every 3 s (If-None-Match → usually "304 Not Modified")
   │  <img>: api/thumbnail.php?photo=…  ·  full size: api/image.php?photo=…  (session cookie required)
   ▼
Apache (.htaccess)  ── SPA fallback · API allow-list · /api/v1/* → api/v1.php · photobooth/ always 404 · headers
   │
   ├── api/*.php   browser API: EventStore (events.json: events, media, tokens, tombstones) · Access (who may see
   │               what) · Session = signed cookie · PhotoLibrary scans processed_full/ (legacy rclone files)
   ├── api/v1.php  GallerySync device API (Bearer device credential) → PhotoboothAdapter (v9) → EventStore::ingest
   │               ../photoz-archive/ (uploaded files, content-addressed) · ../photoz-data/ · ../photoz-cache/
   └── photobooth/media/processed_full/   ← rclone (legacy); Photoz only reads, except admin deletions
            ▲
Photo booth (Photobooth-App 9.x + GallerySync plugin) ── HTTPS: POST /api/v1/media, /api/v1/deletions, …
```

Key decisions:

- **Files + small JSON documents are the state** (no database). `photoz-data/events.json` holds events, GallerySync
  media records, share tokens and deletion tombstones and is always changed under one file lock, so uploads,
  deletions, revocations and PIN changes are atomic. Legacy rclone files are still discovered by scanning
  `processed_full/`; a small JSON metadata cache (outside `photobooth/`) avoids re-reading unchanged images.
- **Two ingestion paths, one gallery.** GallerySync uploads carry identity and relationships (media id, capture
  job, revision, visibility) and are archived immutably in `photoz-archive/` (one file per SHA-256). Legacy rclone
  files keep working with the old size/time collage heuristic. A legacy file whose content matches a synced or
  deleted photo is hidden, so running both never shows duplicates or resurrects deletions.
- **Version-specific code is isolated.** `PhotoboothAdapter` implementations (`PhotoboothV9Adapter`) interpret what
  a booth sends; everything else uses `NormalizedMetadata`. Supporting photobooth-app 10 = a new adapter + enum case.
- **Polling, not push.** DreamHost shared hosting cannot run WebSockets/SSE. The browser polls every 3 s while
  the tab is visible, pauses while hidden, never overlaps requests, and backs off (3 → 6 → 12 → 24 → 30 s) on
  errors. The listing has an `ETag`, so unchanged polls cost a tiny `304` response.
- **Stable rendering.** New listings are merged so unchanged photos keep the same objects/DOM nodes; images are
  never reloaded and the open viewer is never interrupted. Scroll position is preserved when photos are added
  above the viewport (native scroll anchoring, with a small fallback for Safari).
- **URL is the viewer state.** `/events/{slug}/photo/{id}` is the viewer URL (one route with the gallery, so the
  grid stays rendered), so back/forward open and close the viewer without page reloads. Any old address
  (`/events/{id}`, earlier slugs, `?photo=`) is replaced by the canonical one.
- **Events are derived lazily for rclone photos** (every listing request, under a file lock) and assigned once,
  atomically, for GallerySync uploads (persisted; the whole capture job shares it). The first run back-fills events
  and slugs for existing data.
- **Sign-ins via a signed cookie with provenance.** PIN sign-ins and opened share links are stored in an HttpOnly,
  SameSite=Strict cookie signed with HMAC-SHA256, each with the event's *auth generation*. Every request
  re-evaluates them against the current state (`Access`): revoked tokens, disabled sharing and changed PINs take
  effect immediately. Wrong PINs are throttled per IP and site-wide. Images are only served through PHP after
  this check (`Cache-Control: private`).
- **Thumbnails are generated on demand.** `api/thumbnail.php` creates ~720 px JPEGs with GD and caches them outside
  `photobooth/`. Full-size viewing and downloads always use the untouched original file.
- **Gallery layout.** Justified rows (each tile's width follows its aspect ratio), so photo strips, portraits and
  collages are never cropped. Tiles render in batches of 60 while scrolling; images lazy-load.

## Repository structure

```
photoz/
├── frontend/                  Angular app (+ Vitest unit tests), Dockerfile, dev proxy config
│   └── src/app/
│       ├── photoz.config.ts   frontend settings (poll interval, timeouts, …)
│       ├── photos/            API client, polling store, list merging, TS contract models
│       ├── events/            event API/store, date + season formatting, TS contract models
│       ├── home/              default route: newest event redirect, legacy ?photo= QR link waiting
│       ├── gallery/           event gallery page (slug resolution, tokens, grid, PIN prompt, deep-link waiting)
│       ├── share/             /share/{token} page + share API client
│       ├── archive/           photo archive (events by year, admin edit/delete)
│       ├── settings/          App settings page, photo booth (device) management
│       ├── shared/            icons, PIN prompt, clipboard, toast
│       └── viewer/            full-screen <dialog> viewer (versions, originals, share, admin actions)
├── backend/
│   ├── public/                mirrors the production web root (minus the Angular build)
│   │   ├── .htaccess          Apache rules (SPA, allow-lists, /api/v1 routing, headers)
│   │   ├── robots.txt
│   │   └── api/               events · photos · locate · session · event · photo · share · devices · settings · image · download · thumbnail · v1 (.php), config.php, lib/
│   ├── tests/                 PHPUnit tests
│   └── Dockerfile             PHP 8.4 + Apache (dev, preview and test runner)
├── contracts/                 JSON Schemas (browser API) + GallerySync OpenAPI/JSON Schemas (gallerysync-v1*)
├── docs/                      requirements, original GallerySync plan, GallerySync integration notes
├── photobooth/media/processed_full/   local development photos (git-ignored)
├── tools/                     build-deploy.sh, smoke-test.sh, make-sample-photos.php, mock-booth.php
├── dist/deploy/               generated deployment artifact (git-ignored)
├── docker-compose.yml
└── .env.example               optional host port overrides
```

## Development

**Prerequisites:** Docker (Docker Desktop on Windows/macOS, or Docker Engine + Compose plugin on Linux) and Git.
Node.js, npm, Angular CLI, PHP, Composer and Apache are **not** needed on your machine.

```sh
docker compose up --build
```

Then open **http://localhost:4200/**. The first start runs `npm ci` inside a Docker volume, which takes a minute.

| URL | What |
| --- | --- |
| http://localhost:4200/ | Angular dev server with hot reload (proxies `/api` to the backend) |
| http://localhost:8081/api/events.php | PHP/Apache backend directly |

- Frontend edits hot-reload; PHP edits apply on the next request.
- Stop with `Ctrl+C` in that terminal, or `docker compose down` from another one (removes the containers; your
  photos, event data and installed packages are kept). Don't add `-v` unless you want to wipe the Docker volumes
  (event data, `node_modules`, caches). Ports can be changed by copying `.env.example` to `.env`.
- Event data lives in the `backend_data` Docker volume (GallerySync files in `backend_archive`);
  `docker compose run --rm samples` resets the event data.
- Unlock everything locally with the default admin PIN **1234** (footer 🔒 Admin).

### Adding local test photos

Generate non-personal sample events (timestamps relative to today):

```sh
docker compose run --rm samples
```

This replaces `photobooth/media/processed_full/sample-*` and resets local event data, giving:

| Event | When | Contents |
| --- | --- | --- |
| 1 | ~60 days ago, evening | single shots + a 4-shot photo strip (4 originals, then the strip) |
| 2 | 3 days later | one stray photo — it becomes its own event |
| 3 | ~54 days ago, 9 PM–1 AM (`+`) | singles + two 4-shot strips, crosses midnight |
| 4 | 2 days ago (current) | singles + a 2×2 grid collage + a 3-shot strip |

Your own JPEG/PNG files can also be copied into `photobooth/media/processed_full/`; they appear within a few
seconds (2 s settle period + 3 s poll). Copied files keep their original timestamp; to simulate a **new event**,
give the file a current timestamp, e.g. `(Get-Item photobooth\media\processed_full\new.jpg).LastWriteTime = Get-Date`
or `touch new.jpg`.

### Simulating a GallerySync photo booth

```sh
docker compose run --rm mock-booth             # with the dev stack running
docker compose run --rm mock-booth --offline   # captured an hour ago (delayed upload)
```

It registers the dev device `mock-booth` (new credential each run), uploads a 4-shot collage job (shots with
camera originals, then the collage) and a photo with a filter revision (uploaded out of order) through the real
`/api/v1/media` endpoint, checks each acknowledgment like the plugin does and prints the QR share links
(`http://localhost:4200/share/…`). Generated images only. After `samples` (which resets event data) run it again.

### Installing or updating frontend dependencies

```sh
docker compose run --rm frontend npm install <package>      # add a package
docker compose run --rm frontend npm update                 # update within ranges
docker compose run --rm frontend npx ng update              # Angular upgrade assistant
```

`package-lock.json` is committed; the container re-runs `npm ci` automatically whenever it changes.
Backend dev tools (PHPUnit) are installed by `composer test`; update them with
`docker compose run --rm backend composer update`.

## Testing

```sh
docker compose run --rm frontend npm test       # Angular/Vitest unit tests
docker compose run --rm backend composer test   # PHPUnit backend + contract tests
```

Frontend tests cover sorting, merging (new/modified/removed/duplicate photos), polling (interval, 304s, no
overlap, back-off, hidden-tab pause, locked events), deep links (direct open, URL encoding, waiting,
timeout/retry, API failures), the viewer, PIN prompts, the archive (grouping, labels, admin delete), event date
and season formatting, and the API contracts. Backend tests cover discovery, filtering, sorting, ETags/304,
incomplete and invalid images, settle periods, unsafe filenames/path traversal, empty/missing directories, event
creation/shrinking/back-fill/editing/deletion (incl. DST), PIN unlocks and expiry, cookie tampering, wrong-PIN
throttling, admin-only changes, access checks on images/downloads/thumbnails and JSON Schema validation.
GallerySync tests (no Raspberry Pi needed) cover device authentication and spoofing, archival acknowledgments,
idempotent retries, immutable revision conflicts, corrupted transfers, unsupported versions/media types, capture
jobs and late components, out-of-order revisions, delayed and multi-booth uploads (historical/gap events),
tombstones and the deletion cursor, legacy duplicates, share tokens (QR, photo/event links, sharing on/off, PIN
change invalidation, revocation, delayed registrations), slugs/aliases, the adapter contract and the shared
OpenAPI/JSON Schemas. `tools/smoke-test.sh` also runs a real upload → retry → delete → 410 round trip through Apache.

### Production-like check (Apache + PHP 8.4, no Angular dev server)

```sh
docker compose run --rm build                              # creates dist/deploy/
docker compose --profile preview up -d --build preview     # serves it at http://localhost:8080/
docker compose run --rm smoke                              # HTTP smoke test of SPA routing, API, security rules
docker compose --profile preview down
```

### Manual end-to-end checklist

With `docker compose up --build` running, `docker compose run --rm samples` done and http://localhost:4200/ open:

1. **PIN:** the newest event asks for a PIN. Enter the admin PIN `1234` (or open **Photo archive** from the admin menu to
   see the event's own PIN and try that in a private window, or append `?pin=<event PIN>` to the URL). The
   header chip shows **Guest** or **Admin**; **Exit admin mode** in the banner drops back to guest access.
2. **Collages:** the gallery shows each strip/grid once; open one → collage on top, its original photos below.
3. **Live update:** copy any gallery JPEG to `photobooth/media/processed_full/live-test.jpg` with a current
   timestamp — it appears within ~5 s without refreshing (in a new event if the newest event has ended).
4. Click it → full-size viewer. Use **Download** (original file) and **Share** (a share link is copied to the
   clipboard). Browser back closes the viewer. As admin, **Delete** removes it.
5. Open http://localhost:4200/?photo=live-test.jpg in a new tab → the viewer opens (at `/events/<slug>/photo/live-test.jpg`).
6. **QR before upload / new event:** open http://localhost:4200/?photo=qr-test.jpg → "Your photo is being
   uploaded…". Then create `photobooth/media/processed_full/qr-test.jpg` with a *current* timestamp → a new event
   is created and the photo opens (after its PIN). The previous event now ends at its last photo (archive tooltip).
   (After 2 minutes without the file you get "Keep waiting" / "Browse the gallery".)
7. **Archive (admin):** rename the event, edit its start/end/PIN, hover for the tooltip, delete it (its files are
   removed; copying them back does not bring them back).
8. **Incomplete upload:** a truncated image (e.g. the first half of a JPEG) never appears; once the rest of the
   file is written it shows up automatically.
9. **GallerySync:** `docker compose run --rm mock-booth`, then open the printed collage QR link in a private
   window → you land on `/events/<date>/photo/<id>?token=…` signed in as **Guest**, with the PIN + copy button
   and **Share Event** in the header. The collage shows its 4 shots; the single photo shows **Versions**.
10. **Sharing off:** as admin edit the event, untick **Enable event sharing**, reload the private window → only
    the shared photo is visible, the gallery asks for the PIN, no PIN in the header.
11. **Private event:** set **Event access** to **Private** → the private window shows only its QR photo with
    "This event is private" (no PIN prompt); a fresh window on `/events/<date>` explains the event is private.
12. **Revocation / PIN change:** admin menu → **Revoke Share Tokens for This Event** (tick photos) → the QR link
    says "no longer valid". Changing the PIN signs the private window out.

To test on a phone on the same Wi-Fi, the production-like preview at http://&lt;your-PC-IP&gt;:8080/ is the most
reliable option (allow the port through the Windows firewall if prompted).

## Production build & deployment

```sh
docker compose run --rm build
```

This installs locked dependencies, builds Angular for production and assembles **`dist/deploy/`**:

```
dist/deploy/
├── index.html, main-<hash>.js, styles-<hash>.css, favicon.svg
├── .htaccess, robots.txt
└── api/  events, photos, locate, session, event, photo, share, devices, settings, image, download, thumbnail, v1 (.php), config.php, lib/
```

It never contains `photobooth/` or test photos (the build fails if it would).

### Uploading to DreamHost (FileZilla or any SFTP client)

1. In FileZilla enable **Server → Force showing hidden files** (so `.htaccess` is uploaded).
2. Connect with SFTP to the DreamHost server as `photozrm`.
3. Remote side: open `/home/photozrm/photoz.robbmaclean.com/`.
4. Local side: open `dist/deploy/`, select **all its contents** (including `.htaccess`) and upload.
   Overwrite existing files when asked. **Do not delete anything on the server and do not touch `photobooth/`.**
   Never use "synchronize/mirror" modes that remove remote files.
5. Old `main-<hash>.js` / `styles-<hash>.css` files from earlier deployments are harmless; delete them manually
   if you want to tidy up.
6. Make sure HTTPS (Let's Encrypt) is enabled for the domain in the DreamHost panel. `.htaccess` redirects
   HTTP to HTTPS.

The PHP app creates `/home/photozrm/photoz-cache/`, `/home/photozrm/photoz-data/` and
`/home/photozrm/photoz-archive/` (outside the web root) on first use.

Resulting production layout:

```
/home/photozrm/
├── photoz-cache/                 created by Photoz (metadata + thumbnails; safe to delete)
├── photoz-data/                  created by Photoz: events.json (events, PINs, media, share tokens, tombstones),
│                                 settings.json, devices.json, session key, PIN/share attempt logs — BACK UP
├── photoz-archive/               created by Photoz: GallerySync uploads (files/ab/<sha256>.jpg) — BACK UP
├── .php/8.4/phprc                PHP settings: upload_max_filesize / post_max_size for GallerySync (see below)
└── photoz.robbmaclean.com/
    ├── index.html, *.js, *.css, favicon.svg, .htaccess, robots.txt
    ├── api/                      PHP API (+ config.local.php with your admin PIN)
    └── photobooth/               managed by rclone (legacy) — never touched by deployments
        └── media/processed_full/ uploaded photos and collages
```

**GallerySync upload size:** booths upload one file per request (camera originals can be 5–15 MB). If DreamHost's
PHP limits are lower, create `/home/photozrm/.php/8.4/phprc` with `upload_max_filesize = 64M` and
`post_max_size = 64M` (DreamHost panel → Manage Websites → PHP settings shows the effective values). Too-small
limits make uploads fail with `413 payload_too_large`; nothing is lost on the booth.

### Migrating an existing installation (first GallerySync deploy)

Nothing has to be converted by hand and no photo is moved:

1. **Back up** `/home/photozrm/photoz-data/` (download it via SFTP) before deploying.
2. Deploy as usual. On the first request `events.json` is extended in place: every event gets its date slug
   (`2026-10-22`, `-2` for duplicates), event sharing **on** and auth generation 0. Existing event PINs, names,
   ranges, deletions and guest sign-ins stay valid; `/events/{id}` and `/?photo={filename}` links keep working.
3. Sign in as admin → **App settings**: check *Photobooth-app version* (Version 9.x) and **Add photo booth** for each
   booth. Enter the gallery URL, device id and credential in the GallerySync plugin.
4. Take a test photo: its acknowledgment creates/joins today's event; scan the QR code.
5. rclone can keep running during the transition: identical files are shown once. Switch rclone off when all
   booths use GallerySync.

**Rollback:** redeploy the previous version (Actions → *Run workflow* on the previous tag/commit) and restore the
backed-up `photoz-data/` if needed. Older versions ignore the new keys in `events.json`, but GallerySync photos
(stored only in `photoz-archive/`) are not shown by them.

### After the first deployment

1. **Set your admin PIN** within 24 hours: sign in with `1234` (footer 🔒 Admin), then admin menu → **App settings**
   → Change admin PIN (the default `1234` is public in this repo). Alternatively create `api/config.local.php`.
2. Visit https://photoz.robbmaclean.com/ — you are asked for a PIN; enter the admin PIN to see the photos.
3. Check https://photoz.robbmaclean.com/photobooth/ returns **404** and
   https://photoz.robbmaclean.com/api/events.php returns JSON.
4. Open **Photo archive** (admin menu), name the events if you like, and note each event's PIN for your guests.
5. Open one photo with `https://photoz.robbmaclean.com/?photo=<an existing filename>`.
6. GallerySync booths: **App settings → Photo booths → Add photo booth**, enter the device id + credential in the
   plugin, take a test photo and scan its QR code (`/share/…`). rclone booths: set **Manual Public Link** to
   `https://photoz.robbmaclean.com/?photo={filename}` (optionally `&pin=<event PIN>`, together with *PIN for new
   events* in App settings).

### Automated deployment (GitHub Actions)

[.github/workflows/ci-deploy.yml](.github/workflows/ci-deploy.yml) runs on GitHub's free runners (unlimited for
public repositories):

| Trigger | What happens |
| --- | --- |
| Push to `main` | Version (GitVersion) → tests → build → Apache/PHP smoke test → **deploy to production** over SFTP → site check → tag `vX.Y.Z`. |
| Manual (any branch) | Actions tab → **CI / Deploy** → **Run workflow** → pick a branch and a **target** from the dropdown (**staging** by default, or production). Same steps; branches get a pre-release version like `1.3.0-my-branch.1`. Only production deploys are tagged. |

Test a branch on **https://staging.photoz.robbmaclean.com/** before merging: run the workflow on the branch with
target *staging*, check the site, then merge to `main` (which deploys production).

The deploy uses `lftp mirror --reverse` **without `--delete`**: it only uploads/overwrites files, so
`photobooth/`, `api/config.local.php` and old bundles on the server are never removed. `index.html` is uploaded
last so visitors never load a page that points at bundles that aren't there yet. The server's SSH host key is
verified on every connection.

**Separate data per target.** Photoz keeps its data in folders *next to* the site folder. The deploy writes
`api/config.instance.php` so each target uses its own folders: production `photoz-data/`, `photoz-archive/`,
`photoz-cache/` (unchanged), staging `photoz-staging-data/`, `photoz-staging-archive/`, `photoz-staging-cache/` and an
empty `photoz-staging-media/` instead of a `photobooth/` folder. Staging therefore has its own events, PINs, admin
PIN, photo booths and photos and can never change production data (the workflow refuses to give staging the
production prefix). Server-side overrides still go in `api/config.local.php` of each site.

**One-time setup:** GitHub → repository **Settings → Environments** → create **`production`** and **`staging`**.
Each environment gets the **same names** with its own values. Only the login is secret; the rest are
**environment variables** (visible in the GitHub UI). Both are only given to deploys of that environment:

| Name | Kind | production (example) | staging (example) |
| --- | --- | --- | --- |
| `SFTP_USERNAME` | secret | `photozrm` | the staging site's SFTP user |
| `SFTP_PASSWORD` | secret | SFTP password (or secret `SFTP_PRIVATE_KEY` instead, see below) | same idea |
| `SFTP_HOST` | variable | `photoz.robbmaclean.com` | `staging.photoz.robbmaclean.com` (or the same server host) |
| `SFTP_KNOWN_HOSTS` | variable | the server's SSH host keys (public) — output of the command below | same command with the staging host |
| `SFTP_REMOTE_PATH` | variable | `/home/photozrm/photoz.robbmaclean.com` | `/home/<user>/staging.photoz.robbmaclean.com` |

```sh
docker run --rm ubuntu:24.04 sh -c "apt-get update -qq >/dev/null && apt-get install -y -qq openssh-client >/dev/null && ssh-keyscan photoz.robbmaclean.com 2>/dev/null | grep -v '^#'"
```

Optional environment variables: `SITE_URL` (address checked after the deploy; defaults to
`https://photoz.robbmaclean.com` / `https://staging.photoz.robbmaclean.com`) and `STORAGE_PREFIX` (data folder names;
defaults `photoz` / `photoz-staging`). You can
also add **Required reviewers** to the `production` environment if you want to approve each deploy.
After the first staging deploy, sign in there with `1234` within 24 hours and set a staging admin PIN.

Key-based login instead of a password: generate a key pair (inside Docker, e.g.
`docker run --rm -it -v ./keys:/k ubuntu:24.04 sh -c "apt-get update -qq && apt-get install -y -qq openssh-client && ssh-keygen -t ed25519 -N '' -f /k/photoz_deploy"`),
append `keys/photoz_deploy.pub` to `/home/photozrm/.ssh/authorized_keys` on the server, put the contents of
`keys/photoz_deploy` into the `SFTP_PRIVATE_KEY` secret, delete `SFTP_PASSWORD`, and delete the local `keys/` folder.

If DreamHost's host keys ever change (server move), the deploy fails with a host-key error: verify the change,
then update `SFTP_KNOWN_HOSTS`.

## Configuration

**Backend** — [backend/public/api/config.php](backend/public/api/config.php). To override on the server without
editing deployed files, create `api/config.local.php` (not part of the artifact, so redeploys keep it):

```php
<?php return ['adminPin' => '4826', 'settleSeconds' => 5];
```

Precedence: `config.php` < `config.local.php` < **App settings** (saved in `photoz-data/settings.json`). The App
settings page (admin menu) can change `adminPin`, `adminSessionMinutes`, `eventSessionDays`, `eventEndHour`,
`collageWindowSeconds`, `newEventPin` and `photoboothVersion`; everything else is file-only. Saved settings apply
on the next request (no restart).

| Key | Default | Meaning |
| --- | --- | --- |
| `adminPin` | `1234` | **Change this.** Master PIN: unlocks all events and the admin tools |
| `mediaDir` | `<site>/photobooth/media/processed_full` | Folder with legacy (rclone) photos/collages |
| `apiUrl` | `api` | Site-relative API path |
| `cacheDir` | `<site>/../photoz-cache` | App-owned cache outside the web root (`null` disables) |
| `dataDir` | `<site>/../photoz-data` | App-owned data (events, media, tokens, devices, session key, attempt logs); must be writable |
| `archiveDir` | `<site>/../photoz-archive` | GallerySync uploads (content-addressed, private staging + atomic publish); must be writable, never inside the web root |
| `photoboothVersion` | `v9` | Installed photobooth-app major version (selects the metadata adapter) |
| `maxUploadBytes` | 50 MB | Largest file a booth may upload (PHP `upload_max_filesize`/`post_max_size` must allow it) |
| `timeZone` / `eventEndHour` | `America/Los_Angeles` / `6` | A new event ends at 6:00 the next morning in this zone (keep the frontend `timeZone` in sync); also the zone of default slugs |
| `eventPinDigits` | `6` | Length of generated event PINs (4–9). Existing events keep their PINs |
| `newEventPin` | `''` (random) | Fixed PIN for new events, e.g. to put `&pin=` in an rclone QR link before the event exists |
| `adminSessionMinutes` / `eventSessionDays` | `15` / `400` | How long admin mode / a guest sign-in (PIN or share link) lasts |
| `collageWindowSeconds` | `30` | Legacy photos only: max seconds between a collage and the original shots it was made from |
| `pinAttemptsPerIp` / `pinAttemptWindowMinutes` | `8` / `15` | Wrong PINs allowed per IP address per window |
| `pinAttemptsGlobal` / `pinGlobalLockoutMinutes` | `30` / `60` | Wrong PINs per hour site-wide before a lockout (doubles on repeats, max 24 h) |
| `shareAttemptsPerIp` | `1000` | Malformed share tokens per IP per window (flood protection; unknown well-formed tokens — QR photos not uploaded yet — are not counted). Failed booth sign-ins have their own counter (4 × `pinAttemptsPerIp`), so guests can never lock out a booth |
| `extensions` | `jpg, jpeg, png` | Publishable file types |
| `settleSeconds` | `2` | A file must be unchanged this long before it is shown |
| `minBytes` | `1024` | Smaller files are treated as incomplete |
| `thumbnails` / `thumbnailMaxSize` / `thumbnailQuality` | `true` / `720` / `80` | Gallery thumbnail generation |

**Frontend** — [frontend/src/app/photoz.config.ts](frontend/src/app/photoz.config.ts) (rebuild after changes):
`appName`, `apiBaseUrl`, `pollIntervalMs` (3000), `maxRetryDelayMs` (30000), `deepLinkTimeoutMs` (2 min),
`pageSize` (60), `timeZone` (`America/Los_Angeles`).

**Docker** — `.env` (copy from `.env.example`) only changes host ports.

Development and production use identical relative URLs, so no environment-specific settings are needed.

## API contract

JSON Schemas in [contracts/](contracts/README.md) are the single source of truth:

- `GET api/events.php` → events newest first (with `slug`, `sharing`, `access`) + `activeEventId` + `admin`/`adminExpiresAt`.
  Admins get all events with PINs and slug aliases; others only the current event and events they can access (the
  PIN only while sharing is on and they have event-wide access).
- `GET api/photos.php?event={id|slug}` → `{ "photos": Photo[], "restricted" }` newest first (collages list
  `originalIds`, originals have `collageId`, GallerySync photos list `revisions` and `cameraOriginals`), with
  `ETag`; `304` when unchanged; `401 locked` without access; photo-only guests get their photos with `restricted: true`.
- `GET api/locate.php?photo={filename}` → `{ "eventId", "slug", "photoId" }` (legacy QR links), `404` while not uploaded.
- `GET api/event.php?ref={id|slug|old slug}` → `{ "id", "slug" }` (canonical address).
- `GET|POST api/session.php` → guest sign-in `{ "pin", "eventId" }` (event PIN only), admin sign-in
  `{ "pin", "admin": true }` (admin PIN only), `{ "action": "lock" }` to end admin mode, `{ "action": "forget", "eventId" }` for guest sign-out.
- `POST api/share.php` → `{ "token" }` opens a share link; `{ "action": "issue", "type": "photo"|"event", … }` creates
  one; `{ "action": "revoke", "scope": "event"|"photo", … }` (admin) revokes.
- `POST api/event.php` (admin) → `{ "id", "action": "update", "name", "start", "end", "visibility"?, "pin"?, "slug"?, "sharing"? }` (`visibility` = `public` | `pin` | `private`; a PIN-protected event needs a 4–12 digit PIN, an empty PIN is rejected) or `{ "id", "action": "delete" }`.
- `GET|POST api/settings.php` (admin) → app settings; POST any subset plus write-only `adminPin`.
- `GET|POST api/devices.php` (admin) → photo booths; create/rotate return the credential once.
- `POST api/photo.php` (admin) → `{ "photo", "action": "delete" }` (a collage also deletes its originals / capture job).
- `GET api/image.php|download.php|thumbnail.php?photo={id}&v={revision}|&file={sha256}` → image / attachment /
  JPEG thumbnail, each only with access to the photo.
- **GallerySync (booths):** `POST /api/v1/media`, `GET /api/v1/media/{id}`, `POST|GET /api/v1/deletions`,
  `GET /api/v1/events/{id}/settings` — see [contracts/gallerysync-v1.openapi.yaml](contracts/gallerysync-v1.openapi.yaml).
- Errors → `{ "error": { "code", "message" } }` (GallerySync adds `"retryable"`).

PHPUnit validates real responses against the schemas, and a Vitest spec checks the TypeScript interfaces against
them, so an accidental contract change fails the tests.

## Upload completion detection

rclone (v1.63+) uploads SFTP files to a temporary `name.jpg.<hash>.partial` and renames it when complete, unless
`--inplace` is used. Photoz combines several cheap checks so neither mode shows broken images:

1. **Name filter** — only plain `*.jpg|*.jpeg|*.png` names; `.partial`, temporary and hidden files are ignored.
2. **Settle period** — the file must be unchanged for `settleSeconds`, using both `mtime` *and* `ctime`. rclone
   preserves the original `mtime`, but `ctime` always reflects the real write/rename time on the server.
3. **Size floor** — files under `minBytes` are ignored.
4. **Structural check** — `getimagesize()` must succeed *and* the file must end with the format's terminator (JPEG
   end-of-image marker, PNG `IEND` chunk), which a truncated upload lacks.
5. **Re-checking** — results are cached by size + mtime + ctime + inode, so a file that grows or changes is
   re-validated automatically, while unchanged files aren't re-read. "Incomplete" results for files changed in
   the last minute are never cached (some mounts show the final size before all bytes arrive).

Limitations: a file corrupted in the *middle* but with intact header and trailer would pass (no full decode, to
keep shared-hosting CPU low). Photo order uses the file modification time preserved by rclone (normally the time
Photobooth-App created the image), with the filename as a tiebreaker.

## Security & privacy

- **Photos require access.** Listings, images, downloads and thumbnails (legacy and GallerySync, every revision and
  original) are only served by PHP after checking the signed session cookie against the current state (HttpOnly,
  SameSite=Strict, Secure on HTTPS; `Cache-Control: private`). Everything under `photobooth/` returns 404 and
  `photoz-archive/` is outside the web root, so knowing a file URL is not enough. Only the API endpoints are
  reachable under `api/`. Rules live in the web-root `.htaccess`, *not* inside `photobooth/` where sync could delete them.
- **Three separate credentials:** event/admin PINs (people), share tokens (links), device credentials (booths).
  None can be used as another: share links never grant admin or device rights, PINs never authenticate booths.
- **Share links are bearer credentials** (256-bit tokens, only their SHA-256 hashes are stored). Whoever has the
  link gets what it grants under the event's current sharing policy — intentionally, so bookmarks work. The token
  stays in the final URL, so it can appear in browser history and in DreamHost's Apache access logs (`~/logs/`,
  private to the account, rotated by DreamHost; they cannot be disabled on shared hosting). Mitigations: no
  third-party scripts/analytics, `Referrer-Policy: no-referrer`, the app never logs tokens or request bodies,
  tokens never grant admin, and admins can revoke them. The session cookie stores only an internal token id.
- **PIN strength:** guessing is throttled: 8 wrong PINs per IP per 15 minutes, and 30 wrong PINs site-wide per hour
  trigger a site-wide lockout of 1 h that doubles on repeats (max 24 h). New events get 6-digit PINs. A correct PIN
  never resets the counters. The public default admin PIN (`1234`) is refused on the server 24 h after installation.
- Changing an event's PIN signs out every guest of that event (auth generation); disabling event sharing removes
  event-wide access gained through share links immediately; revoked tokens stay revoked forever.
- Without access, `api/events.php` only reveals the current event's name, dates and photo count; the archive,
  event PINs, devices and App settings are admin-only. Unknown share tokens reveal nothing (`404`).
- A guest sign-in lasts 400 days in that browser; admin mode lasts 15 minutes by default (or until **Exit admin mode**) and then
  falls back to the browser's guest sign-ins. A PIN in a link (`?pin=`) is removed from the address bar after use,
  but anyone who can read the QR code/link can use it — treat it like the event PIN itself.
- **Uploads are untrusted:** device credential + `device_id` must match, identifiers/revisions/filenames are
  validated, size and SHA-256 are verified, only complete JPEG/PNG/GIF files are accepted, files are staged
  privately and published atomically under their hash (no client-chosen paths), and immutable revisions are never
  overwritten. Devices can only read and delete their own media.
- Filenames are identifiers: strict allow-list pattern, no paths, no `..`, no symlinks, approved extensions only,
  resolved path must stay inside the media folder.
- Nothing inside `photobooth/` can execute (`SetHandler default-handler` + sandboxing CSP).
- Photoz only reads rclone files, **except** the admin "delete event" / "delete photo" actions, which delete
  those photo files (validated names directly inside `processed_full/` only). Caches and data live outside `photobooth/`.
- No stack traces, absolute paths or configuration are exposed; errors are generic JSON.
- Downloads use `Content-Disposition: attachment` and `X-Content-Type-Options: nosniff`.
- HTTPS redirect, `noindex` headers, no analytics, tracking or third-party scripts.
- The project contains no SFTP credentials, device credentials or real PINs. The admin PIN default is public — override it on the server.

## Troubleshooting

| Symptom | Things to check |
| --- | --- |
| Gallery empty in production | Unlock with the admin PIN first. Check the files are in `processed_full/` on the server (via SFTP — direct URLs are 404 by design). Filenames must start with a letter/digit and contain only letters, digits, space, `. _ - ( ) ~ +`. |
| "We can't reach the gallery" | Open `/api/events.php` directly; `503 media_unavailable` means `mediaDir` is wrong/unreadable; `500` often means `photoz-data/` is not writable. PHP errors are in the DreamHost error log. |
| "Too many tries" on the PIN prompt | Wrong-PIN throttle (15 min per IP, or a site-wide lockout of up to 24 h). Delete `photoz-data/pin-attempts.json` on the server to reset. |
| "The default admin PIN is disabled" | Set `adminPin` in `api/config.local.php` on the server (or change it in App settings within the first 24 h). |
| Sign everyone out (e.g. after changing the admin PIN) | Delete `photoz-data/session-key.json`; all browsers must enter PINs again. |
| Forgot the admin PIN | A PIN set in App settings is in `photoz-data/settings.json` (`adminPin`); otherwise see `api/config.local.php`. Edit or remove it there via SFTP. |
| Photos in the wrong event | As admin, edit the events' start/end in the archive (GallerySync capture jobs follow the edited ranges). Legacy photos outside every range are listed as a count in the archive. |
| Deleted photos should come back | Deletions are permanent tombstones by design (so booths can't resurrect them). Only by editing `photoz-data/events.json` (`deleted`, `deletedHashes`, `tombstones`) — and the files must be uploaded again. |
| Booth uploads fail with `401 unauthorized` | Wrong/disabled credential, or the `Authorization` header doesn't reach PHP (the `.htaccess` passes it through; check it was deployed). `docker compose run --rm smoke` tests this locally. |
| Booth uploads fail with `413` / `upload_incomplete` | PHP upload limits (see *GallerySync upload size*). |
| Booth uploads fail with `422 unsupported_version` | App settings → Photobooth-app version must match the booths. |
| A QR link says "isn't available yet" | The booth hasn't uploaded that photo (offline, or still syncing). It opens automatically once it arrives. "No longer valid" = the link was revoked. |
| Share link opens only one photo | Event sharing is off for that event (edit the event). |
| 500 error after uploading `.htaccess` | Rare host restrictions: try removing the `<If …>` block or the `Options` line and report back. |
| QR link keeps "uploading" | Compare the QR filename with the server filename (Photoz also matches ignoring case/extension). Check the photo reached `processed_full/`. |
| Thumbnails missing / slow | GD must be enabled (it is on DreamHost). Delete `/home/photozrm/photoz-cache/` to rebuild caches. Set `thumbnails => false` to use originals. |
| New photo appears slowly | Normal delay ≈ upload time + `settleSeconds` (2 s) + poll interval (3 s). |
| `npm`/build errors after pulling changes | `docker compose down -v` (removes the node_modules/cache volumes), then `docker compose up --build`. |
| Port already in use | Copy `.env.example` to `.env` and change the ports. |
| Files edited on Windows not picked up | The dev server polls for changes (`poll: 1000` in `angular.json`); save again or restart `frontend`. |

## Known limitations

- Polling (3 s) rather than push; new photos take a few seconds to appear.
- The listing returns all photos in one response (≈350 bytes per photo, gzip-compressed and usually `304`), which
  is fine for thousands of photos. Rendering is incremental.
- Generated thumbnails of deleted rclone photos are not always cleaned up (delete `photoz-cache/` occasionally if
  disk space matters).
- Share links copy the gallery link (not the image file). On iPhone, press and hold the full-size photo to save it
  to Photos, or use Download.
- Swipe left/right switches photos in the viewer; pinch-zoom uses the browser's native page zoom.
- Events group photos by time ("bursts"), not by booth session.
- Event dates are shown in the booth's time zone (`America/Los_Angeles`), regardless of the visitor's location.
- Legacy (rclone) collage detection relies on size: a collage with exactly the same pixel size as the camera shots
  is shown as an ordinary photo. GallerySync uploads don't have this limitation.
- GallerySync videos are not supported yet (`415`; they stay on the booth). Animations (GIF) are shown as images.
- Revoking cannot reach QR tokens the gallery hasn't received yet; delayed registrations after a revocation are
  rejected conservatively (see [docs/gallerysync-integration.md](docs/gallerysync-integration.md)).
- Every image request goes through PHP (needed for access control) — fine at photo-booth scale, but slower than
  Apache serving static files.
- All gallery state is one JSON document (`events.json`), read on every poll — fine for thousands of photos; a
  database would only be worth it far beyond photo-booth scale.
- Deleting an event also deletes its files from the server; if Photobooth-App re-syncs them they stay hidden,
  but they still use disk space.
