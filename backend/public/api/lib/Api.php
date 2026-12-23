<?php

declare(strict_types=1);

namespace Photoz;

/**
 * Endpoint logic for the browser API. Each method maps a Request to a Response; the thin files in
 * api/*.php only build the Request and send the result. (The photo booth API is GallerySyncApi.)
 *
 * Access model (see Access): every photo belongs to an event; each event is public (anyone with the
 * link), PIN-protected (event PIN, an event-wide share link when event sharing is enabled, or the
 * admin PIN) or private (only admins browse it). Photo share links always grant access to the linked
 * photo and the photos shown with it. Editing, deleting and
 * revoking need the admin PIN. Every check runs on the server for every request.
 */
final class Api
{
    private ?string $sessionKey = null;

    public function __construct(
        private readonly Config $config,
        private readonly PhotoLibrary $library,
        private readonly Thumbnailer $thumbnailer,
        private readonly EventStore $events,
        private readonly PinGuard $pinGuard,
        private readonly ?PinGuard $shareGuard = null,
        private readonly ?DeviceRegistry $devices = null,
    ) {
    }

    /** GET api/events.php — events (newest first) this browser may know about, plus its sign-ins. */
    public function listEvents(Request $request): Response
    {
        if ($error = $this->requireMethod($request, ['GET', 'HEAD'])) {
            return $error;
        }
        $catalog = $this->catalog();
        if ($catalog instanceof Response) {
            return $catalog;
        }
        $session = $this->sessionFor($request);
        $access = new Access($session, $catalog, $request->time());
        $admin = $access->isAdmin();

        $active = $catalog->activeEvent($request->time())?->id;
        // Guests only learn about the current event and the events they have access to; the archive is for admins.
        // Ended events without photos (everything deleted) are hidden from everyone.
        $items = [];
        foreach ($catalog->events as $event) {
            if ($catalog->isHidden($event, $request->time())) {
                continue;
            }
            $level = $access->eventAccess($event);
            if (!$admin && $event->id !== $active && $level === 'none') {
                continue;
            }
            $items[] = $this->eventItem($catalog, $event, $level);
        }

        return Response::json(200, [
            'activeEventId' => $active,
            'admin' => $admin,
            'adminExpiresAt' => $admin ? self::iso($session->adminUntil) : null,
            'unlockedEventIds' => $access->guestEventIds(),
            'unassignedPhotoCount' => $admin ? count($catalog->unassigned) : 0,
            'events' => $items,
        ], ['Cache-Control' => 'no-store']);
    }

    /**
     * GET api/photos.php?event={id|slug} — an event's photos, with ETag support. Photo-only guests
     * (photo share links) get just their photos with "restricted": true.
     */
    public function listPhotos(Request $request): Response
    {
        if ($error = $this->requireMethod($request, ['GET', 'HEAD'])) {
            return $error;
        }
        $ref = $request->query['event'] ?? null;
        if (!is_string($ref) || !preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/i', $ref)) {
            return Response::error(400, 'invalid_request', 'An event id is required.');
        }
        $catalog = $this->catalog();
        if ($catalog instanceof Response) {
            return $catalog;
        }
        $event = $catalog->eventByRef($ref);
        if ($event === null) {
            return Response::error(404, 'event_not_found', 'This event does not exist.');
        }
        $access = new Access($this->sessionFor($request), $catalog, $request->time());
        $photos = $catalog->photos($event->id);
        $restricted = !$access->canViewEvent($event);
        if ($restricted) {
            $allowed = array_flip($access->photoKeys($event));
            if ($allowed === []) {
                return $event->visibility === Event::PRIVATE
                    ? Response::error(401, 'private_event', 'This event is private. Scan the QR code of your photo to see it.')
                    : Response::error(401, 'locked', 'Enter the PIN to see these photos.');
            }
            $photos = array_values(array_filter($photos, static fn (Photo $p): bool => isset($allowed[$p->id])));
        }

        $relations = $catalog->relations($event->id);
        $payload = [
            'photos' => array_map(
                fn (Photo $p): array => $p->toApi($this->config, $relations['originals'][$p->id] ?? [], $relations['collageOf'][$p->id] ?? null),
                $photos,
            ),
            'restricted' => $restricted,
        ];
        $response = Response::json(200, $payload);
        $etag = '"' . substr(hash('sha256', $response->body), 0, 32) . '"';
        // Private: the listing depends on the visitor's access. Revalidate on every poll.
        $headers = ['ETag' => $etag, 'Cache-Control' => 'private, no-cache'];

        if ($request->ifNoneMatch !== null && self::etagMatches($request->ifNoneMatch, $etag)) {
            return new Response(304, $headers);
        }

        return new Response(200, $response->headers + $headers, $response->body);
    }

