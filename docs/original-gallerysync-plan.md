<!-- Saved verbatim from the owner's request (gallery-enhancements.md, 2026-12-22); only e-mail link-protection wrappers were removed from URLs. Implementation notes and deviations live in gallerysync-integration.md. -->


# Photoz Gallery — GallerySync Integration and Event Sharing Enhancements

## 1. Project objective

Enhance my existing Photoz gallery application to support a new custom GallerySync plugin being developed for photobooth-app.

The gallery application is hosted at:

https://photoz.robbmaclean.com 

The photo booths currently upload photographs to the gallery using photobooth-app's built-in Rclone synchronizer.

We are developing a native Python plugin named GallerySync to replace Rclone with a more reliable, metadata-aware HTTPS REST API integration.

This project should enhance the existing gallery application rather than replace or unnecessarily rewrite it.

The primary objectives are:

- Reliable metadata-driven media ingestion.
- Reliable collage and original-image relationships.
- Filter revision history.
- Automatic event creation and activation.
- Zero-configuration photo booth operation.
- Bidirectional intentional deletion.
- Prevention of deleted photos reappearing.
- Secure automatic guest authentication through QR codes.
- Individual photo sharing.
- Entire event sharing.
- Permanent, customizable event URL slugs.
- Administrative control over sharing and token revocation.
- Compatibility with existing gallery photos, events and previously distributed URLs.

## 2. Repository preparation and agent instructions

Before modifying the application:

- Inspect the current working tree.
- Preserve any existing uncommitted work.
- Fetch the latest changes from origin.
- Create a new feature branch from `origin/main`.

Suggested commands:

    git status
    git fetch origin
    git switch -c feature/gallerysync-integration origin/main

Do not discard or overwrite existing local changes.

Inspect the existing application architecture, documentation, database or persistence mechanisms, development workflow, tests, custom Copilot agent and repository-level agent instructions.

There is already a custom development agent maintained in this repository. Update that existing agent rather than replacing it with a generic agent.

Save this original development plan in the repository, for example under `docs/original-gallerysync-plan.md`.

Maintain:

- The original development plan.
- A version-controlled shared REST API contract.
- Architectural decisions.
- Implementation status.
- Important security invariants.
- Migration and deployment instructions.
- Known limitations and remaining work.

Keep the custom agent and repository instructions updated throughout development so future Copilot sessions can resume work without requiring the original conversation.

Preserve existing application conventions and development practices wherever possible.

Do not commit credentials, real event PINs, private share tokens or private event photographs.

## 3. Existing environment and architecture

The existing application uses:

- Angular for the frontend.
- PHP for the backend API.
- DreamHost shared hosting.
- PHP 8.4.
- Docker-based local development.
- Periodic polling for newly available gallery photos.
- Existing event definitions and date-range behavior.
- Existing event PIN authentication.
- Existing administrator authentication.
- Existing gallery and photo detail views.

Inspect the actual repository rather than assuming the exact structure or implementation details.

Retain compatibility with DreamHost shared hosting.

Do not introduce infrastructure requiring a continuously running Node.js server, WebSocket server, Redis server or additional hosting services unless there is a compelling requirement and it is discussed first.

Preserve the existing Docker-based development workflow.

Do not require globally installed Node.js, npm or PHP for ordinary local development.

Prefer the application's existing persistence technology, components, services, styling and architectural conventions.

## 4. Permanent architectural requirements

Add these requirements to the existing custom agent and repository instructions.

### Photo booth offline operation is mandatory

The photo booth must ALWAYS support completely offline operation.

No gallery API request, authentication request, event lookup, event creation request, remote configuration request, upload or other network operation may be required before the booth can take, process, edit or locally store photographs.

The photo booth plugin generates photo share tokens locally, even when disconnected.

The gallery must support media and token registrations arriving after extended offline periods.

The gallery must never assume that:

- Uploads occur immediately after capture.
- Uploads arrive chronologically.
- Revisions arrive in revision-number order.
- A photo booth knows the current event.
- A photo booth knows the event slug or PIN.
- The photo booth's system clock is always correct.

### Division of responsibilities

The gallery is the authoritative source for:

- Permanent media archival.
- Media metadata.
- Event definitions and event membership.
- Event PINs.
- Event slugs and historical aliases.
- Event sharing policy.
- Guest authentication.
- Share-token resolution.
- Share-token revocation.
- Intentional deletion tombstones.

The photo booth is responsible for:

- Capture and processing.
- Temporary local storage.
- Immutable offline revision preservation.
- Durable upload and deletion queues.
- Local generation of photo QR share tokens.
- Verified local media retention.

Do not move event-management responsibilities into the photo booth plugin.

## 5. Version-specific integration architecture

The application must accommodate future photobooth-app major versions without scattering version-specific logic throughout the codebase.

Add a persistent application setting named:

    Photobooth-app version

Expose it as a dropdown in the existing application settings UI.

Use an enum or equivalent strongly typed representation.

Initially, the only available option is:

    Version 9.x

Version 9.2.2 is the specifically verified upstream version.

Implement an interface-and-implementation architecture for version-specific behavior.

