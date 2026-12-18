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
- Never use real personal photos in tests or upload them anywhere; use `samples/` or generated images.

## Hard constraints (from the requirements)

- **Docker is the only dev/build/test environment.** Never run or install node, npm, ng, php or composer on the
  host. Use `docker compose ...` for everything. The host is Windows (PowerShell), but nothing may depend on a
  host OS; keep paths relative and scripts inside containers.
- **Production = DreamHost Shared Unlimited**: static Angular build + PHP 8.4 + Apache `.htaccess`. No Node
  server, no database, no WebSockets/SSE, no background processes, no Redis/queues, no paid services.
- **`photobooth/` is externally managed** by Photobooth-App + rclone (may delete/replace files). Never put code,
  config, caches or metadata in it; never modify, move or delete uploaded photos; deployments must never
  overwrite or remove it. Security rules live in the web-root `.htaccess`, not inside `photobooth/`.
- **Security:** treat `?photo=` filenames as identifiers, not paths; prevent traversal and symlink escape; only
  approved processed images and the 3 API endpoints are publicly reachable; no stack traces, absolute paths or
  config exposure; nothing executable in the media directory; noindex everywhere; no analytics/tracking.
- **Frontend rules:** latest Angular, standalone components, signals, strict TypeScript, plain CSS, inline SVG
  icons. No Angular Material/Bootstrap/Tailwind/NgRx/Nx, no SSR.
- **Backend rules:** native PHP 8.4, no framework, read-only access to uploaded media, filesystem is the source
  of truth (no state between requests).
- **Out of scope** unless the owner asks: accounts/auth, admin pages, database, session grouping, likes,
  comments, analytics, printing, retention/deletion, photo editing.

## Current implementation (what exists and why)

### Stack and versions (pinned)
- Node `26.15.1-trixie-slim` image, Angular 22.3, TypeScript 6.0, Vitest 5 (Angular `@angular/build:unit-test`).
- `php:8.4.29-apache` with GD + EXIF, `composer:2.11.4`; PHPUnit 12 and `justinrainbow/json-schema` are dev-only.
- Lock files (`frontend/package-lock.json`, `backend/composer.lock`) are committed.

### Layout
- `frontend/src/app/`
  - `photoz.config.ts` — frontend settings (`pollIntervalMs` 3000, `maxRetryDelayMs` 30000,
    `deepLinkTimeoutMs` 2 min, `pageSize` 60, `apiBaseUrl` `api`).
  - `photos/photo.model.ts` — TS mirror of the contract. `photo-api.ts` — native `fetch` with
    `If-None-Match`/304 (`cache: 'no-store'`). `photo-store.ts` — polling store (signals; never overlapping
    requests; pauses when `document.hidden`; exponential back-off; `status` = loading/ready/error, `connection`
    = live/reconnecting/paused). `photo-list.ts` — `mergePhotos` (reuses unchanged objects so DOM/images are not
    re-rendered; returns the same array when nothing changed), `comparePhotos` (takenAt desc, filename desc),
    `findRequestedPhoto` (exact match, then case/extension-insensitive).
  - `gallery/gallery-page.*` — the only route. Justified-row grid via CSS `--ar` flex sizing (no cropping),
    incremental rendering by `pageSize` with an IntersectionObserver sentinel, Safari scroll-anchor fallback,
    deep-link state machine (`loading` → `photo` | `waiting` → `timeout` with "Keep waiting"). The timeout effect
    depends only on a boolean computed so gallery updates don't restart it.
  - `viewer/photo-viewer.*` — native `<dialog>` modal (focus trap, Escape via `cancel`), blurred thumbnail
    placeholder, load-error state with cache-busting retry, arrow keys + swipe navigation, Download link and
    Share (`viewer/share.ts`: Web Share API → clipboard fallback).
  - **URL is the viewer state**: `/?photo={id}` (bound with `withComponentInputBinding`). Opening from the
    gallery pushes history (close = `Location.back()`); stepping uses `replaceUrl`; closing a direct deep link
    navigates to `/` with `replaceUrl`.
- `backend/public/` mirrors the production web root (minus the Angular build):
  - `.htaccess` — HTTPS redirect for real domains, dotfile block, allow-list
    `photobooth/media/processed_full/<safe name>.(jpe?g|png)` and `api/(photos|download|thumbnail).php`,
    everything else under `photobooth/` and `api/` → 404, SPA fallback to `index.html` (asset-like misses get a
    real 404), `SetHandler default-handler` + sandbox CSP under `/photobooth/`, security + `X-Robots-Tag` headers,
    caching (hashed bundles immutable, `index.html` no-cache).
  - `api/config.php` (+ optional server-only `api/config.local.php`, never deployed) — `mediaDir`, `mediaUrl`,
    `apiUrl`, `cacheDir` (`<site>/../photoz-cache`, outside web root), `extensions`, `settleSeconds` 2,
    `minBytes` 1024, thumbnail settings.
  - `api/lib/` (blocked by its own `.htaccess`): `PhotoLibrary` (discovery, filename allow-list regex, no `..`,
    no symlinks, realpath must stay in mediaDir), `ImageValidator` (getimagesize + JPEG EOI / PNG IEND tail check,
    EXIF orientation swaps width/height), `MetadataCache` (JSON keyed by size-mtime-ctime-inode fingerprint,
    atomic write-then-rename), `Thumbnailer` (GD, ≤720 px JPEG, cached in `cacheDir/thumbnails`, 302 to the
    original if unavailable), `Api` (endpoint logic returning `Response` values; ETag tolerates `-gzip` suffixes
    and weak tags), `Response` (streams files from one open handle with its real size), `bootstrap.php`
    (display_errors off, generic JSON 500).
  - Endpoints: `photos.php` (listing + ETag/304, `Cache-Control: no-cache`), `download.php?photo=&v=`
    (attachment), `thumbnail.php?photo=&v=` (immutable cache). Only GET/HEAD (405 otherwise).
- `contracts/` — `photo-list.schema.json`, `error.schema.json`, `examples/`. Changing the API means updating the
  schema, `Photo::toApi`, `photo.model.ts`, and the example; `ContractTest.php` and `photo.model.spec.ts` enforce it.
- `tools/` — `build-deploy.sh` (assembles `dist/deploy/`, fails if `photobooth/` would be included),
  `smoke-test.sh` (21 HTTP checks), `make-sample-photos.php`.
- `samples/` — non-personal generated sample images. `photobooth/` locally is git-ignored except placeholders.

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
- Production paths: web root `/home/photozrm/photoz.robbmaclean.com/`, cache `/home/photozrm/photoz-cache/`.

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
| Frontend tests | `docker compose run --rm frontend npm test` |
| Backend tests | `docker compose run --rm backend composer test` |
| Add/update npm packages | `docker compose run --rm frontend npm install <pkg>` |
| Production build → `dist/deploy/` | `docker compose run --rm build` |
| Production preview (http://localhost:8080) | `docker compose --profile preview up -d --build preview` |
| HTTP smoke test of preview | `docker compose run --rm smoke` |
| Regenerate sample photos | `docker compose run --rm --no-deps -v ./samples:/out -v ./tools:/srv/tools:ro backend php /srv/tools/make-sample-photos.php /out` |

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
- Angular's `Location.path()` returns `?photo=x` (no leading `/`) for query-only URLs on the root route.
- `actions/upload-artifact` skips hidden files by default; the workflow sets `include-hidden-files: true` so `.htaccess` files are deployed (don't remove it).