    /**
     * GET api/locate.php?photo={filename or id} — which event a photo belongs to (legacy QR links
     * /?photo={filename}). Also finds GallerySync media by an uploaded file name.
     */
    public function locate(Request $request): Response
    {
        if ($error = $this->requireMethod($request, ['GET', 'HEAD'])) {
            return $error;
        }
        $wanted = $request->query['photo'] ?? null;
        $uuid = MetadataRules::uuid($wanted);
        if (!$this->library->isSafeFilename($wanted) && $uuid === null) {
            return Response::error(400, 'invalid_photo', 'The photo name is not valid.');
        }
        $catalog = $this->catalog();
        if ($catalog instanceof Response) {
            return $catalog;
        }
        $wanted = $uuid ?? (string) $wanted;
        $stem = static fn (string $name): string => (string) preg_replace('/\.(jpe?g|png|gif)$/', '', strtolower($name));
        $found = null;
        foreach ([true, false] as $exact) {
            foreach ($catalog->photosByEvent as $eventId => $photos) {
                foreach ($photos as $photo) {
                    $names = [$photo->id, ...array_map(static fn (MediaFile $f): string => $f->filename, $photo->media === null ? [] : [...array_values($photo->media->revisions), ...$photo->media->originals])];
                    foreach ($names as $name) {
                        if ($exact ? $name === $wanted : $stem($name) === $stem($wanted)) {
                            $found ??= [$eventId, $photo->id];
                        }
                    }
                }
            }
            if ($found === null && isset($catalog->legacyAliases[$wanted])) {
                $id = $catalog->legacyAliases[$wanted];
                $eventId = $catalog->eventIdForPhoto($id);
                $found = $eventId === null ? null : [$eventId, $id];
            }
            if ($found !== null) {
                break;
            }
        }
        if ($found === null) {
            return Response::error(404, 'photo_not_found', 'The photo was not found or is not ready yet.');
        }
        $event = $catalog->event($found[0]);

        return Response::json(200, ['eventId' => $found[0], 'slug' => $event?->slug ?? '', 'photoId' => $found[1]], ['Cache-Control' => 'no-store']);
    }

    /**
     * GET  api/session.php — what this browser has unlocked.
     * POST api/session.php {"pin": "123456", "eventId": 5} — guest sign-in: only that event's PIN works.
     * POST api/session.php {"pin": "1234", "admin": true} — admin sign-in: only the admin PIN works.
     * POST api/session.php {"action": "lock"} — end the admin session (guest sign-ins stay).
     * POST api/session.php {"action": "forget", "eventId": 5} — guest sign-out of one event (PIN and share links).
     */
    public function session(Request $request): Response
    {
        $session = $this->sessionFor($request);
        $now = $request->time();
        if ($request->method === 'GET' || $request->method === 'HEAD') {
            return $this->sessionResponse($session, $now);
        }
        if ($error = $this->requireMethod($request, ['GET', 'HEAD', 'POST'])) {
            return $error;
        }
        $data = $request->json();
        if ($data === null) {
            return Response::error(400, 'invalid_request', 'Expected a JSON request.');
        }

        if (($data['action'] ?? null) === 'lock') {
            $session = $session->withoutAdmin();

            return $this->withCookie($this->sessionResponse($session, $now), $session, $request);
        }
        if (($data['action'] ?? null) === 'forget') {
            $forgetId = self::positiveInt($data['eventId'] ?? null);
            if ($forgetId === null) {
                return Response::error(400, 'invalid_request', 'An event id is required.');
            }
            $catalog = $this->catalog();
            $tokenIds = $catalog instanceof Response ? [] : (new Access($session, $catalog, $now))->tokenIdsForEvent($forgetId);
            $session = $session->withoutEvent($forgetId, $tokenIds);

            return $this->withCookie($this->sessionResponse($session, $now), $session, $request);
        }

        $pin = $data['pin'] ?? null;
        if (!is_string($pin) || !preg_match('/^\d{1,12}$/', $pin)) {
            return Response::error(400, 'invalid_request', 'Enter the PIN using digits only.');
        }

        // Guest and admin sign-ins are separate: an event prompt never accepts the admin PIN and vice versa.
        $asAdmin = ($data['admin'] ?? false) === true;
        $eventId = self::positiveInt($data['eventId'] ?? null);
        if (!$asAdmin && $eventId === null) {
            return Response::error(400, 'invalid_request', 'An event id is required.');
        }
        $defaultPinRefused = false;
        $unlocked = null;
        $result = $this->pinGuard->attempt($request->ip, $now, function () use ($request, $pin, $asAdmin, $eventId, $now, &$defaultPinRefused, &$unlocked): bool {
            if ($asAdmin) {
                if (!hash_equals($this->config->adminPin, $pin)) {
                    return false;
                }
                if (!$this->adminPinUsable($request)) {
                    $defaultPinRefused = true;

                    return false;
                }
                $unlocked = ['admin', $now + $this->config->adminSessionMinutes * 60, 0];

                return true;
            }
            $event = $this->events->find((int) $eventId);
            // Only PIN-protected events accept guest PINs (a stored PIN of a public/private event never unlocks).
            if ($event === null || $event->visibility !== Event::PIN || $event->pin === '' || !hash_equals($event->pin, $pin)) {
                return false;
            }
            // Guest sign-ins don't expire in practice (eventSessionDays, default 400 = browser cookie limit),
            // but end when the event's PIN changes (auth generation).
            $unlocked = [$event->id, $now + $this->config->eventSessionDays * 86400, $event->authGeneration];

            return true;
        });

        if ($result === 'blocked') {
            return Response::error(429, 'too_many_attempts', 'Too many wrong PINs. Please wait a while and try again.');
        }
        if ($defaultPinRefused) {
            return Response::error(403, 'forbidden', 'The default admin PIN is disabled. Set adminPin in api/config.local.php on the server.');
        }
        if ($result !== 'ok' || $unlocked === null) {
            return Response::error(403, 'wrong_pin', 'That PIN is not correct.');
        }
        $session = $unlocked[0] === 'admin' ? $session->withAdmin($unlocked[1]) : $session->withEvent($unlocked[0], $unlocked[1], $unlocked[2]);

        return $this->withCookie($this->sessionResponse($session, $now), $session, $request);
    }