Suggested conceptual types:

- `PhotoboothAdapter`
- `PhotoboothV9Adapter`
- `PhotoboothAdapterFactory`
- `PhotoboothVersion`

Adapt naming and implementation to existing Angular and PHP conventions.

Any behavior that specifically depends on a photobooth-app version should belong to the corresponding adapter implementation.

Select the appropriate implementation through application service configuration, a factory or dependency injection.

Resolve the configured implementation during startup and refresh it when the configured version changes.

Do not require a server restart on shared hosting to recognize a saved settings change.

Keep ordinary gallery business logic, media storage, event management, authentication and sharing independent of photobooth-app versions.

Do not duplicate backend version-specific logic in Angular components.

Use the shared REST API's normalized metadata contract for application business logic.

Validate the actual photobooth-app version provided by connecting devices.

Unsupported versions must fail safely and must not result in local or remote media deletion.

Provide adapter contract tests.

The integration REST API version is independent of the photobooth-app major version.

Future support for photobooth-app v10 should primarily require a new adapter, registration and compatibility tests rather than a broad application rewrite.

## 6. Shared REST API contract

This contract must remain consistent with the GallerySync photo booth plugin's implementation.

Persist it as a version-controlled document, preferably including an OpenAPI specification.

The integration API version is independent of the photobooth-app version.

Base URL:

    https://photoz.robbmaclean.com/api/v1/ 

Use HTTPS and device-specific authentication:

    Authorization: Bearer <device-api-token>

Device credentials are separate from guest share tokens, event PINs and administrator sessions.

### POST /api/v1/media

Upload one immutable media file and its associated metadata using multipart/form-data.

Include a JSON metadata part and a binary file part.

Metadata includes:

- `device_id`
- `photobooth_version`
- `identifier`
- `job_identifier`
- `revision`
- `media_type`
- `show_in_gallery`
- `captured_at` in ISO 8601 format
- `capture_time_trusted`
- `file_role`: `original` or `processed`
- `filename`
- `content_type`
- `byte_size`
- `sha256`
- `photo_share_token_hash`, when applicable
- Component ordering information, when available.

Use cryptographically secure SHA-256 content verification.

For processed files, the immutable identity is the combination of media identifier, file role and revision.

For original files, deduplicate unchanged content using the media identifier, file role and content hash rather than treating each processed revision as a new original.

Validate device ownership and detect conflicting identifiers or conflicting immutable revisions.

A successful response must confirm that the file and metadata have been durably stored and verified.

Example response:

    {
      "status": "archived",
      "identifier": "media-uuid",
      "revision": 1,
      "file_role": "processed",
      "sha256": "content-hash",
      "event_created": false,
      "event": {
        "id": "immutable-event-id",
        "name": "Event name",
        "slug": "2026-12-22",
        "settings": {}
      }
    }

The gallery automatically determines event membership and creates events when necessary.

An exact retry must return a successful archival acknowledgment without creating a duplicate.

Conflicting content for an existing immutable revision must produce a conflict response rather than silently overwrite it.

A tombstoned item or capture job must produce a machine-readable terminal deletion response, such as HTTP 410, and must not be republished.

A successful HTTP response alone is insufficient to authorize local deletion. Verify the archival acknowledgment and matching file identity/hash.

### GET /api/v1/media/{identifier}

Return the authenticated device's archival status for the media item, including:

- Associated event ID.
- Archived original files and hashes.
- Archived processed revisions and hashes.
- Current deletion status.
- Relevant share-token registration status.

Used for reconciliation, interrupted-upload recovery and archival verification.

### POST /api/v1/deletions

Submit an intentional deletion.

Include:

- Unique idempotent operation identifier.
- Device identifier.
- Deletion scope: `media` or `job`.
- Media identifier or job identifier, as appropriate.

The gallery must persist a tombstone before acknowledging successful deletion.

Repeated deletion requests must be safe.

### GET /api/v1/deletions

Retrieve applicable deletion records using an opaque, persistent synchronization cursor.

Support pagination.

Return deletion operation identifiers, target identifiers, scope and the next cursor.

The plugin must persist its cursor only after applicable deletion operations have been safely processed or durably queued.

Do not rely on timestamps as the synchronization cursor.

### GET /api/v1/events/{event_id}/settings

Return authorized event metadata and event-specific integration settings.

Include the immutable event ID, current name, canonical slug and supported settings.

The plugin must not depend on this endpoint for capture, editing, QR generation or other offline functionality.

Unknown settings must be safely ignored.

Event PINs are not required by the plugin and should not be returned by default.

### General API requirements

- Use a consistent, documented machine-readable error format.
- Distinguish authentication failures, unsupported versions, retryable failures, immutable-content conflicts and intentional deletions.
- Validate actual installed photobooth-app version.
- Do not treat network errors as deletion confirmations.
- Do not treat missing files as proof of successful archival.
- Support delayed and out-of-order uploads.
- Maintain backwards compatibility within the integration API version where practical.

## 7. Device authentication and management

Support multiple photo booths uploading to the same gallery.

Each booth should have:

