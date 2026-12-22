# Photoz

A small, mobile-friendly photo booth gallery for **https://photoz.robbmaclean.com/**.

Photobooth-App (on a Raspberry Pi) uploads processed photos and collages with rclone/SFTP into
`photobooth/media/processed_full/` on DreamHost. Photoz groups them into **events** (one per photo-booth
night), shows the current event newest first, updates live without a browser refresh, opens full-size photos
with **Download** and **Share** buttons, and opens the right photo directly from the booth's QR code
(`/?photo={filename}`) — waiting for it if the upload hasn't finished yet. Older events are in the
**Photo archive** (admin menu).

> **PIN-protected gallery:** photos are only visible after entering the event's 4-digit PIN (or the admin PIN).
> Images are never served directly from `photobooth/`. Event names, dates and photo counts in the archive are
> visible without a PIN. `robots.txt`, `noindex` meta/headers ask search engines not to index the site.

## Quick reference

| Task | Command |
|---|---|
| Start development | `docker compose up --build` → http://localhost:4200/ |
| Run tests | `docker compose run --rm frontend npm test` and `docker compose run --rm backend composer test` |
| Production build | `docker compose run --rm build` → **`dist/deploy/`** |
| Production preview + check | `docker compose --profile preview up -d preview`, then `docker compose run --rm smoke` |

### Deploying to DreamHost