    /**
     * The public default admin PIN only works from local/private networks (development) or during the
     * first 24 hours after installation, giving the owner time to set their own in config.local.php.
     */
    private function adminPinUsable(Request $request): bool
    {
        if ($this->config->adminPin !== Config::DEFAULT_ADMIN_PIN) {
            return true;
        }
        $public = filter_var($request->ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;

        return !$public || $request->time() < Session::installedAt($this->config) + 86400;
    }

    /**
     * GET  api/event.php?ref={id|slug|old slug} — resolves an event URL: {"id", "slug"} (public; the slug is in the URL).
     * POST api/event.php {"id": 5, "action": "update", "name", "start", "end", "visibility"?, "pin"?, "slug"?, "sharing"?}
     * POST api/event.php {"id": 5, "action": "delete"} — deletes the event and its photos.
     * POST is admin only.
     */
    public function changeEvent(Request $request): Response
    {
        if ($request->method === 'GET' || $request->method === 'HEAD') {
            $ref = $request->query['ref'] ?? null;
            if (!is_string($ref) || !preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/i', $ref)) {
                return Response::error(400, 'invalid_request', 'An event reference is required.');
            }
            $catalog = $this->catalog();
            if ($catalog instanceof Response) {
                return $catalog;
            }
            $event = $catalog->eventByRef($ref);

            return $event === null
                ? Response::error(404, 'event_not_found', 'This event does not exist.')
                : Response::json(200, ['id' => $event->id, 'slug' => $event->slug], ['Cache-Control' => 'no-store']);
        }
        if ($error = $this->requireMethod($request, ['GET', 'HEAD', 'POST'])) {
            return $error;
        }
        if (!$this->sessionFor($request)->isAdmin($request->time())) {
            return Response::error(403, 'forbidden', 'Enter the admin PIN to change events.');
        }
        $data = $request->json();
        $id = self::positiveInt($data['id'] ?? null);
        if ($data === null || $id === null) {
            return Response::error(400, 'invalid_request', 'Expected a JSON request with an event id.');
        }

        if (($data['action'] ?? null) === 'delete') {
            try {
                $photos = $this->library->listPhotos();
            } catch (MediaUnavailableException) {
                return Response::error(503, 'media_unavailable', 'The photo gallery is temporarily unavailable.');
            }
            $catalog = $this->catalog();
            foreach ($catalog instanceof EventCatalog ? $catalog->photos($id) : [] as $photo) {
                $this->thumbnailer->forget($photo);
            }
            $deleted = $this->events->delete($id, $photos, $this->fileDeleter(), $this->contentHasher());

            return $deleted === null
                ? Response::error(404, 'event_not_found', 'This event does not exist.')
                : Response::json(200, ['deletedPhotos' => $deleted], ['Cache-Control' => 'no-store']);
        }

        if (($data['action'] ?? null) !== 'update') {
            return Response::error(400, 'invalid_request', 'Unknown action.');
        }
        $name = is_string($data['name'] ?? null) ? trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $data['name'])) : null;
        $start = self::parseTime($data['start'] ?? null);
        $end = self::parseTime($data['end'] ?? null);
        if ($name === null || mb_strlen($name) > 80 || $start === null || $end === null || $end <= $start) {
            return Response::error(400, 'invalid_request', 'Name must be at most 80 characters and the end must be after the start.');
        }
        $visibility = $data['visibility'] ?? null;
        if ($visibility !== null && !in_array($visibility, Event::VISIBILITIES, true)) {
            return Response::error(400, 'invalid_request', 'visibility must be public, pin or private.');
        }
        $pin = $data['pin'] ?? null;
        if ($pin !== null && !$this->validEventPin($pin)) {
            return Response::error(400, 'invalid_request', 'The event PIN must be 4 to 12 digits and differ from the admin PIN.');
        }
        $slug = $data['slug'] ?? null;
        if ($slug !== null && !is_string($slug)) {
            return Response::error(400, 'invalid_request', 'The URL name must be text.');
        }
        $sharing = $data['sharing'] ?? null;
        if ($sharing !== null && !is_bool($sharing)) {
            return Response::error(400, 'invalid_request', 'sharing must be true or false.');
        }
        try {
            $event = $this->events->update($id, $name, $start, $end, $pin, $slug === null ? null : Slugs::normalize($slug), $sharing, $visibility);
        } catch (\InvalidArgumentException $e) {
            return Response::error(400, 'invalid_request', $e->getMessage());
        }