- A unique persistent device identifier.
- Its own securely generated API credential.
- An enabled or disabled status.
- Appropriate authorization to access its own synchronization records.

Do not use event PINs or administrator passwords to authenticate photo booth uploads.

Store device credentials securely.

Support credential revocation and rotation.

Validate that incoming uploads and deletion requests originate from an authorized device.

Prevent one device from modifying or deleting another device's media through identifier spoofing.

Do not introduce per-event device configuration requirements.

Use the existing application settings or administrative conventions for device management.

## 8. Media ingestion and archival

Replace filename-only ingestion for new GallerySync uploads with structured metadata-aware ingestion.

Store the following concepts explicitly:

- Stable media identifier.
- Capture job identifier.
- Media type.
- Originating device.
- Event association.
- Capture timestamp.
- Gallery visibility.
- Original files.
- Processed revisions.
- File hashes and sizes.
- Share-token associations.
- Deletion status.

Normalize UUIDs consistently, including hyphenated and non-hyphenated representations.

Treat uploaded files as untrusted input.

Validate:

- Authentication and authorization.
- Allowed media types.
- File size.
- Content type and appropriate file signatures.
- Content hash.
- Identifier and revision format.
- Filename safety.
- Metadata consistency.

Prevent path traversal, executable file uploads and arbitrary filesystem writes.

Use private staging and atomic publication where practical.

Do not acknowledge successful archival until the media file and metadata are safely stored.

Ensure interrupted ingestion can be reconciled without corrupting or duplicating media.

Do not expose partially uploaded files.

Do not expose raw incoming upload directories through public URLs.

Protect originals, processed media, revisions, thumbnails and downloads using server-side authorization.

Preserve appropriate caching behavior without allowing cached responses to bypass event or photo authorization.

## 9. Replace the existing collage detection heuristic

The existing gallery identifies collages using approximately this logic:

- Determine the predominant image dimensions for an event.
- Consider images with different dimensions to be collages.
- Associate normal-sized photos captured within the preceding 30 seconds as the collage's originals.

This has worked reasonably well during testing but is inherently unreliable.

For new GallerySync uploads, replace this heuristic with authoritative metadata:

- `media_type` identifies collages.
- `job_identifier` identifies related capture-job media.
- `identifier` identifies individual media items.
- `show_in_gallery` determines main gallery visibility.
- File role distinguishes camera originals from processed images.
- Component ordering information determines presentation order where available.

A typical four-photo collage consists of four hidden component media records and one visible finished collage, all sharing the same job identifier.

The gallery page should display the finished collage rather than independently displaying its hidden component photographs.

The collage detail view should display the associated component photographs and originals using actual capture-job relationships.

Preserve the existing heuristic only as a backwards-compatible fallback for legacy photographs that do not have the new metadata.

Do not overwrite authoritative relationships with inferred relationships.

Support incremental arrival of collage components.

The finished collage should become available when its own upload completes, even if some associated originals are still uploading.

Allow the detail page to update as related files arrive.

## 10. Filter revision history

Photobooth-app maintains a stable media identifier and increments the media item's revision when an existing image is modified.

Physical testing confirmed that applying a filter overwrites the processed file in place while retaining the original filename and unchanged camera-original file.

GallerySync will preserve immutable processed revisions and upload them separately.

The gallery should:

- Preserve all uploaded processed revisions.
- Preserve the unchanged camera original without unnecessary duplication.
- Display only the latest revision of each visible media item on the main gallery page.
- Determine the latest revision by revision number, not upload arrival order.
- Never replace a newer displayed revision with an older revision that uploads later.
- Preserve earlier revisions in the photo detail view.
- Allow viewing and downloading individual revisions.
- Continue displaying the camera original and related collage components as appropriate.

A stable photo detail URL should display the latest revision by default.

Optionally support a revision query parameter to access a particular revision.

Retain the existing visual design and let the existing application conventions guide the layout of revisions and originals.

Do not treat each revision as an independent photo in gallery counts or event listings.

## 11. Automatic event creation and activation

Preserve the existing automatic event creation behavior.

Currently, when an uploaded photograph is beyond the date range of the latest active event, the gallery automatically creates a new event definition.

I like this behavior because the photo booth operator does not need to configure anything before an event.

Do not replace it with manual event setup.

Enhance the existing behavior so that automatically created events are immediately usable.

The gallery should automatically:

- Create the event definition.
- Generate its immutable event ID.
- Generate its default name using existing conventions.
- Generate a unique default URL slug.
- Generate a secure random event PIN.
- Activate the event.
- Enable event sharing by default.
- Apply default event settings.

Prefer a single atomic operation for event creation and activation.

Do not require the plugin to make a second request to set a PIN or activate an event.

Do not require an operator to approve or configure a newly created event.

Return the assigned event information in media archival acknowledgments.

Support multiple photo booths uploading concurrently.

Ensure simultaneous initial uploads cannot accidentally create duplicate events for the same date range.

Preserve existing date-range configuration and manually defined event behavior.

For delayed uploads:

