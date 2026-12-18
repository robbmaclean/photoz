# Photoz

A small, mobile-friendly photo booth gallery for **https://photoz.robbmaclean.com/**.

Photobooth-App (on a Raspberry Pi) uploads processed photos and collages with rclone/SFTP into
`photobooth/media/processed_full/` on DreamHost. Photoz shows them newest first, updates live without a
browser refresh, opens full-size photos with **Download** and **Share** buttons, and opens the right photo
directly from the booth's QR code (`/?photo={filename}`) — waiting for it if the upload hasn't finished yet.

> **Public gallery:** anyone who can reach the website can browse every approved photo. There are no
> accounts or passwords. `robots.txt`, a `noindex` meta tag and an `X-Robots-Tag` header ask search
> engines not to index the site, but that is a request, not access control.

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
4. Check that `https://photoz.robbmaclean.com/photobooth/` returns 404 and `/api/photos.php` returns photo data.
5. Set Photobooth-App's Manual Public Link to `https://photoz.robbmaclean.com/?photo={filename}`.

See [Production build & deployment](#production-build--deployment) for details.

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
Browser (Angular SPA)
   │  polls GET api/photos.php every 3 s (If-None-Match → usually "304 Not Modified")
   │  <img> thumbnails: api/thumbnail.php?photo=…   full size: photobooth/media/processed_full/…
   ▼
Apache (.htaccess)  ── SPA fallback · allow-list for API + approved images · security headers
   │
   ├── api/*.php  ── PhotoLibrary scans processed_full/, validates files, returns JSON
   │                 MetadataCache + thumbnails → ../photoz-cache/ (outside the web root)
   └── photobooth/media/processed_full/   ← written only by Photobooth-App/rclone (read-only to Photoz)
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
- **URL is the viewer state.** `/?photo={filename}` is the QR link, the share link and the in-app viewer URL, so
  back/forward open and close the viewer without page reloads.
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
│       ├── gallery/           gallery page (grid, deep-link waiting logic)
│       └── viewer/            full-screen <dialog> viewer, share helper
├── backend/
│   ├── public/                mirrors the production web root (minus the Angular build)
│   │   ├── .htaccess          Apache rules (SPA, allow-lists, headers)
│   │   ├── robots.txt
│   │   └── api/               photos.php · download.php · thumbnail.php · config.php · lib/
│   ├── tests/                 PHPUnit tests
│   └── Dockerfile             PHP 8.4 + Apache (dev, preview and test runner)
├── contracts/                 JSON Schemas for the API (single source of truth) + example
├── photobooth/media/processed_full/   local development photos (git-ignored)
├── samples/                   non-personal sample images for local testing
├── tools/                     build-deploy.sh, smoke-test.sh, make-sample-photos.php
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
| http://localhost:4200/ | Angular dev server with hot reload (proxies `/api` and `/photobooth` to the backend) |
| http://localhost:8081/api/photos.php | PHP/Apache backend directly |

- Frontend edits hot-reload; PHP edits apply on the next request.
- Stop with `Ctrl+C` (or `docker compose down`). Ports can be changed by copying `.env.example` to `.env`.

### Adding local test photos

Copy JPEG/PNG files into `photobooth/media/processed_full/`. Non-personal samples are provided:

```sh
# Windows PowerShell
Copy-Item samples\* photobooth\media\processed_full\
# macOS / Linux
cp samples/* photobooth/media/processed_full/
```

They appear in the open gallery within a few seconds (2 s settle period + 3 s poll).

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
overlap, back-off, hidden-tab pause), deep links (direct open, URL encoding, waiting, timeout/retry, API
failures), the viewer (open/close/keyboard) and the API contract. Backend tests cover discovery, filtering,
sorting, ETags/304, incomplete and invalid images (including multi-stage writes), settle periods, unsafe
filenames/path traversal, empty/missing directories, downloads, thumbnails and JSON Schema validation.

### Production-like check (Apache + PHP 8.4, no Angular dev server)

```sh
docker compose run --rm build                              # creates dist/deploy/
docker compose --profile preview up -d --build preview     # serves it at http://localhost:8080/
docker compose run --rm smoke                              # HTTP smoke test of SPA routing, API, security rules
docker compose --profile preview down
```

### Manual end-to-end checklist

With `docker compose up --build` running and http://localhost:4200/ open:

1. **Live update:** copy `samples/sample-01-collage.jpg` to `photobooth/media/processed_full/live-test.jpg` —
   it appears at the top within ~5 s without refreshing.
2. Click it → full-size viewer. Use **Download** (original file) and **Share** (native share sheet, or the link is
   copied to the clipboard). Browser back closes the viewer.
3. Open http://localhost:4200/?photo=live-test.jpg in a new tab → the viewer opens immediately.
4. Delete `live-test.jpg` → it disappears from the gallery within a few seconds.
5. **QR before upload:** open http://localhost:4200/?photo=qr-test.jpg → "Your photo is being uploaded…".
   Then copy a sample to `photobooth/media/processed_full/qr-test.jpg` → the viewer opens it automatically.
   (After 2 minutes without the file you get "Keep waiting" / "Browse the gallery".)
6. **Incomplete upload:** a truncated image (e.g. the first half of a JPEG) never appears; once the rest of the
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
└── api/  photos.php, download.php, thumbnail.php, config.php, lib/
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

The PHP app creates its cache at `/home/photozrm/photoz-cache/` (outside the web root) on first use.

Resulting production layout:

```
/home/photozrm/
├── photoz-cache/                 created by Photoz (metadata + thumbnails; safe to delete)
└── photoz.robbmaclean.com/
    ├── index.html, *.js, *.css, favicon.svg, .htaccess, robots.txt
    ├── api/                      PHP API (+ optional config.local.php)
    └── photobooth/               managed by Photobooth-App/rclone — never touched by deployments
        └── media/processed_full/ uploaded photos and collages
```

### After the first deployment

1. Visit https://photoz.robbmaclean.com/ — photos should appear.
2. Check https://photoz.robbmaclean.com/photobooth/ returns **404** and
   https://photoz.robbmaclean.com/api/photos.php returns JSON.
3. Open one photo with `https://photoz.robbmaclean.com/?photo=<an existing filename>`.
4. In Photobooth-App set **Manual Public Link** to `https://photoz.robbmaclean.com/?photo={filename}`, take a
   test photo and scan the QR code.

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
<?php return ['settleSeconds' => 5, 'thumbnails' => false];
```

| Key | Default | Meaning |
| --- | --- | --- |
| `mediaDir` | `<site>/photobooth/media/processed_full` | Folder with processed photos/collages |
| `mediaUrl` | `photobooth/media/processed_full` | Site-relative URL of that folder |
| `apiUrl` | `api` | Site-relative API path |
| `cacheDir` | `<site>/../photoz-cache` | App-owned cache outside the web root (`null` disables) |
| `extensions` | `jpg, jpeg, png` | Publishable file types |
| `settleSeconds` | `2` | A file must be unchanged this long before it is shown |
| `minBytes` | `1024` | Smaller files are treated as incomplete |
| `thumbnails` / `thumbnailMaxSize` / `thumbnailQuality` | `true` / `720` / `80` | Gallery thumbnail generation |

If you change `mediaUrl`/the folder name, update the matching `photobooth/media/processed_full` rule in
`backend/public/.htaccess` too.

**Frontend** — [frontend/src/app/photoz.config.ts](frontend/src/app/photoz.config.ts) (rebuild after changes):
`appName`, `apiBaseUrl`, `pollIntervalMs` (3000), `maxRetryDelayMs` (30000), `deepLinkTimeoutMs` (2 min),
`pageSize` (60).

**Docker** — `.env` (copy from `.env.example`) only changes host ports.

Development and production use identical relative URLs, so no environment-specific settings are needed.

## API contract

JSON Schemas in [contracts/](contracts/README.md) are the single source of truth:

- `GET api/photos.php` → `{ "photos": Photo[] }` newest first, with `ETag`; `304` when unchanged.
- `GET api/download.php?photo={filename}&v={revision}` → original file as an attachment.
- `GET api/thumbnail.php?photo={filename}&v={revision}` → cached JPEG thumbnail.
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
   re-validated automatically, while unchanged files aren't re-read.

Limitations: a file corrupted in the *middle* but with intact header and trailer would pass (no full decode, to
keep shared-hosting CPU low). Photo order uses the file modification time preserved by rclone (normally the time
Photobooth-App created the image), with the filename as a tiebreaker.

## Security & privacy

- Only the three API endpoints and approved images in `photobooth/media/processed_full/` are reachable; every
  other path under `photobooth/` and `api/` returns 404 (enforced by `.htaccess` in the web root, *not* inside
  `photobooth/` where sync could delete it). Directory listings are off; dotfiles are blocked.
- Filenames are identifiers: strict allow-list pattern, no paths, no `..`, no symlinks, approved extensions only,
  resolved path must stay inside the media folder.
- Nothing inside `photobooth/` can execute (`SetHandler default-handler` + sandboxing CSP for media responses).
- Uploaded files are only read — never modified, moved or deleted. Caches live outside `photobooth/`.
- No stack traces, absolute paths or configuration are exposed; errors are generic JSON.
- Downloads use `Content-Disposition: attachment` and `X-Content-Type-Options: nosniff`.
- HTTPS redirect, `noindex` headers, no analytics, tracking or third-party scripts.
- The project contains no SFTP or other credentials.

## Troubleshooting

| Symptom | Things to check |
| --- | --- |
| Gallery empty in production | Does `https://…/photobooth/media/processed_full/<file>` exist? Verify the folder name on the server (`processed_full`). Filenames must start with a letter/digit and contain only letters, digits, space, `. _ - ( ) ~ +`. |
| "We can't reach the gallery" | Open `/api/photos.php` directly; `503 media_unavailable` means `mediaDir` is wrong/unreadable. PHP errors are in the DreamHost error log. |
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
- One QR code = one photo; session grouping is out of scope.