        return $event === null
            ? Response::error(404, 'event_not_found', 'This event does not exist.')
            : Response::json(200, ['id' => $event->id, 'slug' => $event->slug], ['Cache-Control' => 'no-store']);
    }

    /**
     * POST api/photo.php {"photo": "<id>", "action": "delete"} — admin only.
     * Deletes one photo; deleting a collage also deletes its original photos (for GallerySync media:
     * the whole capture job). Deletions are remembered so sync can never bring them back.
     */
    public function changePhoto(Request $request): Response
    {
        if ($error = $this->requireMethod($request, ['POST'])) {
            return $error;
        }
        if (!$this->sessionFor($request)->isAdmin($request->time())) {
            return Response::error(403, 'forbidden', 'Enter the admin PIN to delete photos.');
        }
        $data = $request->json();
        $key = $data['photo'] ?? null;
        if ($data === null || ($data['action'] ?? null) !== 'delete' || (!$this->library->isSafeFilename($key) && MetadataRules::uuid($key) !== $key)) {
            return Response::error(400, 'invalid_request', 'Expected {"photo": "<id>", "action": "delete"}.');
        }
        $catalog = $this->catalog();
        if ($catalog instanceof Response) {
            return $catalog;
        }
        $eventId = $catalog->eventIdForPhoto($key);
        $photo = $catalog->photo($key);
        if ($eventId === null || $photo === null) {
            return Response::error(404, 'photo_not_found', 'The photo was not found.');
        }
        $relations = $catalog->relations($eventId);
        $byKey = [];
        foreach ($catalog->photos($eventId) as $p) {
            $byKey[$p->id] = $p;
        }
        $targets = array_values(array_filter(array_map(static fn (string $k): ?Photo => $byKey[$k] ?? null, [$key, ...($relations['originals'][$key] ?? [])])));
        $legacy = array_values(array_filter($targets, static fn (Photo $p): bool => $p->media === null));
        $synced = [];
        if ($photo->media !== null) {
            $collage = ($relations['originals'][$key] ?? []) !== [] || in_array($photo->media->type, ['collage', 'animation', 'multicamera'], true);
            $synced[] = $collage ? ['job', $photo->media->job] : ['media', $photo->id];
        }
        foreach ($targets as $target) {
            $this->thumbnailer->forget($target);
        }
        $deleted = $this->events->deletePhotos($legacy, $synced, $this->fileDeleter(), $request->time());

        return Response::json(200, ['deletedPhotos' => $deleted], ['Cache-Control' => 'no-store']);
    }

    /**
     * POST api/share.php — share links (bearer tokens in URLs):
     *   {"token": "..."}                                        open a share link: sets guest access, returns where it points
     *   {"action": "issue", "type": "photo", "photo": "<id>"}   share link for a photo (anyone who can see it)
     *   {"action": "issue", "type": "event", "eventId": 5}      share link for an event (event-wide access + sharing enabled)
     *   {"action": "revoke", "scope": "event", "eventId": 5, "includePhotos": false, "pin": "" }   admin
     *   {"action": "revoke", "scope": "photo", "photo": "<id>"}                                   admin
     */
    public function share(Request $request): Response
    {
        if ($error = $this->requireMethod($request, ['POST'])) {
            return $error;
        }
        $data = $request->json();
        if ($data === null) {
            return Response::error(400, 'invalid_request', 'Expected a JSON request.');
        }
        $catalog = $this->catalog();
        if ($catalog instanceof Response) {
            return $catalog;
        }
        $session = $this->sessionFor($request);
        $now = $request->time();
        $access = new Access($session, $catalog, $now);

        return match ($data['action'] ?? 'open') {
            'open' => $this->openShareLink($request, $data, $catalog, $session),
            'issue' => $this->issueShareLink($data, $catalog, $access, $now),
            'revoke' => $this->revokeShareLinks($data, $catalog, $access, $now),
            default => Response::error(400, 'invalid_request', 'Unknown action.'),
        };
    }

    /**
     * GET  api/devices.php — photo booths allowed to upload (admin only).
     * POST api/devices.php {"action": "create", "name": "Booth 1", "deviceId"?: "..."} — returns the credential once.
     * POST api/devices.php {"action": "rotate"|"enable"|"disable"|"delete", "id": "..."}
     */
    public function devices(Request $request): Response
    {
        if ($error = $this->requireMethod($request, ['GET', 'HEAD', 'POST'])) {
            return $error;
        }
        if (!$this->sessionFor($request)->isAdmin($request->time()) || $this->devices === null) {
            return Response::error(403, 'forbidden', 'Enter the admin PIN to manage photo booths.');
        }
        $list = fn (array $extra = []): Response => Response::json(200, ['devices' => $this->devices->list(), ...$extra], ['Cache-Control' => 'no-store']);
        if ($request->method !== 'POST') {
            return $list();
        }
        $data = $request->json();
        $action = $data['action'] ?? null;
        if ($action === 'create') {
            $name = is_string($data['name'] ?? null) ? trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $data['name'])) : '';
            $deviceId = ($data['deviceId'] ?? '') === '' ? null : MetadataRules::deviceId($data['deviceId']);
            if ($name === '' || mb_strlen($name) > 60 || (($data['deviceId'] ?? '') !== '' && $deviceId === null)) {
                return Response::error(400, 'invalid_request', 'Enter a name (up to 60 characters). A device id must be a UUID or use a-z, 0-9, ".", "_" and "-".');
            }
            $created = $this->devices->create($name, $deviceId, $request->time());
            if ($created === null) {
                return Response::error(400, 'invalid_request', 'A photo booth with this device id already exists.');
            }

            return $list(['credential' => ['deviceId' => $created[0]['id'], 'token' => $created[1]]]);
        }
        $id = is_string($data['id'] ?? null) ? $data['id'] : '';
        $ok = match ($action) {
            'rotate' => ($token = $this->devices->rotate($id, $request->time())) !== null,
            'enable' => $this->devices->setEnabled($id, true),
            'disable' => $this->devices->setEnabled($id, false),
            'delete' => $this->devices->delete($id),
            default => null,
        };
        if ($ok === null) {
            return Response::error(400, 'invalid_request', 'Unknown action.');
        }
        if (!$ok) {
            return Response::error(404, 'device_not_found', 'This photo booth does not exist.');
        }

        return $list($action === 'rotate' ? ['credential' => ['deviceId' => $id, 'token' => $token ?? '']] : []);
    }

    /**
     * GET  api/settings.php — current app settings (admin only).
     * POST api/settings.php {"adminSessionMinutes": 15, ..., "adminPin": "4826"} — change some (admin only).
     */
    public function settings(Request $request): Response
    {
        if ($error = $this->requireMethod($request, ['GET', 'HEAD', 'POST'])) {
            return $error;
        }
        if (!$this->sessionFor($request)->isAdmin($request->time())) {
            return Response::error(403, 'forbidden', 'Enter the admin PIN to see the app settings.');
        }
        if ($request->method !== 'POST') {
            return Response::json(200, Settings::current($this->config), ['Cache-Control' => 'no-store']);
        }

        $data = $request->json();
        if ($data === null) {
            return Response::error(400, 'invalid_request', 'Expected a JSON request.');
        }
        [$valid, $problem] = Settings::validate($data, $this->config->adminPin);
        if ($problem !== null) {
            return Response::error(400, 'invalid_request', $problem);
        }
        Settings::save($this->config->dataDir, $valid);
        $updated = Config::fromArray(array_replace(get_object_vars($this->config), $valid));

        return Response::json(200, Settings::current($updated), ['Cache-Control' => 'no-store']);
    }

    /** GET api/image.php?photo={id}&v={revision} or &file={sha256} — the image, for viewing. */
    public function image(Request $request): Response
    {
        $photo = $this->authorizedPhoto($request);
        if ($photo instanceof Response) {
            return $photo;
        }

        return $this->original($photo);
    }

    /** GET api/download.php?photo={id}&… — the image as an attachment. */
    public function download(Request $request): Response
    {
        $photo = $this->authorizedPhoto($request);
        if ($photo instanceof Response) {
            return $photo;
        }

        return new Response(200, [
            'Content-Type' => $photo->contentType,
            'Content-Length' => (string) $photo->size,
            'Content-Disposition' => sprintf(
                'attachment; filename="%s"; filename*=UTF-8\'\'%s',
                $photo->filename,
                rawurlencode($photo->filename),
            ),
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ], file: $photo->path);
    }

    /** GET api/thumbnail.php?photo={id}&… — cached gallery thumbnail. */
    public function thumbnail(Request $request): Response
    {
        $photo = $this->authorizedPhoto($request);
        if ($photo instanceof Response) {
            return $photo;
        }

        $thumbnail = $this->thumbnailer->thumbnailFor($photo);
        if ($thumbnail === null) {
            return $this->original($photo); // thumbnails unavailable: use the original
        }

        return new Response(200, [
            'Content-Type' => 'image/jpeg',
            'Content-Length' => (string) filesize($thumbnail),
            // URLs carry the revision. "private" keeps shared caches from storing PIN-protected images.
            'Cache-Control' => 'private, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ], file: $thumbnail);
    }

    public static function etagMatches(string $ifNoneMatch, string $etag): bool
    {
        // Apache's mod_deflate appends "-gzip" (or "-br") to ETags it compresses.
        $normalize = static fn (string $tag): string => (string) preg_replace(
            ['/^W\//', '/-(gzip|br|deflate)"$/'],
            ['', '"'],
            trim($tag),
        );
        $wanted = $normalize($etag);
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*' || $normalize($candidate) === $wanted) {
                return true;
            }
        }

        return false;
    }

    /** @param 'admin'|'open'|'pin'|'share'|'photo'|'none' $level */
    private function eventItem(EventCatalog $catalog, Event $event, string $level): array
    {
        $photos = $catalog->photos($event->id);
        $admin = $level === 'admin';
        $item = [
            'id' => $event->id,
            'name' => $event->name,
            'slug' => $event->slug,
            'start' => self::iso($event->start),
            'end' => self::iso($event->end),
            'photoCount' => $catalog->galleryCount($event->id),
            'firstPhotoAt' => $photos === [] ? null : self::iso($photos[array_key_last($photos)]->modifiedAt),
            'lastPhotoAt' => $photos === [] ? null : self::iso($photos[0]->modifiedAt),
            'unlocked' => in_array($level, ['admin', 'open', 'pin', 'share'], true),
            'visibility' => $event->visibility,
            'sharing' => $event->sharing,
            'access' => $level,
        ];
        // The PIN is for admins, and for guests with event-wide access to a PIN-protected event while event sharing is enabled.
        if ($admin || ($event->visibility === Event::PIN && $event->sharing && in_array($level, ['pin', 'share'], true))) {
            $item['pin'] = $event->pin;
        }
        if ($admin) {
            $item['slugs'] = $event->slugs;
        }

        return $item;
    }

    /** @param array<string, mixed> $data */
    private function openShareLink(Request $request, array $data, EventCatalog $catalog, Session $session): Response
    {
        $token = $data['token'] ?? null;
        $record = null;
        $hash = ShareTokens::isWellFormed($token) ? ShareTokens::hash((string) $token) : null;
        $guard = $this->shareGuard ?? PinGuard::forShareTokens($this->config);
        $result = $guard->attempt($request->ip, $request->time(), function () use ($catalog, $hash, &$record): bool {
            if ($hash === null) {
                return false; // only malformed tokens count as failures
            }
            // Unknown well-formed tokens are normal (QR codes of photos not uploaded yet, polled by waiting
            // guests, often many behind one Wi-Fi) and 256-bit tokens can't be guessed, so they aren't counted.
            $found = $catalog->token(ShareTokens::idForHash($hash));
            if ($found !== null && hash_equals((string) $found['hash'], $hash)) {
                $record = $found;
            }

            return true;
        });
        if ($result === 'blocked') {
            return Response::error(429, 'too_many_attempts', 'Too many attempts. Please wait a while and try again.');
        }
        if ($record === null) {
            // Unknown: possibly a QR code from an offline booth whose photo has not been uploaded yet.
            return Response::error(404, 'token_not_found', 'This photo is not available yet.');
        }
        if (($record['revokedAt'] ?? null) !== null) {
            return Response::error(410, 'token_revoked', 'This share link is no longer valid.');
        }
        $eventId = $catalog->tokenEventId($record);
        $event = $eventId === null ? null : $catalog->event($eventId);
        $photoId = null;
        if (($record['type'] ?? '') === 'photo') {
            $key = (string) $record['media'];
            $photoId = $eventId === null ? null : ($catalog->relations($eventId)['collageOf'][$key] ?? $key);
            if ($photoId !== null && $catalog->photo($photoId) === null) {
                $photoId = null;
            }
            if ($event !== null && $photoId === null) {
                return Response::error(404, 'token_not_found', 'This photo is not available yet.');
            }
        }
        if ($event === null) {
            return Response::error(410, 'token_revoked', 'This share link is no longer valid.');
        }
        $session = $session->withToken(ShareTokens::idForHash((string) $hash), $request->time() + $this->config->eventSessionDays * 86400, $event->authGeneration);
        $level = (new Access($session, $catalog, $request->time()))->eventAccess($event);
        $grant = match ($level) {
            'admin', 'open', 'pin', 'share' => 'event',
            'photo' => 'photo',
            default => 'none',
        };

        return $this->withCookie(Response::json(200, [
            'type' => $record['type'],
            'eventId' => $event->id,
            'slug' => $event->slug,
            'photoId' => $photoId,
            'access' => $grant,
        ], ['Cache-Control' => 'no-store']), $session, $request);
    }

    /** @param array<string, mixed> $data */
    private function issueShareLink(array $data, EventCatalog $catalog, Access $access, int $now): Response
    {
        $secret = hash_hmac('sha256', 'photoz-share-secret', $this->key());
        if (($data['type'] ?? null) === 'event') {
            $event = $catalog->event((int) (self::positiveInt($data['eventId'] ?? null) ?? 0));
            if ($event === null) {
                return Response::error(404, 'event_not_found', 'This event does not exist.');
            }
            if (!$access->canViewEvent($event)) {
                return Response::error(403, 'forbidden', 'You need access to this event to share it.');
            }
            if (!$event->eventSharing()) {
                return Response::error(403, 'sharing_disabled', 'Sharing is turned off for this event.');
            }
            $token = $this->events->issueToken('event', (string) $event->id, $event->id, $secret, $now);

            return Response::json(200, ['token' => $token, 'url' => 'events/' . rawurlencode($event->slug) . '?token=' . $token], ['Cache-Control' => 'no-store']);
        }
        $key = $data['photo'] ?? null;
        $eventId = is_string($key) ? $catalog->eventIdForPhoto($key) : null;
        $event = $eventId === null ? null : $catalog->event($eventId);
        if ($event === null || !is_string($key)) {
            return Response::error(404, 'photo_not_found', 'The photo was not found.');
        }
        if (!$access->canViewPhoto($event, $key)) {
            return Response::error(401, 'locked', 'Enter the PIN to share this photo.');
        }
        $token = $this->events->issueToken('photo', $key, $event->id, $secret, $now);

        return Response::json(200, [
            'token' => $token,
            'url' => 'events/' . rawurlencode($event->slug) . '/photo/' . rawurlencode($key) . '?token=' . $token,
        ], ['Cache-Control' => 'no-store']);
    }

    /** @param array<string, mixed> $data */
    private function revokeShareLinks(array $data, EventCatalog $catalog, Access $access, int $now): Response
    {
        if (!$access->isAdmin()) {
            return Response::error(403, 'forbidden', 'Enter the admin PIN to revoke share links.');
        }
        if (($data['scope'] ?? null) === 'photo') {
            $key = $data['photo'] ?? null;
            if (!is_string($key) || $catalog->eventIdForPhoto($key) === null) {
                return Response::error(404, 'photo_not_found', 'The photo was not found.');
            }
            $revoked = $this->events->revokePhotoTokens($catalog->relatedKeys($key), $now);

            return Response::json(200, ['revokedTokens' => $revoked], ['Cache-Control' => 'no-store']);
        }
        if (($data['scope'] ?? null) !== 'event') {
            return Response::error(400, 'invalid_request', 'Unknown scope.');
        }
        $eventId = self::positiveInt($data['eventId'] ?? null);
        $event = $eventId === null ? null : $catalog->event($eventId);
        if ($event === null) {
            return Response::error(404, 'event_not_found', 'This event does not exist.');
        }
        $pin = $data['pin'] ?? '';
        if (!is_string($pin) || ($pin !== '' && !$this->validEventPin($pin))) {
            return Response::error(400, 'invalid_request', 'The new PIN must be 4 to 12 digits and differ from the admin PIN.');
        }
        $keys = array_map(static fn (Photo $p): string => $p->id, $catalog->photos($event->id));
        $updated = $this->events->revokeEventTokens($event->id, ($data['includePhotos'] ?? false) === true, $pin === '' ? null : $pin, $keys, $now);

        return Response::json(200, ['id' => $event->id, 'pinChanged' => $updated !== null && $updated->pin !== $event->pin], ['Cache-Control' => 'no-store']);
    }

    private function validEventPin(mixed $pin): bool
    {
        if (!is_string($pin) || $pin === $this->config->adminPin) {
            return false;
        }

        return (bool) preg_match('/^\d{4,12}$/', $pin);
    }

    /** @return \Closure(Photo): void deletes a validated photo file directly inside mediaDir only */
    private function fileDeleter(): \Closure
    {
        $mediaDir = realpath($this->config->mediaDir);

        return static function (Photo $photo) use ($mediaDir): void {
            if ($photo->media === null && $mediaDir !== false && dirname($photo->path) === $mediaDir && is_file($photo->path) && !is_link($photo->path)) {
                @unlink($photo->path);
            }
        };
    }

    /** @return \Closure(Photo): ?string */
    private function contentHasher(): \Closure
    {
        return fn (Photo $photo): ?string => $this->library->contentHash($photo);
    }

    private function original(Photo $photo): Response
    {
        return new Response(200, [
            'Content-Type' => $photo->contentType,
            'Content-Length' => (string) $photo->size,
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ], file: $photo->path);
    }

    private function catalog(): EventCatalog|Response
    {
        try {
            return $this->events->reconcile($this->library->listPhotos(), $this->contentHasher());
        } catch (MediaUnavailableException) {
            return Response::error(503, 'media_unavailable', 'The photo gallery is temporarily unavailable.');
        }
    }

    private function authorizedPhoto(Request $request): Photo|Response
    {
        if ($error = $this->requireMethod($request, ['GET', 'HEAD'])) {
            return $error;
        }
        $key = $request->query['photo'] ?? null;
        $uuid = MetadataRules::uuid($key);
        if ($uuid !== null && $uuid === $key) {
            $record = $this->events->mediaRecord($uuid);
            $sha = $request->query['file'] ?? null;
            $file = $record === null ? null : (is_string($sha) && $sha !== '' ? $record->file($sha) : $record->latest());
            $photo = $record === null || $file === null ? null : Photo::fromMedia($record, $this->events->archive(), $file);
            $event = $record === null ? null : $this->events->find($record->eventId);
            if ($photo !== null && !is_file($photo->path)) {
                $photo = null;
            }
        } else {
            if (!$this->library->isSafeFilename($key)) {
                return Response::error(400, 'invalid_photo', 'The photo name is not valid.');
            }
            $photo = $this->library->findPhoto($key);
            $event = $photo === null ? null : $this->events->eventForPhoto($photo, $this->library->contentHash($photo));
        }
        if ($photo === null || $event === null) {
            return Response::error(404, 'photo_not_found', 'The photo was not found or is not ready yet.');
        }
        $session = $this->sessionFor($request);
        if ($session->tokens === []) {
            $allowed = (new Access($session, null, $request->time()))->canViewEvent($event);
        } else {
            // Share-link grants are checked against the full, current state (revocations, sharing policy).
            $catalog = $this->catalog();
            if ($catalog instanceof Response) {
                return $catalog;
            }
            $current = $catalog->event($event->id);
            $allowed = $current !== null && (new Access($session, $catalog, $request->time()))->canViewPhoto($current, $photo->id);
        }
        if (!$allowed) {
            return Response::error(401, 'locked', 'Enter the PIN to see this photo.');
        }

        return $photo;
    }

    private function sessionFor(Request $request): Session
    {
        if ($request->sessionCookie === null) {
            return new Session();
        }

        return Session::fromCookie($request->sessionCookie, $this->key(), $request->time());
    }

    private function sessionResponse(Session $session, int $now): Response
    {
        $catalog = $this->catalog();

        return Response::json(200, [
            'admin' => $session->isAdmin($now),
            'unlockedEventIds' => $catalog instanceof EventCatalog ? (new Access($session, $catalog, $now))->guestEventIds() : [],
        ], ['Cache-Control' => 'no-store']);
    }

    private function withCookie(Response $response, Session $session, Request $request): Response
    {
        $expires = $session->expiresAt();
        $value = $expires > $request->time() ? $session->toCookie($this->key()) : '';
        $cookie = sprintf(
            '%s=%s; Path=/; Expires=%s; HttpOnly; SameSite=Strict%s',
            Session::COOKIE,
            $value,
            gmdate('D, d M Y H:i:s \G\M\T', $value === '' ? 1 : $expires),
            $request->https ? '; Secure' : '',
        );

        return new Response($response->status, $response->headers + ['Set-Cookie' => $cookie], $response->body);
    }

    private function key(): string
    {
        return $this->sessionKey ??= Session::key($this->config);
    }

    /** @param list<string> $allowed */
    private function requireMethod(Request $request, array $allowed): ?Response
    {
        if (in_array($request->method, $allowed, true)) {
            return null;
        }
        $response = Response::error(405, 'method_not_allowed', 'This request method is not supported.');

        return new Response(405, $response->headers + ['Allow' => implode(', ', $allowed)], $response->body);
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[1-9]\d{0,8}$/', $value)) {
            return (int) $value;
        }

        return null;
    }

    private static function parseTime(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})$/', $value)) {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value))->getTimestamp();
        } catch (\Exception) {
            return null;
        }
    }

    private static function iso(int $time): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $time);
    }
}