- Use the original capture timestamp where trustworthy.
- Resolve existing historical event membership where appropriate.
- Do not automatically assign all delayed photos to the latest event.
- Ensure all members and revisions of the same capture job retain the same event assignment.
- Preserve existing membership during upload retries.
- Handle uncertain capture timestamps conservatively using a documented fallback.
- Allow administrative correction where automatic determination is genuinely ambiguous.

The gallery must not require event pre-creation by the photo booth.

## 12. Permanent event slugs and backwards-compatible routing

Add a customizable URL slug to each event.

The default slug should be the event date, for example:

    2026-12-22

Use the existing event timezone/date semantics.

If that slug has already been claimed, generate a unique alternative, for example:

    2026-12-22-2

Slugs must be customizable by an administrator.

Renaming a slug must be additive, not destructive.

Example:

An event initially receives:

    2026-12-22

The administrator renames it to:

    robbs-cool-event

The administrator later renames it again to:

    robbs-rad-event

All three slugs must permanently remain associated with the same event.

Maintain:

- An immutable internal event ID.
- A current canonical slug.
- All previous slug aliases.

All current and historical slugs must be globally unique across events.

A historical slug must never become available for another event.

Allow an administrator to select one of the same event's existing aliases as its current canonical slug again.

Validate and normalize slug values appropriately.

Preserve numeric event routes such as:

    /events/1

Do not allow new slug assignments to conflict with existing numeric routes or other reserved routes.

When resolving an old event slug, navigate or redirect to the latest canonical slug while preserving the requested photo and relevant query parameters.

Do not change event identity, photo relationships, sessions or tokens when an event slug changes.

## 13. Canonical URL structure

Preserve existing routes where necessary for backwards compatibility.

The desired canonical URL patterns are:

Latest event:

    /

Specific event gallery:

    /events/{event_slug}

Specific photo:

    /events/{event_slug}/photo/{identifier}

Specific revision:

    /events/{event_slug}/photo/{identifier}?revision=1

Shared photo:

    /events/{event_slug}/photo/{identifier}?token={photo_share_token}

Shared event:

    /events/{event_slug}?token={event_share_token}

Initial QR/share-token resolver:

    /share/{share_token}

Adapt these patterns to the existing Angular routing architecture while preserving the intended behavior.

Existing filename-based QR links must continue working.

Existing numeric event links must continue working.

A bookmarked event gallery URL must always resolve to that event rather than silently redirecting to the latest active event.

If authentication is required, authenticate the visitor for the requested event.

## 14. QR code integration

The GallerySync plugin generates QR URLs containing only an opaque photo share token.

Example:

    https://photoz.robbmaclean.com/share/{share_token} 

The plugin does not know or need to know:

- The event slug.
- The event ID.
- The event name.
- The event PIN.
- The current event sharing policy.

The token is generated locally by the plugin, persisted, and registered with the gallery as a SHA-256 hash during media upload.

The gallery must resolve the token to its associated photo and event.

After resolving a photo token:

- Determine the event's current canonical slug.
- Apply the event's current sharing policy.
- Establish the appropriate guest authorization.
- Navigate to the canonical photo detail route.
- Preserve the share token as a query parameter in the final URL.

Example final URL:

    /events/holiday-party/photo/{identifier}?token={share_token}

The token is intentionally retained in the final URL so that a user bookmarking the page can return later without needing to remember the event PIN.

If the token is subsequently removed from the URL, the remaining URL should still identify the correct event and photo, subject to normal authentication.

When a valid token is provided, the token is authoritative for determining the associated event and photo rather than trusting an arbitrary supplied slug or media identifier.

A mismatched token and destination must not authorize access to unrelated photos.

When an upload has not yet arrived, display a friendly photo-not-available-yet state and allow retrying.

Support QR codes generated during completely offline events.

Do not disclose private event or media information when handling an unregistered token.

## 15. Share-token model

Support two distinct share-token types:

### Photo share token

Associated with a particular media identifier.

Permits viewing that photo, including its available revisions, camera original and related collage components.

Depending on the event's current sharing policy, it may also authenticate the recipient for the entire event.

The plugin generates the initial QR token.

The gallery can generate additional tokens through authorized photo-sharing actions.

### Event share token

Associated with an immutable event ID.

Allows the recipient to navigate directly to the event gallery.

Depending on the event's current sharing policy, it may automatically authenticate the recipient for the event.

Generate event share tokens in the gallery application.

Event tokens are never needed by the Raspberry Pi plugin.

### General token requirements

- Use cryptographically secure random tokens with at least 256 bits of entropy.
- Use URL-safe encoding.
- Store token hashes instead of raw tokens wherever possible.
- Do not expire share tokens by default.
- Allow explicit administrative revocation.
- Support repeated use of valid, unrevoked tokens.
- Associate tokens with immutable identifiers, not mutable event slugs.
- Keep photo tokens valid across filter revisions.
- Keep tokens valid across event renaming.
- Never grant administrator or device permissions through share tokens.
- Prevent revoked tokens from being restored by delayed registration or upload retries.
- Handle token validation and authorization on the server.

Generate new tokens when necessary for authorized sharing rather than storing plaintext credentials solely for future clipboard retrieval.