**Automatically:** every push to `main` runs tests, builds and deploys via GitHub Actions — see
[Automated deployment](#automated-deployment-github-actions). **Manually** (fallback):

1. Run the production build.
2. In FileZilla, turn on **Server → Force showing hidden files** (so `.htaccess` uploads).
3. Upload the *contents* of `dist/deploy/` to `/home/photozrm/photoz.robbmaclean.com/`. Overwrite when asked,
   but never delete or sync remote files.
4. Check that `https://photoz.robbmaclean.com/photobooth/` returns 404 and `/api/events.php` returns JSON.
5. Set Photobooth-App's Manual Public Link to `https://photoz.robbmaclean.com/?photo={filename}`.

See [Production build & deployment](#production-build--deployment) for details.

### Events & PINs cheatsheet

| What | How |
| --- | --- |
| Event | One photo-booth "burst". A photo taken after the newest event's **end** starts a new event: start = that photo, end = **6:00 AM Pacific the next morning**, empty name, random 4-digit PIN (or `newEventPin`), next id. |
| Previous event | Shrinks automatically to end at its last photo when a new event starts. |
| Default page | `/` → the newest event (`/events/{id}`). Header shows the name, or the season fallback e.g. `Fall 2026`. |
| QR link | `/?photo={filename}` → waits for the upload → opens it in its event. Add `&pin={event PIN}` so guests never type the PIN (it's removed from the address bar after use). |
| Collages | A photo whose size differs from the event's usual size, uploaded ≤ 30 s after same-size shots, is a collage: the gallery shows only the collage; its viewer shows the collage with its **original photos** below. Works for any layout/number of shots. |
| Archive (admin) | Admin menu → **Photo archive** → events by year: `12/12/2026+ Name (n photos)`; `+` = went past midnight; hover = start/end/duration. |
| Access menu | The key/badge button in the header shows 🔑 (nobody), **Guest** (this event signed in with its PIN) or **Admin**. Its menu offers **Guest Login/Logout** (events with a PIN) and **Admin Login/Logout**; admins also get **Photo archive** and **App settings**. |
| Guest vs admin PIN | Separate prompts: guest prompts (gallery, **Guest Login**, `?pin=`) accept only the event's PIN; admin prompts (**Admin Login**, footer **🔒 Admin**, archive/settings) accept only the admin PIN. |
| Event PIN | Unlocks one event in that browser for good (400 days, the browser maximum). Give it to your guests or put it in the QR link. |
| No PIN (open event) | Edit the event and clear the PIN field → anyone with the link can view it (archive shows **No PIN**). Enter a PIN again to lock it. |
| Edit the event in view | As admin, the ✏️ next to the event name in the header opens the same edit form as the archive. |
| Admin PIN | Default **`1234`** — works locally, but on the server only for the first 24 h: set your own (App settings)! Header menu → **Admin Login** (or footer **🔒 Admin**) to sign in. Unlocks everything, shows each event's PIN, enables ✏️ edit (name/start/end/PIN), 🗑️ delete event, and **Delete** in the photo viewer. A banner shows admin mode with **Exit admin mode**; it also ends after **15 minutes** (configurable). Either way you drop back to your guest access. |

| App settings (admin) | Admin sign-in duration, guest access duration, new-event end hour, PIN for new events, collage window, change admin PIN. Saved on the server (`photoz-data/settings.json`) and used immediately. |
| Change admin PIN | Admin menu → **App settings** → Change admin PIN (or `api/config.local.php`: `<?php return ['adminPin' => '4826'];`). |
| Known PIN for new events | **App settings** → PIN for new events, so the QR link's `&pin=` works from the first photo. |
| Delete event / photo | Deletes the files from the server (a collage takes its originals with it). Re-uploads by Photobooth-App's sync stay hidden. Cannot be undone. |
| Event data | `/home/photozrm/photoz-data/` (outside the web root). Back it up if you care about names/PINs; deleting it re-creates events from the photos with new PINs. |
| Dev sample events | `docker compose run --rm samples` — 3 events + a stray photo (which becomes its own event), photo strips/grids with their originals; resets local event data. |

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
- Each successful deploy tags the commit `vX.Y.Z` (pre-release `vX.Y.Z-branch.N` for manual branch deploys).
- The version (+ short commit SHA) is shown in the page footer, e.g. `Photoz v1.4.3 (abc1234)`.
  Dev server shows `dev`; local `docker compose run --rm build` shows `local`.
- Preview locally: `docker run --rm -v "${PWD}:/repo" gittools/gitversion:7.0.2 /repo --output json --show-variable SemVer`
- Config: [GitVersion.yml](GitVersion.yml). Version history: the repo's **Tags** page.

The original requirements live in [docs/requirements.md](docs/requirements.md). A Copilot custom agent with full
project context is in [.github/agents/photoz.agent.md](.github/agents/photoz.agent.md) — select **Photoz** in the
chat agent picker to continue development.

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
Browser (Angular SPA)  routes: /  ·  /events/{id}[?photo=…]  ·  /archive
   │  polls GET api/photos.php?event={id} every 3 s (If-None-Match → usually "304 Not Modified")
   │  <img>: api/thumbnail.php?photo=…  ·  full size: api/image.php?photo=…  (session cookie required)
   ▼
Apache (.htaccess)  ── SPA fallback · API allow-list · photobooth/ always 404 · security headers
   │
   ├── api/*.php  ── PhotoLibrary scans processed_full/ and validates files
   │                 EventStore groups photos into events (events.json) · Session = signed PIN cookie
   │                 ../photoz-cache/ (metadata, thumbnails) · ../photoz-data/ (events, keys) — outside web root
   └── photobooth/media/processed_full/   ← written by Photobooth-App/rclone; Photoz only reads, except admin "delete event"
```

Key decisions:

- **The filesystem is the source of truth.** Every request re-scans `processed_full/`; nothing lives in memory
  between requests. A small JSON metadata cache (outside `photobooth/`) avoids re-reading unchanged images and
  can be deleted at any time.
- **Polling, not push.** DreamHost shared hosting cannot run WebSockets/SSE. The browser polls every 3 s while
  the tab is visible, pauses while hidden, never overlaps requests, and backs off (3 → 6 → 12 → 24 → 30 s) on
  errors. The listing has an `ETag`, so unchanged polls cost a tiny `304` response.
- **Stable rendering.** New listings are merged so unchanged photos keep the same objects/DOM nodes; images are
  never reloaded and the open viewer is never interrupted. Scroll position is preserved when photos are added
  above the viewport (native scroll anchoring, with a small fallback for Safari).
- **URL is the viewer state.** `/events/{id}?photo={filename}` is the in-app viewer URL, so back/forward open and
  close the viewer without page reloads. `/?photo={filename}` (QR and share links) finds the photo's event first.
- **Events are derived lazily.** No background jobs: every listing request groups the current photos into events
  (`EventStore::reconcile`, under a file lock) and creates/shrinks events as described in the cheatsheet. The first
  run back-fills events for existing photos.
- **PINs via a signed cookie.** Unlocks are stored in an HttpOnly, SameSite=Strict cookie signed with HMAC-SHA256
  (key generated in `photoz-data/`), so the server stays stateless. Wrong PINs are throttled per IP and site-wide.
  Images are only served through PHP after checking the cookie (`Cache-Control: private`).
- **Thumbnails are generated on demand.** Photobooth-App only syncs full-size images (its previews/thumbnails are
  generated on the Pi, not uploaded), so `api/thumbnail.php` creates ~720 px JPEGs with GD and caches them outside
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
│       ├── home/              default route: newest event redirect, QR link waiting
│       ├── gallery/           event gallery page (grid, PIN prompt, deep-link waiting logic)
│       ├── archive/           photo archive (events by year, admin edit/delete)
│       ├── shared/            icons, PIN prompt
│       └── viewer/            full-screen <dialog> viewer, share helper
├── backend/
│   ├── public/                mirrors the production web root (minus the Angular build)
│   │   ├── .htaccess          Apache rules (SPA, allow-lists, headers)
│   │   ├── robots.txt
│   │   └── api/               events · photos · locate · session · event · image · download · thumbnail (.php), config.php, lib/
│   ├── tests/                 PHPUnit tests
│   └── Dockerfile             PHP 8.4 + Apache (dev, preview and test runner)
├── contracts/                 JSON Schemas for the API (single source of truth) + example
├── photobooth/media/processed_full/   local development photos (git-ignored)
├── tools/                     build-deploy.sh, smoke-test.sh, make-sample-photos.php (dev sample events)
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
- Event data lives in the `backend_data` Docker volume; `docker compose run --rm samples` resets it.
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
4. Click it → full-size viewer. Use **Download** (original file) and **Share** (native share sheet, or the link is
   copied to the clipboard). Browser back closes the viewer. As admin, **Delete** removes it.
5. Open http://localhost:4200/?photo=live-test.jpg in a new tab → the viewer opens immediately.
6. **QR before upload / new event:** open http://localhost:4200/?photo=qr-test.jpg → "Your photo is being
   uploaded…". Then create `photobooth/media/processed_full/qr-test.jpg` with a *current* timestamp → a new event
   is created and the photo opens (after its PIN). The previous event now ends at its last photo (archive tooltip).
   (After 2 minutes without the file you get "Keep waiting" / "Browse the gallery".)
7. **Archive (admin):** rename the event, edit its start/end/PIN, hover for the tooltip, delete it (its files are
   removed; copying them back does not bring them back).
8. **Incomplete upload:** a truncated image (e.g. the first half of a JPEG) never appears; once the rest of the
   file is written it shows up automatically.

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
└── api/  events, photos, locate, session, event, photo, settings, image, download, thumbnail (.php), config.php, lib/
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

The PHP app creates `/home/photozrm/photoz-cache/` and `/home/photozrm/photoz-data/` (outside the web root) on
first use.

Resulting production layout:

```
/home/photozrm/
├── photoz-cache/                 created by Photoz (metadata + thumbnails; safe to delete)
├── photoz-data/                  created by Photoz: events.json (names, dates, PINs), session key, PIN attempts
└── photoz.robbmaclean.com/
    ├── index.html, *.js, *.css, favicon.svg, .htaccess, robots.txt
    ├── api/                      PHP API (+ config.local.php with your admin PIN)
    └── photobooth/               managed by Photobooth-App/rclone — never touched by deployments
        └── media/processed_full/ uploaded photos and collages
```

### After the first deployment

1. **Set your admin PIN** within 24 hours: sign in with `1234` (footer 🔒 Admin), then admin menu → **App settings**
   → Change admin PIN (the default `1234` is public in this repo). Alternatively create `api/config.local.php`.
2. Visit https://photoz.robbmaclean.com/ — you are asked for a PIN; enter the admin PIN to see the photos.
3. Check https://photoz.robbmaclean.com/photobooth/ returns **404** and
   https://photoz.robbmaclean.com/api/events.php returns JSON.
4. Open **Photo archive** (admin menu), name the events if you like, and note each event's PIN for your guests.
5. Open one photo with `https://photoz.robbmaclean.com/?photo=<an existing filename>`.
6. In Photobooth-App set **Manual Public Link** to `https://photoz.robbmaclean.com/?photo={filename}` (optionally
   `&pin=<event PIN>`, together with *PIN for new events* in App settings), take a test photo and scan the QR code.

### Automated deployment (GitHub Actions)

[.github/workflows/ci-deploy.yml](.github/workflows/ci-deploy.yml) runs on GitHub's free runners (unlimited for
public repositories):

| Trigger | What happens |
| --- | --- |
| Push to `main` | Version (GitVersion) → tests → build → Apache/PHP smoke test → **deploy** over SFTP → live-site check → tag `vX.Y.Z`. |
| Manual (any branch) | Actions tab → **CI / Deploy** → **Run workflow** → pick a branch. Same steps; branches get a pre-release version like `1.3.0-my-branch.1`. |

The deploy uses `lftp mirror --reverse` **without `--delete`**: it only uploads/overwrites files, so
`photobooth/`, `api/config.local.php` and old bundles on the server are never removed. `index.html` is uploaded
last so visitors never load a page that points at bundles that aren't there yet. The server's SSH host key is
verified on every connection.

**One-time setup** (GitHub → repository **Settings → Environments → New environment** → `production`), then add
these **environment secrets**:

| Secret | Value |
| --- | --- |
| `SFTP_HOST` | `photoz.robbmaclean.com` |
| `SFTP_USERNAME` | `photozrm` |
| `SFTP_PASSWORD` | the SFTP password (or use `SFTP_PRIVATE_KEY` instead, see below) |
| `SFTP_KNOWN_HOSTS` | the server's SSH host keys — output of the command below |

```sh
docker run --rm ubuntu:24.04 sh -c "apt-get update -qq >/dev/null && apt-get install -y -qq openssh-client >/dev/null && ssh-keyscan photoz.robbmaclean.com 2>/dev/null | grep -v '^#'"
```

Optional: environment **variable** `SFTP_REMOTE_PATH` (default `/home/photozrm/photoz.robbmaclean.com`). You can
also add **Required reviewers** to the `production` environment if you want to approve each deploy.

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
`collageWindowSeconds` and `newEventPin`; everything else is file-only.

| Key | Default | Meaning |
| --- | --- | --- |
| `adminPin` | `1234` | **Change this.** Master PIN: unlocks all events and the admin tools |
| `mediaDir` | `<site>/photobooth/media/processed_full` | Folder with processed photos/collages |
| `apiUrl` | `api` | Site-relative API path |
| `cacheDir` | `<site>/../photoz-cache` | App-owned cache outside the web root (`null` disables) |
| `dataDir` | `<site>/../photoz-data` | App-owned data (events, session key, PIN attempts); must be writable |
| `timeZone` / `eventEndHour` | `America/Los_Angeles` / `6` | A new event ends at 6:00 the next morning in this zone (keep the frontend `timeZone` in sync) |
| `eventPinDigits` | `4` | Length of generated event PINs (4–9) |
| `newEventPin` | `''` (random) | Fixed PIN for new events, e.g. to put `&pin=` in the QR link before the event exists |
| `adminSessionMinutes` / `eventSessionDays` | `15` / `400` | How long admin mode / a guest (event PIN) unlock lasts |
| `collageWindowSeconds` | `30` | Max seconds between a collage and the original shots it was made from |
| `pinAttemptsPerIp` / `pinAttemptWindowMinutes` | `8` / `15` | Wrong PINs allowed per IP address per window |
| `pinAttemptsGlobal` / `pinGlobalLockoutMinutes` | `30` / `60` | Wrong PINs per hour site-wide before a lockout (doubles on repeats, max 24 h) |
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

- `GET api/events.php` → events newest first + `activeEventId` + `admin`/`adminExpiresAt`. Admins get all events with
  PINs; others only the current event and the events their browser unlocked.
- `GET api/photos.php?event={id}` → `{ "photos": Photo[] }` newest first (collages list `originalIds`,
  originals have `collageId`), with `ETag`; `304` when unchanged;
  `401 locked` without a PIN unlock.
- `GET api/locate.php?photo={filename}` → `{ "eventId" }` (QR links), `404` while not uploaded.
- `GET|POST api/session.php` → guest sign-in `{ "pin", "eventId" }` (event PIN only), admin sign-in
  `{ "pin", "admin": true }` (admin PIN only), `{ "action": "lock" }` to end admin mode, `{ "action": "forget", "eventId" }` for guest sign-out.
- `POST api/event.php` (admin) → `{ "id", "action": "update", "name", "start", "end", "pin"? }` or `{ "id", "action": "delete" }`.
- `GET|POST api/settings.php` (admin) → app settings; POST any subset plus write-only `adminPin`.
- `POST api/photo.php` (admin) → `{ "photo", "action": "delete" }` (a collage also deletes its originals).
- `GET api/image.php|download.php|thumbnail.php?photo={filename}&v={revision}` → original / attachment /
  JPEG thumbnail, each only after a PIN unlock for the photo's event.
- Errors → `{ "error": { "code", "message" } }`.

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

- **Photos require a PIN.** Listings, originals, downloads and thumbnails are only served by PHP after checking
  the signed session cookie (HttpOnly, SameSite=Strict, Secure on HTTPS; `Cache-Control: private`). Everything
  under `photobooth/` returns 404, so knowing the folder URL is not enough. Only the API endpoints are reachable
  under `api/`. Rules live in the web-root `.htaccess`, *not* inside `photobooth/` where sync could delete them.
- **PIN strength:** 4-digit PINs are light protection. Guessing is throttled: 8 wrong PINs per IP per 15 minutes,
  and 30 wrong PINs site-wide per hour trigger a site-wide lockout of 1 h that doubles on repeats (max 24 h), so
  only a few dozen guesses per day are possible. A correct PIN never resets the counters. The public default admin
  PIN (`1234`) is refused on the server 24 h after installation and the deploy workflow warns while it still works.
- Without a PIN, `api/events.php` only reveals the current event's name, dates and photo count; the archive,
  event PINs and App settings are admin-only.
- A guest unlock lasts 400 days in that browser; admin mode lasts 15 minutes by default (or until **Exit admin mode**) and then
  falls back to the browser's guest unlocks. A PIN in a link (`?pin=`) is removed from the address bar after use,
  but anyone who can read the QR code/link can use it — treat it like the event PIN itself.
- Filenames are identifiers: strict allow-list pattern, no paths, no `..`, no symlinks, approved extensions only,
  resolved path must stay inside the media folder.
- Nothing inside `photobooth/` can execute (`SetHandler default-handler` + sandboxing CSP).
- Photoz only reads uploaded files, **except** the admin "delete event" / "delete photo" actions, which delete
  those photo files (validated names directly inside `processed_full/` only). Caches and data live outside `photobooth/`.
- No stack traces, absolute paths or configuration are exposed; errors are generic JSON.
- Downloads use `Content-Disposition: attachment` and `X-Content-Type-Options: nosniff`.
- HTTPS redirect, `noindex` headers, no analytics, tracking or third-party scripts.
- The project contains no SFTP credentials. The admin PIN default is public — override it on the server.

## Troubleshooting

| Symptom | Things to check |
| --- | --- |
| Gallery empty in production | Unlock with the admin PIN first. Check the files are in `processed_full/` on the server (via SFTP — direct URLs are 404 by design). Filenames must start with a letter/digit and contain only letters, digits, space, `. _ - ( ) ~ +`. |
| "We can't reach the gallery" | Open `/api/events.php` directly; `503 media_unavailable` means `mediaDir` is wrong/unreadable; `500` often means `photoz-data/` is not writable. PHP errors are in the DreamHost error log. |
| "Too many tries" on the PIN prompt | Wrong-PIN throttle (15 min per IP, or a site-wide lockout of up to 24 h). Delete `photoz-data/pin-attempts.json` on the server to reset. |
| "The default admin PIN is disabled" | Set `adminPin` in `api/config.local.php` on the server (or change it in App settings within the first 24 h). |
| Sign everyone out (e.g. after changing the admin PIN) | Delete `photoz-data/session-key.json`; all browsers must enter PINs again. |
| Forgot the admin PIN | A PIN set in App settings is in `photoz-data/settings.json` (`adminPin`); otherwise see `api/config.local.php`. Edit or remove it there via SFTP. |
| Photos in the wrong event | As admin, edit the events' start/end in the archive. Photos outside every range are listed as a count in the archive. |
| Deleted photos should come back | Remove their names from `"deleted"` in `photoz-data/events.json` (files must be re-uploaded). |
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
- Generated thumbnails of deleted photos are not cleaned up automatically (delete `photoz-cache/` occasionally if
  disk space matters).
- Sharing shares the gallery link (not the image file). On iPhone, press and hold the full-size photo to save it
  to Photos, or use Download.
- Swipe left/right switches photos in the viewer; pinch-zoom uses the browser's native page zoom.
- One QR code = one photo. Events group photos by time ("bursts"), not by booth session.
- Event dates are shown in the booth's time zone (`America/Los_Angeles`), regardless of the visitor's location.
- Collage detection relies on size: a collage with exactly the same pixel size as the camera shots is shown as an
  ordinary photo, and shots taken > `collageWindowSeconds` before it are not treated as its originals.
- Every image request goes through PHP (needed for PIN protection) — fine at photo-booth scale, but slower than
  Apache serving static files.
- Deleting an event also deletes its files from the server; if Photobooth-App re-syncs them they stay hidden,
  but they still use disk space.
