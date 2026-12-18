# Photoz - Application Development Requirements

## 1. Project Overview

Build a simple, modern, mobile-friendly photo booth gallery application
named "Photoz" that will be hosted at:

https://photoz.robbmaclean.com/

I have already configured a Raspberry Pi running Photobooth-App
(https://photobooth-app.org/). It uses rclone to automatically upload
photos and collages to my DreamHost web hosting account via SFTP.

The Raspberry Pi, photo booth software, SFTP uploads, and QR code
generation are already working. Do not build or modify any of that
functionality.

The purpose of this project is to provide a publicly accessible photo
gallery where photo booth guests can:

- Browse photos from newest to oldest.
- View photos and collages at full size.
- Download photos to their devices.
- Share photos with other people.
- Scan a QR code displayed by the photo booth and navigate directly
  to the photo they just took.
- See newly uploaded photos appear in the gallery automatically,
  without refreshing the browser.

This is a small personal project. Prioritize simplicity, reliability,
maintainability, and a good user experience over architectural
sophistication.

Avoid overengineering.


## 2. Technology Stack

Use the following technologies:

Frontend:
- Latest stable version of Angular available at project creation.
- TypeScript.
- Standard CSS.
- Angular standalone components.
- Angular signals where appropriate.
- Angular Router for navigation and URL state.

Backend:
- PHP 8.4.
- A minimal REST-style JSON API.
- Native PHP functionality wherever practical.
- No PHP framework.
- No database.

Development and build environment:
- Docker.
- Docker Compose.
- Containerized Node.js, npm, Angular CLI, PHP, and Apache.
- Git.

Production environment:
- DreamHost Shared Unlimited hosting.
- PHP 8.4.
- Apache.
- Compiled static Angular application.
- HTTPS.
- Deployment via SFTP.

The production hosting environment does not support long-running
Node.js applications, Docker containers, or WebSocket servers.

Do not introduce any additional hosting services or recurring costs.


## 3. General Development Principles

- Keep the application small and easy to understand.
- Use idiomatic, modern Angular patterns.
- Prefer built-in browser and framework functionality.
- Minimize third-party dependencies.
- Avoid unnecessary abstractions.
- Keep configuration straightforward.
- Use sensible defaults.
- Keep frontend and backend responsibilities clearly separated.
- Use meaningful names for files, classes, functions, and variables.
- Enable strict TypeScript checking.
- Document non-obvious architectural decisions.
- Do not introduce technologies solely because they are popular.

Do not use Angular Material, Bootstrap, Tailwind, Nx, NgRx, Laravel,
Symfony, or similar frameworks unless there is an exceptionally
compelling reason. The application should not require them.

Do not use Angular server-side rendering.


## 4. Suggested Repository Structure

Organize the project approximately as follows:

photoz/
    frontend/
        Angular application and frontend tests

    backend/
        PHP API and backend tests

    contracts/
        Shared API contracts and data model definitions

    photobooth/
        media/
            processed_full/
                Local development photo files

    dist/
        Generated production deployment artifacts

    docker-compose.yml
    .env.example
    .gitignore
    README.md

Additional Dockerfiles and configuration files may be organized
wherever appropriate.

This structure is a guideline, not a rigid requirement. Adjust it
if necessary to follow standard Angular and Docker conventions.

Keep everything in a single Git repository.

Exclude actual photo booth photos, credentials, environment-specific
secrets, node_modules, caches, and generated build artifacts from Git.

Include a small set of non-personal test image fixtures if useful.


## 5. Docker and Local Development Requirements

Docker must be the primary development and build environment, not
merely an optional way to run the application.

The developer must NOT be required to install any of the following
directly on the host machine:

- Node.js
- npm
- Angular CLI
- PHP
- Composer
- Apache

The only required development infrastructure should be Docker with
Docker Compose and Git.

The development environment must work on:

- Windows with Docker Desktop using Linux containers.
- macOS with Docker Desktop.
- Linux with Docker and Docker Compose.
- ARM64 and AMD64 systems where practical.

The primary development machine will initially be a Windows laptop
running VS Code and GitHub Copilot.

Do not make assumptions about the host operating system. Avoid
hardcoded absolute host filesystem paths, macOS-specific commands,
Windows-specific commands, or dependencies on host shell scripts.

Use relative paths and platform-independent Docker Compose
configuration.

The development environment should contain at least:

Frontend container:
- A supported Node.js LTS version compatible with the chosen Angular
  version.
- Compatible npm version.
- Angular CLI installed through project dependencies.
- Angular development server.
- Hot reloading.
- Exposed on localhost:4200.

Backend container:
- PHP 8.4.
- Apache.
- Required PHP extensions.
- PHP API.
- Automatic reflection of PHP source changes.
- Access to the local photo directory.

The Angular development server should proxy API and media requests
to the backend so that the browser uses a single origin.

Avoid unnecessary CORS configuration.

Use bind mounts for source code and development photos.

Use Docker-managed volumes for node_modules and other dependencies
where appropriate to avoid host/container dependency conflicts.

Ensure that filesystem change detection works reliably with Docker
Desktop on Windows and macOS.

Pin compatible runtime versions and commit dependency lock files.
Do not rely on an unpinned "latest" Docker image for reproducible
builds.

Project initialization, dependency installation, dependency updates,
testing, and production builds must all be possible through containers.

The desired development startup command is:

    docker compose up --build

After running that command, the developer should be able to open:

    http://localhost:4200/

The developer should be able to copy a new image into the local
photobooth/media/processed_full/ directory and see it automatically
appear in the running gallery within a few seconds.

No Raspberry Pi or remote SFTP connection should be necessary for
local development.


## 6. Production Hosting and Filesystem Structure

The production website is already configured at:

https://photoz.robbmaclean.com/

The DreamHost document root is:

/home/photozrm/photoz.robbmaclean.com/

Photobooth-App is configured to synchronize its files into:

/home/photozrm/photoz.robbmaclean.com/photobooth/

The anticipated production structure is:

photoz.robbmaclean.com/
    index.html
    Compiled Angular JavaScript files
    Compiled Angular CSS files
    Other Angular build assets
    .htaccess
    api/
        PHP API files
    photobooth/
        media/
            processed_full/
                Uploaded photos and collages
            Other Photobooth-App-managed directories

The actual uploaded directory structure should be verified against
the working Photobooth-App installation.

The media directory and its relevant subdirectories should be
configurable rather than hardcoded throughout the application.

IMPORTANT:

Photobooth-App and rclone manage the contents of the photobooth/
directory. Their synchronization behavior may include deleting or
replacing files.

The entire photobooth/ directory must be treated as externally
managed storage.

- Never place application code inside photobooth/.
- Never place application-generated metadata inside photobooth/.
- Never modify, rename, move, or delete uploaded photos.
- Never overwrite or remove photobooth/ during deployment.
- The application should treat uploaded media as read-only.
- Any application-generated caches or metadata must live outside
  the synchronized directory.
- The gallery must recover gracefully if Photobooth-App adds,
  modifies, or removes photos.

I am intentionally using the existing DreamHost SFTP user rather
than creating a separate restricted upload account.

Filesystem separation is therefore important even though the SFTP
user technically has access to the entire website.


## 7. Photo Gallery Requirements

The main page should be a responsive gallery displaying processed
photos and collages.

Requirements:

- Display newest photos first.
- Automatically discover newly uploaded photos.
- Preserve each image's original aspect ratio.
- Support traditional tall, narrow photo booth strips.
- Support landscape and portrait photos and collages.
- Do not crop photos simply to achieve uniform gallery dimensions.
- Use a responsive grid layout.
- Provide a small download icon button associated with each image.
- Clicking the image opens the full-size photo viewer.
- Clicking the download button downloads the image without opening
  the viewer.
- Lazy-load images where appropriate.
- Avoid unnecessary image requests.
- Avoid re-rendering or reloading existing images when new ones
  arrive.
- Preserve the user's scroll position where practical.
- Provide a friendly empty-gallery state.
- Provide a friendly error state if the backend is unavailable.

Only completed, approved processed images should appear in the
public gallery.

Do not include individual unprocessed camera captures, temporary
files, configuration files, or internal Photobooth-App assets.

Support common image formats used by Photobooth-App, particularly
JPEG and PNG.

Use reliable photo timestamps or metadata to determine chronological
ordering. Account for the possibility that rclone preserves original
file modification timestamps.

Use a deterministic secondary sorting criterion when timestamps
are identical.

The gallery should remain reasonably performant as the number of
photos grows. Do not load every full-resolution image simultaneously.
Introduce lightweight pagination or incremental loading if needed,
but avoid unnecessary infrastructure.


## 8. Full-Size Photo Viewer

When a user clicks a gallery image, open a full-size photo viewer
within the Angular single-page application.

The viewer may be implemented as a dedicated view, lightbox, or
full-screen overlay, whichever results in the cleanest experience.

Requirements:

- Display the photo at the largest practical size.
- Preserve the original aspect ratio.
- Never crop the full-size photo.
- Provide a prominent download button.
- Provide a clearly visible way to return to the gallery.
- Support the browser's back and forward buttons.
- Support keyboard navigation and Escape where appropriate.
- Work well on mobile devices.
- Provide an appropriate loading state while the full-resolution
  image loads.
- Download the original uploaded image without recompression or
  loss of quality.

Include a Share button using the browser's native Web Share API
where supported.

Provide a sensible fallback, such as copying the photo's public
gallery link to the clipboard, when native sharing is unavailable.

Opening or closing the viewer must not require a full page reload.

New gallery photos arriving while someone is viewing a photo
should not interrupt or close the current viewer.


## 9. QR Code Integration and Deep Linking

Photobooth-App supports generating QR codes with dynamic URLs that
include the filename of the processed photo or collage.

The final URL format will be:

https://photoz.robbmaclean.com/?photo={filename}

Photobooth-App substitutes the actual filename for {filename}.

Example:

https://photoz.robbmaclean.com/?photo=example-photo.jpg

The Angular application must support this URL format.

When a visitor opens a URL containing the photo query parameter:

1. Read the requested filename.
2. Determine whether the requested photo exists and is ready.
3. Automatically open that photo in the full-size viewer.
4. Provide immediate access to the download and share buttons.
5. Allow the user to return to the main gallery.

The user must not have to search through the gallery to find the
photo they just took.

There may be a delay between Photobooth-App displaying the QR code
and rclone finishing the upload.

If the requested photo is not available yet:

- Display a friendly waiting message, such as:
  "Your photo is being uploaded..."
- Continue checking for the requested photo automatically.
- Open it as soon as it becomes available.
- Do not require a manual browser refresh.
- Provide a sensible timeout, retry option, and way to return to
  the gallery if the photo never becomes available.

Handle URL encoding correctly.

Treat the filename as an identifier, not as an arbitrary filesystem
path.

A maliciously constructed URL must never allow access to files
outside the approved photo directory.

Each photo should have a shareable deep link using this same URL
format.

For now, a QR code identifies one processed photo or collage.
Grouping multiple files into photo booth sessions is outside the
initial project scope.


## 10. Near Real-Time Gallery Updates

The gallery should update automatically when new photos finish
uploading to the server.

Because production is hosted on DreamHost shared hosting, do not
implement WebSockets, persistent server processes, or server-sent
events.

Instead, implement lightweight HTTP polling.

Requirements:

- Poll the PHP API approximately every 3 seconds while the
  application is visible.
- Make the polling interval easy to configure.
- Detect newly available photos.
- Insert new photos in the correct chronological position.
- Detect removed or modified photos.
- Update the gallery without refreshing the page.
- Avoid duplicate gallery entries.
- Avoid overlapping polling requests.
- Avoid flickering or rebuilding the entire gallery unnecessarily.
- Preserve the user's active photo viewer and scroll position.
- Pause or substantially reduce polling when the browser tab is
  hidden.
- Refresh promptly when the browser tab becomes visible again.
- Recover gracefully from temporary network failures.
- Use sensible retry delays or backoff after repeated failures.

Use HTTP conditional requests with ETags or an equivalent efficient
change-detection mechanism wherever practical.

When nothing has changed, the backend should be able to return a
small response, ideally HTTP 304 Not Modified, instead of repeatedly
transmitting the entire gallery listing.

Ensure browser and server caching behavior does not prevent new
photos from appearing promptly.

Keep polling efficient enough for multiple simultaneous visitors
on a shared hosting environment.

Do not introduce a database, Redis, queue, background worker, or
other infrastructure for this functionality.


## 11. PHP Backend Requirements

Build a small PHP 8.4 backend using standard PHP functionality.

The backend is responsible for:

- Discovering processed photos in the configured media directory.
- Determining which photos are suitable for public display.
- Returning photo metadata as JSON.
- Supporting efficient gallery polling.
- Supporting access to an individual photo's metadata if needed.
- Supporting safe image downloads.
- Returning appropriate HTTP status codes and error responses.

The filesystem is the source of truth.

The backend must not depend on an in-memory state that persists
between HTTP requests.

The application must continue functioning after a server restart
without requiring a database reconstruction or initialization job.

A photo metadata model should contain the information necessary
for the frontend, such as:

- Unique photo identifier.
- Filename.
- Public image URL.
- Download URL, if separate.
- Thumbnail URL, if available.
- Photo timestamp.
- File size.
- Image width and height, if useful and inexpensive to obtain.
- Image revision or modification information, if needed.

Do not expose absolute server filesystem paths to the browser.

Keep the API small and uncomplicated. A single gallery-listing
endpoint and a safe download mechanism may be sufficient.


## 12. Detecting Completed Uploads

This is an important requirement.

Rclone may begin creating a file on the destination server before
the upload is complete. A temporary network interruption could also
leave an incomplete file.

The backend should avoid presenting incomplete or corrupt images
as available photos.

Investigate how the current rclone SFTP backend handles temporary
files and completed uploads.

Prefer reliable upload-completion indicators if available.

Otherwise, implement a pragmatic combination of:

- Excluding temporary and partial-upload filenames.
- Checking file size and stability.
- Allowing a short settling period when appropriate.
- Validating image formats and contents.
- Rechecking files that are not ready yet.

Do not rely solely on the file's existence or modification timestamp.
Rclone may preserve timestamps from the original source files.

Do not assume that reading an image header alone proves that the
entire image uploaded successfully.

The implementation should balance reliability against processing
cost on shared hosting.

If small persistent application-owned metadata or caching is needed
for reliable detection, it is acceptable, provided it does not
require a database and lives outside the synchronized directory.

Document the chosen completion-detection strategy and its
limitations.

Test the behavior when a file is written in multiple stages, as
well as when a complete image is copied into the directory.

An incomplete upload should not appear as a broken gallery image,
and a completed upload should become available automatically.


## 13. Shared API Contracts and Models

The frontend is written in TypeScript and the backend is written
in PHP, so sharing executable TypeScript models directly between
the two applications is not possible.

However, I would like the API contracts to have a single documented
source of truth.

Use a lightweight, language-independent approach, such as:

- JSON Schema; or
- A minimal OpenAPI specification.

Store the contracts in the contracts/ directory.

Keep the corresponding TypeScript interfaces and PHP response
structures consistent with those contracts.

If lightweight generation or validation tooling is useful, it
may be included, but do not introduce an elaborate code-generation
pipeline for such a small application.

Document the API response format and ensure tests detect accidental
contract changes.


## 14. User Interface and Visual Design

The application should have a simple, attractive, modern design.

The visual emphasis should be on the photos rather than the
application itself.

Design direction:

- Minimalist.
- Mobile-first.
- Uncluttered.
- Clean sans-serif typography.
- Neutral colors.
- Generous whitespace where appropriate.
- Subtle borders and visual separators.
- Small, recognizable download icons.
- Clear, prominent buttons in the full-size viewer.
- Minimal navigation.

Use "Photoz" as the application name.

The main gallery does not need elaborate branding, navigation
menus, marketing content, or decorative illustrations.

A small live-update or connection-status indicator is acceptable
if it is useful and unobtrusive.

Use standard CSS and native browser capabilities.

Avoid unnecessary animations, but subtle transitions are fine
if they improve the experience.

Use inline SVG icons or another lightweight approach rather than
adding a large icon library.

The design should work particularly well on an iPhone because
many visitors will arrive by scanning a QR code.

Also support Android devices, tablets, and desktop browsers.

Follow basic accessibility practices:

- Semantic HTML.
- Accessible labels on icon-only buttons.
- Keyboard-accessible controls.
- Visible focus indicators.
- Appropriate contrast.
- Sensible focus management in the photo viewer.
- Adequately sized touch targets.
- Respect reduced-motion preferences.


## 15. Performance Requirements

Keep the application lightweight and responsive.

- Minimize JavaScript bundle size.
- Avoid unnecessary frontend dependencies.
- Avoid unnecessary full-resolution image downloads.
- Lazy-load gallery images.
- Reuse previously loaded images.
- Avoid unnecessary API processing.
- Avoid excessive directory scanning or image decoding.
- Use appropriate HTTP caching.
- Prevent overlapping polling requests.
- Serve images without unnecessary recompression.

If Photobooth-App provides suitable thumbnail images, use them
where practical after verifying their directory structure and
relationship to full-resolution images.

Do not add server-side thumbnail generation unless it is genuinely
needed.

If thumbnail generation becomes necessary, store generated files
outside the Photobooth-App synchronization directory.

The full-size viewer and download functionality must always use
the original uploaded, processed photo.

Optimize for ordinary mobile internet connections.


## 16. Security and Privacy Requirements

This is intentionally a public photo gallery.

Visitors do not need accounts or passwords, and they may browse
photos taken by other visitors.

However, the application must still follow basic security practices.

Requirements:

- Validate all user-controlled inputs.
- Prevent filesystem path traversal.
- Prevent access to arbitrary files.
- Reject unexpected filenames and file types.
- Do not follow filesystem links outside approved directories.
- Do not expose credentials or configuration files.
- Do not expose absolute filesystem paths.
- Do not display PHP stack traces or internal errors publicly.
- Do not expose raw or unprocessed camera captures.
- Prevent execution of uploaded PHP files or other executable
  content within the media directory.
- Disable public directory listing.
- Use HTTPS in production.
- Serve appropriate content types.
- Use safe download response headers.
- Keep API operations read-only with respect to uploaded photos.

Restrict public HTTP access to approved processed images and any
explicitly approved thumbnails. Hiding other files from the Angular
gallery alone is not sufficient.

Use Apache configuration, PHP-controlled media access, or another
simple DreamHost-compatible mechanism to enforce these restrictions.

Do not put security configuration inside the synchronized directory,
where Photobooth-App could delete it.

Discourage search engine indexing through robots.txt and appropriate
robots metadata or HTTP headers.

Understand that search engine exclusion is not access control.

Do not implement user tracking, analytics, advertising, or
third-party tracking scripts.

Do not implement automatic photo deletion or retention policies
in the first version. However, the gallery must correctly reflect
photos removed from the filesystem.

Document that this is a public gallery and that anyone with access
to the website can browse the approved photos.

Do not upload real personal photos to external services as part
of testing or development.


## 17. Production Build and Deployment

The production build must run entirely through Docker.

The developer should not need to install Node.js, npm, Angular CLI,
PHP, or other build tools on the host machine.

Provide a simple, documented command or Docker Compose build
service that:

1. Installs the required dependencies reproducibly.
2. Builds the Angular application for production.
3. Collects the required PHP backend files.
4. Includes necessary Apache configuration.
5. Produces a self-contained deployment directory on the host.

The resulting deployment directory should contain only the files
required by DreamHost to serve the application.

For example:

dist/
    deploy/
        index.html
        Angular build assets
        api/
            PHP files
        .htaccess
        robots.txt
        Other required public assets

Production deployment should be as simple as uploading the
contents of the deployment directory into:

/home/photozrm/photoz.robbmaclean.com/

using FileZilla or another SFTP client.

DreamHost must not require:

- Node.js.
- npm.
- Angular CLI.
- Docker.
- Composer installation on the server.
- Background processes.
- WebSocket servers.
- Database setup.
- Additional paid services.

Configure Apache as necessary to support:

- The Angular single-page application.
- Angular navigation and deep links.
- PHP API endpoints.
- Approved media requests.
- Correct handling of missing files.
- Appropriate caching.
- Security restrictions.

Angular SPA fallback routing must not interfere with API requests
or media requests.

Use relative same-origin URLs for API and media access so that
development and production do not require different hardcoded
hostnames throughout the application.

IMPORTANT:

The deployment process must never overwrite, clear, synchronize,
or delete the existing production photobooth/ directory.

Do not include the development photobooth/ directory or test photos
in the deployment artifact.

Avoid destructive deployment commands that delete unrelated
destination files.

Do not deploy to my actual DreamHost server automatically.
Provide the build artifacts and instructions so I can perform
the deployment myself.


## 18. Configuration

Keep configuration centralized and straightforward.

Configuration should include, where appropriate:

- Application name.
- Processed photo directory.
- Optional thumbnail directory.
- Public media URL.
- API base path.
- Polling interval.
- Upload readiness or settling behavior.
- Supported image formats.
- Deep-link waiting timeout.
- Production and development environment differences.

Provide documented example configuration.

Do not require a large environment-variable configuration system
for such a small application.

Use sensible defaults that match the planned production hosting
environment.

The same application should run locally and in production with
minimal configuration changes.

Do not include SFTP credentials in this project. Photobooth-App
and rclone already handle uploading photos independently.


## 19. Testing Requirements

Include a practical set of automated tests that can be executed
entirely inside Docker containers.

Frontend tests should cover important behavior such as:

- Photo metadata handling.
- Chronological sorting.
- Adding newly discovered photos.
- Updating modified photos.
- Removing deleted photos.
- Avoiding duplicate entries.
- Polling behavior.
- Deep linking through the photo query parameter.
- Waiting for a requested photo to become available.
- Recovery from temporary API failures.
- Opening and closing the photo viewer.

Backend tests should cover:

- Photo discovery.
- File filtering.
- Chronological sorting.
- Valid JSON responses.
- Conditional requests and ETags.
- Detection of incomplete or invalid images.
- Rejection of unsafe filenames.
- Protection against filesystem path traversal.
- Rejection of unapproved file types.
- Empty-directory behavior.
- Missing-file behavior.
- Safe download responses.

Include an integration test or documented manual test that verifies
the complete local workflow:

1. Start Docker Compose.
2. Open the gallery.
3. Copy a new photo into the development media directory.
4. Observe the photo appear without a browser refresh.
5. Open the photo.
6. Download it.
7. Open its deep-link URL.
8. Remove the test photo from the directory.
9. Observe the gallery update automatically.

Also test a QR deep link before the requested file exists, then
complete the upload and verify that the viewer opens automatically.

Verify that the production build works in an Apache/PHP 8.4
environment without the Angular development server.

Keep testing infrastructure proportionate to the size of the
application.


## 20. Documentation Requirements

Create a clear README.md containing:

- Project overview.
- Technology stack.
- Architecture overview.
- Repository structure.
- Development prerequisites.
- Docker Compose startup commands.
- Development URLs.
- How to install or update frontend dependencies.
- How to run tests.
- How to add local test photos.
- How to test live gallery updates.
- How to test QR code deep linking.
- How to build production deployment artifacts.
- How to deploy to DreamHost using SFTP.
- Production directory structure.
- Configuration options.
- API contract location.
- Troubleshooting information.
- Security and privacy considerations.
- Known limitations.

All development commands must assume that Node.js, npm, PHP,
Composer, and Angular CLI are not installed on the host.

Document commands using Docker Compose wherever possible.

Keep documentation concise and practical.


## 21. Existing Photobooth-App Integration Reference

The following information is provided for context. The photo booth
integration is already working and does not need to be implemented
as part of this project.

Photo booth software:
    Photobooth-App
    https://photobooth-app.org/

Upload mechanism:
    rclone using SFTP

Rclone remote name:
    photoz

Photobooth-App Synchronizer remote:
    photoz:

Photobooth-App Synchronizer Subdir:
    photoz.robbmaclean.com/photobooth/

Synchronization:
    Enabled
    Immediate Sync enabled
    Regular Sync enabled
    Built-in Sharepage disabled

Production domain:
    https://photoz.robbmaclean.com/

Anticipated processed image URL structure:
    https://photoz.robbmaclean.com/photobooth/media/processed_full/

The current QR code configuration links directly to the uploaded
image for testing.

After this Angular application has been deployed, I will change
Photobooth-App's Manual Public Link setting to:

    https://photoz.robbmaclean.com/?photo={filename}

The application should be ready to handle that URL format without
requiring any additional development.

Do not attempt to connect to or reconfigure the Raspberry Pi,
rclone, or DreamHost account.

If an integration detail is uncertain, make it configurable and
document how I can verify it.


## 22. Explicitly Out of Scope

Do not implement the following in the initial version:

- User accounts.
- Authentication.
- Authorization roles.
- Password-protected galleries.
- Admin dashboards.
- Database storage.
- WebSocket servers.
- Node.js production backend.
- Persistent background processes.
- Message queues.
- Redis.
- Cloud storage integration.
- External image processing services.
- Automated SFTP uploads.
- Photo editing.
- Image filters.
- Facial recognition.
- Event management.
- Multiple photo booth management.
- Photo session grouping.
- Comments.
- Likes.
- Favorites.
- Social networking features.
- Analytics.
- Advertising.
- Printing functionality.
- Automatic photo retention or deletion.
- Angular server-side rendering.
- Additional paid hosting services.

The goal is a simple photo gallery, not a photo management platform.


## 23. Acceptance Criteria

The project is considered complete when all of the following
conditions are satisfied:

- A developer can clone the repository and start the development
  environment using Docker Compose.

- No host installation of Node.js, npm, PHP, Composer, Apache,
  or Angular CLI is required.

- The development workflow works on Windows and is not dependent
  on macOS-specific tooling.

- The Angular application is accessible at localhost:4200.

- Frontend and backend source changes are reflected automatically
  during development.

- The gallery displays approved processed photos newest first.

- Copying a completed image into the development media directory
  causes it to appear automatically within a few seconds.

- Incomplete image uploads do not appear as broken gallery images.

- Existing photos are not unnecessarily reloaded when new photos
  become available.

- Gallery images have working download buttons.

- Clicking a photo opens a full-size viewer.

- The full-size viewer has a prominent download button.

- Photos can be shared using supported native browser capabilities
  or a sensible fallback.

- QR-style URLs containing the photo filename automatically open
  the correct photo.

- QR-style URLs continue working when the requested photo has not
  finished uploading yet.

- The application works well on mobile and desktop browsers.

- Only approved processed images are publicly accessible.

- Automated tests pass.

- A production build can be generated entirely through Docker.

- Production deployment artifacts are compatible with DreamHost
  shared hosting and PHP 8.4.

- Production requires no Node.js server, Docker containers,
  database, WebSockets, or additional paid services.

- Deployment does not interfere with the existing photobooth/
  synchronization directory.

- The README clearly explains development, testing, configuration,
  building, and deployment.


## 24. Instructions for the Coding Agent

Act as the developer responsible for implementing this application
in the current VS Code workspace.

Begin by inspecting the existing workspace. Preserve unrelated
files and any existing user work.

Review these requirements and establish a concise implementation
plan before writing code.

Verify current Angular version availability and official Node.js
compatibility requirements before selecting container versions.

Then proceed with implementing the application.

You are authorized to make reasonable implementation decisions
where this document intentionally leaves details unspecified.

Prefer the simplest reliable implementation that satisfies the
requirements.

Do not unnecessarily ask me to choose between equivalent technical
approaches. Exercise good engineering judgment.

Ask for clarification only when a genuinely important requirement
cannot be satisfied or a decision would materially change the
application's intended behavior.

Do not install development runtimes on the host machine.

Do not assume that running npm, node, ng, php, or composer directly
on the host is possible.

Execute development, installation, testing, and build commands
through Docker containers.

Implement functionality incrementally and verify it as you go.

Run the automated tests and verify the production build before
considering the project complete.

If Docker or another required capability is unavailable, clearly
report the blocker rather than silently falling back to installing
host dependencies.

Do not claim that tests or deployment builds succeeded unless
they have actually been executed successfully.

At completion, provide:

- A concise summary of what was implemented.
- Any significant architectural decisions.
- Test results.
- The development startup command.
- The production build command.
- The location of deployment-ready files.
- Instructions for uploading the application to DreamHost.
- Any remaining limitations or recommended manual verification.

Above all, keep this project simple, practical, portable, and
easy to maintain.