The gallery may support additional guest-facing share-token exchange and issuance endpoints using its existing authentication/API conventions.

Document these endpoints.

## 16. Event sharing policy

Add a per-event boolean setting:

    Enable event sharing

Default: enabled.

This setting controls both event share links and whether individual photo share links grant full event access.

### When event sharing is enabled

A valid photo share token should:

- Automatically authenticate the recipient as a guest for the associated event.
- Navigate to the specified photo.
- Allow the recipient to navigate to the event gallery and view other photos.

A valid event share token should:

- Automatically authenticate the recipient as a guest for the event.
- Navigate to the event gallery.

Display the event's PIN to authenticated guests and administrators when they are on an event route.

Display the Share Event action.

### When event sharing is disabled

A valid photo share token should:

- Continue to resolve the correct event and photo.
- Grant access to that photo and its associated originals and revisions only.
- NOT automatically authenticate the recipient for the entire event.
- NOT authorize viewing unrelated photos.

A photo-only guest attempting to navigate to the event gallery should be prompted for the event PIN.

A valid event share token should:

- Continue to resolve the correct event URL.
- NOT automatically authenticate the recipient.
- Present the normal event PIN authentication experience.

Hide the Share Event action.

Hide the event PIN from the event header.

Non-administrator users must not be able to retrieve the event PIN anywhere in the application when event sharing is disabled, including through API responses, even if they have independently entered the PIN.

Administrators should still be able to manage the PIN through authorized event configuration controls.

Manual event PIN authentication must remain available.

Individual photo sharing must remain available.

### Toggling event sharing

Disabling event sharing must NOT permanently revoke existing share tokens.

Instead, the server must temporarily restrict the permissions associated with those tokens.

Re-enabling event sharing must restore the original functionality of existing, unrevoked tokens.

QR tokens generated during an event while event sharing is disabled must also work with automatic event login if sharing is later enabled.

Existing sessions that obtained full event access solely through a share token must not retain that access after event sharing is disabled.

Preserve independently established PIN-authenticated event access when sharing is toggled off.

Enforce these rules on the server for every protected operation, not merely through Angular route guards or hidden controls.

## 17. Guest authentication and session authorization

Integrate share-token authentication with the existing guest authentication system.

Do not create an unrelated parallel login system.

Distinguish between:

- Photo-scoped guest access.
- Share-derived event-wide guest access.
- PIN-authenticated event-wide guest access.
- Administrator authentication.

Photo-scoped access must not authorize unrelated event media.

Event-wide access must be scoped to the associated event.

Administrator access must remain separate.

The user's authenticated status should persist while navigating throughout the permitted event or photo scope.

The share token may disappear from the URL during ordinary navigation without signing the user out.

A bookmarked token-bearing URL should be able to authenticate a returning visitor again, provided the token remains valid and the current event policy allows it.

Use secure, HTTP-only session cookies with appropriate SameSite, expiration and session fixation protections.

Protect state-changing requests from CSRF where applicable.

Do not use a share token itself as a session identifier.

Track sufficient authentication provenance to enforce token revocation, event sharing changes and PIN changes.

## 18. Event PIN changes

The existing event editing UI currently contains a message similar to:

    Changing the PIN doesn't sign out guests who already unlocked the event.

Change this behavior.

Whenever an event PIN changes:

- Invalidate ALL existing guest authentication for that event.
- This includes PIN-authenticated guests.
- This includes guests authenticated through event share tokens.
- This includes guests authenticated through individual photo share tokens, including photo-scoped authorization.
- Require affected guests to authenticate again.
- Allow them to enter the new PIN or follow a currently valid share token, subject to the event's current sharing policy.
- Do not invalidate administrator authentication.
- Do not affect authentication for unrelated events.

Changing the PIN does not automatically revoke otherwise valid share tokens.

A valid token may be used to establish a fresh session after the PIN changes. Do not continue honoring an old session merely because it was originally established using that token.

Update the existing explanatory UI message to reflect the new behavior.

Enforce PIN changes through a server-side session invalidation mechanism, such as an event authentication generation/version.

The behavior must apply regardless of where in the application the administrator changes the PIN.

Generate secure random PINs for automatically created events, preferably six digits unless existing application constraints justify another format.

Rate-limit PIN authentication attempts.

Because authorized users must sometimes be able to see and copy the PIN, use secure recoverable storage for the displayable value. Protect it appropriately and avoid exposing it through unauthorized API responses.

## 19. Event header enhancements

Preserve the existing application header and overall visual design.

The current header is compact and includes the Photoz branding, event name, administrator controls and photo count.

Do not introduce an unnecessary second event header.

Let the existing application conventions guide the exact placement and styling of new controls.

When the user is on an event route, including the event gallery or photo detail view:

- Display the event name as currently appropriate.
- Consider displaying the event date as muted supporting text.
- Display the event PIN when event sharing is enabled and the user has appropriate event authentication.
- Add a compact copy-to-clipboard icon beside the PIN.
- Add a Share Event action when event sharing is enabled.
- Preserve existing administrator controls.
- Keep the header compact, responsive and consistent with the existing design.

When event sharing is disabled:

- Do not display the event PIN in the header.
- Do not display the Share Event action.

Use the application's existing icons and components.

Do not make unnecessary styling or layout changes outside the scope of these enhancements.

## 20. Share actions and clipboard feedback

### Share Photo

Add a Share action to the existing photo detail action controls.

When clicked:

- Obtain or generate a valid photo share token through an authorized API request.
- Construct the canonical photo URL using the event's current slug.
- Include the photo share token as a query parameter.
- Copy the complete URL to the user's clipboard.
- Display a snackbar or equivalent existing notification confirming success.

Suggested notification:

    Share link copied to clipboard

Suggested tooltip:

    Copy a share link that lets recipients view this photo without entering a PIN.

The share action must work regardless of whether event sharing is enabled.

When event sharing is disabled, the copied link grants photo-only access.

### Share Event

Add a Share Event action to the existing application header on event routes.

When clicked:

- Obtain or generate a valid event share token.
- Construct the canonical event gallery URL.
- Include the event share token as a query parameter.
- Copy the URL to the clipboard.
- Display a success snackbar.

Suggested tooltip:

    Copy a share link that lets recipients view this event without entering a PIN.

Hide this action when event sharing is disabled.

Enforce the policy server-side so users cannot bypass it by calling the token-generation endpoint directly.

### Copy PIN

Add a small copy icon beside the displayed event PIN.

After successful copying, display a notification such as:

    Event PIN copied to clipboard

Use existing snackbar/notification mechanisms.

Only display success notifications after clipboard operations actually succeed.

Handle clipboard failures gracefully.

## 21. Administrative emergency token revocation

Token revocation is a separate operation from disabling event sharing.

Disabling event sharing is reversible and must preserve tokens.

Explicit revocation permanently invalidates previously issued tokens.

### Event-level revocation

Add an option to the existing administrator dropdown on event routes:

    Revoke Share Tokens for This Event

Display a confirmation dialog.

Suggested message:

    Revoking the share tokens for this event will invalidate all existing event share links. Use this option only in an emergency when you need to revoke access granted through previously shared links.

Include an optional checkbox:

    Also revoke share tokens for all individual photos in this event

Default: unchecked.

Update the confirmation message appropriately when this option is selected.

Also include an optional field:

    Reset event PIN

Allow the administrator to specify a new PIN.

Leave the field blank by default.

Suggested helper text:

    To more thoroughly restrict access for people who previously had access to this event, specify a new PIN. Leave this field blank to keep the existing PIN.

When confirmed:

- Revoke all previously issued event-level share tokens.
- If selected, also revoke all previously issued photo share tokens for every photo associated with the event.
- If a new PIN is provided, update the event PIN.
- If the PIN field is blank, preserve the existing PIN.
- Invalidate authorization derived from revoked tokens.
- If the PIN changes, invalidate all guest authentication for the event according to the PIN-change requirements.
- Preserve administrator authentication.
- Preserve event photos and metadata.
- Perform selected changes atomically.

New share tokens can be generated after revocation.

Do not reactivate previously revoked tokens.

### Individual photo revocation

Add an administrator-only action among the existing photo detail controls.

Suggested label:

    Regenerate Share Token

Alternatively, use a consistent Revoke Share Tokens label if that better fits existing application conventions.

The action should invalidate every previously issued share token associated with that individual photo, including its original QR token.

Require confirmation.

Suggested message:

    This will invalidate all previously issued share links and QR codes for this photo. A new share link will be available.

Do not revoke tokens for unrelated photos or the entire event.

Invalidate existing authorization derived from the revoked tokens.

Allow future authorized photo sharing to generate a new valid token.

### Offline token revocation

Account for QR tokens generated by an offline booth that have not yet been registered with the gallery.

A token must not regain validity merely because its registration arrives after an applicable emergency revocation.

Coordinate a conservative registration and revocation-generation strategy with the plugin.

If the gallery cannot establish that a delayed token is eligible for registration after a relevant revocation, reject that token registration rather than silently restore access.

Do not reject archival of the actual photograph solely because its token registration is rejected.

Document the limitations of revoking credentials that the server has not yet received.

## 22. Intentional deletion and tombstones

The gallery must permanently remember intentional media deletion so that deleted photos cannot reappear through synchronization.

Implement durable deletion tombstones.

Support two deletion scopes:

- Individual media item.
- Entire capture job.

When a user intentionally deletes a finished collage, delete the entire capture job, including its component photos, camera originals, revisions and associated share tokens.

When an individual photo is intentionally deleted, remove its associated original files and processed revisions.

Respect the existing deletion authorization model.

Support intentional gallery deletion by authorized users. If guest deletion is not currently supported, implement it only through an explicit, appropriate permission rather than silently granting destructive privileges to every recipient of a share link.

A photo-only share token must not implicitly grant general deletion or event administration privileges.

### Gallery-initiated deletion

When a user intentionally deletes a photo through the gallery:

- Persist a tombstone.
- Remove the media from gallery results immediately.
- Revoke associated share tokens.
- Remove applicable files and cached representations.
- Make the deletion available to the originating booth through the synchronization API.
- Prevent subsequent upload attempts from resurrecting the photo.

### Photo-booth-initiated deletion

Accept authenticated deletion operations from GallerySync.

Apply the same tombstone behavior as an intentional gallery deletion.

Support idempotent retries.

A tombstone must remain effective even if:

- The booth is offline.
- The booth has an old upload pending.
- A previously deleted revision is uploaded again.
- An older microSD backup is restored.
- A later revision of the deleted media is received.
- The event slug changes.

Do not expire tombstones on an arbitrary short retention schedule.

### Automatic local retention

The booth will automatically delete successfully archived local photos to reclaim disk space.

This must have no effect on the online gallery.

Do not infer remote deletion from the absence of a local photo or from the passage of time.

Only explicit intentional deletion operations should delete the corresponding remote archive.

## 23. Event-specific configuration for future plugin functionality

Allow the shared API to return event-specific integration settings.

The gallery remains the authoritative source for these settings.

Initially, use a small extensible settings structure.

Do not unnecessarily implement speculative configuration features.

Potential future settings could include:

- Event-specific kiosk greetings.
- Photo booth display preferences.
- Guest deletion preferences.
- Revision preservation preferences.
- Original-image archival preferences.

The plugin must safely ignore unknown settings.

Remote settings must never prevent the booth from operating offline.

Do not introduce settings that weaken established archival or privacy guarantees without explicit requirements.

## 24. Security requirements

Treat share URLs as bearer credentials.

A person possessing a valid share URL receives the permissions associated with that URL and the event's current policy.

This is an intentional feature.

Do not treat a media identifier, event slug, HTTP referrer or user-agent string as proof of authorization.

Keep all device, administrator and guest authentication mechanisms separate.

Use:

- HTTPS.
- Cryptographically secure random token generation.
- Hashed share-token storage where appropriate.
- Server-side access control.
- Secure session cookies.
- Rate-limited PIN and token authentication endpoints.
- CSRF protection where applicable.
- Input validation.
- Appropriate cache-control headers.
- `Referrer-Policy: no-referrer`.

The share token is intentionally preserved in the final browser URL for bookmarkable authentication.

This creates an acknowledged security trade-off because URL credentials can appear in browser history, access logs and other request diagnostics.

Mitigate this by:

- Never logging raw tokens in application logs.
- Avoiding third-party scripts or analytics that capture full URLs.
- Investigating DreamHost's access-log behavior.
- Redacting credentials from diagnostics wherever possible.
- Documenting any hosting-level logging exposure that cannot be eliminated.
- Preventing tokens from granting administrative privileges.
- Supporting explicit revocation.

Ensure media URLs, thumbnails, originals, revisions and downloads cannot bypass authorization through direct filesystem access or predictable URLs.

This requirement applies to both newly ingested media and legacy media.

Do not weaken existing security during migration.

## 25. Backwards compatibility and migration

The existing production gallery already contains events, photographs and shared links.

Preserve them.

Implement necessary schema or persistence migrations safely.

Existing media that lacks GallerySync metadata should remain accessible through existing functionality.

For legacy media:

- Retain existing collage-detection behavior as a fallback.
- Preserve existing filenames and links.
- Preserve existing event associations.
- Provide stable application-level identifiers where required for new share functionality.
- Do not fabricate authoritative photobooth-app job identifiers or revision history.

Support individual photo sharing for legacy photos where practical.

Preserve existing filename-based QR URLs.

Preserve existing numeric event URLs.

Populate default unique event slugs for existing events.

Preserve all existing event PINs and settings unless an explicit migration requirement dictates otherwise.

Avoid duplicating legacy files if the new plugin subsequently uploads media already present in the gallery.

Use reliable evidence such as exact content hashes and known mappings when reconciling legacy and new media.

Do not silently merge distinct photographs based solely on a matching filename.

Do not destructively migrate production photographs without a tested backup and rollback procedure.

Retain legacy Rclone ingestion compatibility during the transition where practical, but prevent legacy ingestion from bypassing intentional deletion tombstones or exposing private files.

## 26. Development and testing strategy

Implement changes incrementally.

Suggested implementation order:

1. Inspect existing architecture, custom agent, authentication and event behavior.
2. Establish the feature branch and update repository documentation.
3. Define the normalized media model and shared REST API contract.
4. Implement device authentication.
5. Implement version-specific adapter configuration.
6. Implement reliable media ingestion and archival acknowledgments.
7. Implement metadata-based collage grouping and revision history.
8. Enhance automatic event creation.
9. Implement canonical event slugs and permanent aliases.
10. Implement share-token registration, resolution and guest authentication.
11. Implement event sharing policy.
12. Implement PIN-change session invalidation.
13. Implement share controls and administrative revocation.
14. Implement intentional deletion synchronization and tombstones.
15. Complete legacy compatibility and migration testing.
16. Validate the integration with the GallerySync plugin.

Use mock device requests or automated integration tests so gallery development does not depend on having a physical Raspberry Pi available.

Test with multiple devices and out-of-order uploads.

Preserve the existing Docker development workflow.

Do not deploy untested changes directly to production.

## 27. Acceptance criteria

### Media ingestion

Verify that:

- Authenticated uploads preserve complete metadata.
- Unauthorized devices cannot upload or delete media.
- Repeated uploads do not create duplicate media.
- Incorrect hashes are rejected.
- Interrupted uploads do not become publicly available.
- Successful acknowledgments represent durable archival.
- Multiple devices can upload independently.
- Conflicting immutable revisions are not silently overwritten.

### Collages and revisions

Verify that:

- Collages are identified using authoritative metadata.
- Related originals are associated through job identifiers.
- Hidden component photos do not appear independently in the main gallery.
- Late-arriving components appear correctly in the detail view.
- Only the latest processed revision appears in the main gallery.
- Earlier revisions remain available.
- Out-of-order revision uploads do not replace newer displayed revisions.
- Legacy photos continue to work.

### Event creation and routing

Verify that:

- The first qualifying upload automatically creates and activates an event.
- The event receives a PIN and unique default slug.
- No operator configuration is required.
- Concurrent initial uploads do not create duplicate events.
- Delayed uploads retain appropriate historical event membership.
- Related media and revisions retain their event assignment.
- Duplicate default slugs receive unique alternatives.
- Renaming an event preserves all historical slugs.
- Slugs cannot be claimed by multiple events.
- Existing numeric event routes continue working.
- Bookmarked event routes do not silently switch to the latest event.

### QR codes and sharing

Verify that:

- A token-only QR URL resolves the correct event and photo.
- A QR code generated offline works after the photo is uploaded.
- The final photo URL includes the canonical event slug and share token.
- Removing the token leaves a valid event/photo route.
- Bookmarking a token-bearing URL supports later authentication.
- Changing the event slug does not break existing QR codes or shared links.
- Applying filters does not invalidate photo share tokens.
- Share Photo copies an appropriate token-bearing link.
- Share Event copies an appropriate token-bearing event URL.
- Successful clipboard operations display snackbar feedback.

### Event sharing policy

Verify that:

- Event sharing is enabled by default.
- A photo token grants event-wide access when sharing is enabled.
- A photo token grants photo-only access when sharing is disabled.
- A photo-only guest cannot retrieve unrelated photographs.
- An event token resolves the event but requires PIN authentication when sharing is disabled.
- Share-derived existing event sessions lose event-wide access when sharing is disabled.
- Independently PIN-authenticated access remains available when sharing is disabled.
- The Share Event action is hidden when sharing is disabled.
- The event PIN is not exposed to non-administrators when sharing is disabled.
- Re-enabling sharing restores existing unrevoked tokens.
- QR tokens generated while sharing was disabled gain the appropriate permissions when sharing is enabled later.

### Authentication and revocation

Verify that:

- Changing the event PIN invalidates all existing guest authentication for that event.
- Administrator authentication is unaffected.
- Authentication for other events is unaffected.
- A valid share token can establish fresh authorization after a PIN change, subject to policy.
- Event-token revocation invalidates all previously issued event links.
- Optional event-wide photo-token revocation also invalidates existing photo links.
- Leaving the optional PIN field blank preserves the PIN.
- Specifying a new PIN updates it and invalidates guest authentication.
- Individual photo-token regeneration affects only the intended photo.
- Revoked tokens do not become valid again after sharing is toggled.
- Delayed offline registration cannot silently resurrect revoked tokens.
- Share tokens never grant administrator privileges.
- Protected media cannot be accessed through direct-file URL bypasses.

### Deletion

Verify that:

- Intentional gallery deletion creates a durable tombstone.
- Intentional kiosk deletion removes the corresponding gallery media.
- Deleting a finished collage removes its complete capture job.
- Deletion requests are idempotent.
- Deleted items cannot reappear through retries.
- Deleted items cannot reappear from a restored old booth backup.
- Automatic local booth retention does not delete remote media.
- Legacy ingestion cannot bypass deletion tombstones.

### Existing application behavior

Verify that:

- Existing events remain intact.
- Existing gallery photos remain accessible.
- Existing QR links continue working.
- Existing numeric event URLs continue working.
- Existing administrator functionality continues working.
- The header remains compact and responsive.
- The existing visual design is preserved.
- Local development remains straightforward.
- The application remains deployable to DreamHost shared hosting.

## 28. Completion requirements

Keep the implementation focused on the existing application's conventions.

Avoid unnecessary UI redesign, additional infrastructure or speculative features.

Keep the original development plan, custom Copilot agent, repository instructions, API contract, architectural decisions, tests and development status current.

Document decisions that differ from this plan and explain why they were necessary.

Document any upstream or shared-hosting limitations that prevent a requested guarantee.

Provide a clear migration, integration testing and production deployment procedure.

Coordinate any changes to the shared REST API contract with the GallerySync plugin project.

Do not independently invent incompatible endpoint names, payloads or synchronization semantics.

The final result should support a photo booth operator who simply plugs in the booth, takes photographs and shuts it down afterward.

Event creation, event activation, media archival, QR authentication, revision preservation, gallery availability and synchronization should happen automatically without operator intervention.
