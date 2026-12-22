<?php

declare(strict_types=1);

namespace Photoz;

/**
 * Endpoint logic. Each method maps a Request to a Response; the thin files in api/*.php
 * only build the Request and send the result.
 *
 * Access model: every photo belongs to an event; viewing an event's photos (listing, originals,
 * downloads, thumbnails) requires the event's PIN or the admin PIN, remembered in a signed
 * session cookie. Editing and deleting events requires the admin PIN.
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
    ) {
    }

    /** GET api/events.php — all events (newest first) plus what this browser has unlocked. */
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
        $now = $request->time();
        $admin = $session->isAdmin($now);

        $active = $catalog->activeEvent()?->id;
        // Guests only learn about the current event and the events they unlocked; the archive is for admins.
        $visible = array_values(array_filter(
            $catalog->events,
            fn (Event $event): bool => $admin || $event->id === $active || self::canView($session, $event, $now),
        ));
        $events = array_map(function (Event $event) use ($catalog, $session, $now, $admin): array {
            $photos = $catalog->photos($event->id);
            // Count gallery items: a collage counts once, its originals are hidden behind it.
            $originals = array_sum(array_map('count', CollageGrouper::group($photos, $this->config->collageWindowSeconds)));
            $item = [
                'id' => $event->id,
                'name' => $event->name,
                'start' => self::iso($event->start),
                'end' => self::iso($event->end),
                'photoCount' => count($photos) - $originals,
                'firstPhotoAt' => $photos === [] ? null : self::iso($photos[array_key_last($photos)]->modifiedAt),
                'lastPhotoAt' => $photos === [] ? null : self::iso($photos[0]->modifiedAt),
                'unlocked' => self::canView($session, $event, $now),
                'open' => $event->pin === '',
            ];
            if ($admin) {
                $item['pin'] = $event->pin;
            }

            return $item;
        }, $visible);

        return Response::json(200, [
            'activeEventId' => $active,
            'admin' => $admin,
            'adminExpiresAt' => $admin ? self::iso($session->adminUntil) : null,
            'unlockedEventIds' => $session->unlockedEventIds($now),
            'unassignedPhotoCount' => $admin ? count($catalog->unassigned) : 0,
            'events' => $events,
        ], ['Cache-Control' => 'no-store']);
    }

    /** GET api/photos.php?event={id} — an event's photos, with ETag support. */
    public function listPhotos(Request $request): Response
    {
        if ($error = $this->requireMethod($request, ['GET', 'HEAD'])) {
            return $error;
        }
        $eventId = self::positiveInt($request->query['event'] ?? null);
        if ($eventId === null) {
            return Response::error(400, 'invalid_request', 'An event id is required.');
        }
        $catalog = $this->catalog();
        if ($catalog instanceof Response) {
            return $catalog;
        }
        $event = $catalog->event($eventId);
        if ($event === null) {
            return Response::error(404, 'event_not_found', 'This event does not exist.');
        }
        if (!self::canView($this->sessionFor($request), $event, $request->time())) {
            return Response::error(401, 'locked', 'Enter the PIN to see these photos.');
        }

        $photos = $catalog->photos($eventId);
        $originalsByCollage = CollageGrouper::group($photos, $this->config->collageWindowSeconds);
        $collageOf = [];
        foreach ($originalsByCollage as $collage => $originals) {
            foreach ($originals as $original) {
                $collageOf[$original] = $collage;
            }
        }
        $payload = ['photos' => array_map(
            fn (Photo $p): array => $p->toApi($this->config, $originalsByCollage[$p->filename] ?? [], $collageOf[$p->filename] ?? null),
            $photos,
        )];
        $response = Response::json(200, $payload);
        $etag = '"' . substr(hash('sha256', $response->body), 0, 32) . '"';
        // Private: the listing depends on the visitor's PIN unlock. Revalidate on every poll.
        $headers = ['ETag' => $etag, 'Cache-Control' => 'private, no-cache'];

        if ($request->ifNoneMatch !== null && self::etagMatches($request->ifNoneMatch, $etag)) {
            return new Response(304, $headers);
        }

        return new Response(200, $response->headers + $headers, $response->body);
    }

    /** GET api/locate.php?photo={filename} — which event a photo belongs to (for QR links). */
    public function locate(Request $request): Response
    {
        if ($error = $this->requireMethod($request, ['GET', 'HEAD'])) {
            return $error;
        }
        $filename = $request->query['photo'] ?? null;
        if (!$this->library->isSafeFilename($filename)) {
            return Response::error(400, 'invalid_photo', 'The photo name is not valid.');
        }
        $catalog = $this->catalog();
        if ($catalog instanceof Response) {
            return $catalog;
        }
        $eventId = $catalog->eventIdForPhoto($filename);
        if ($eventId === null) {
            // Same lenient matching as the frontend (letter case and extension differences).
            $stem = static fn (string $name): string => (string) preg_replace('/\.(jpe?g|png)$/', '', strtolower($name));
            foreach ($catalog->photosByEvent as $id => $photos) {
                foreach ($photos as $photo) {
                    if ($stem($photo->filename) === $stem($filename)) {
                        $eventId = $id;
                        break 2;
                    }
                }
            }
        }

        return $eventId === null
            ? Response::error(404, 'photo_not_found', 'The photo was not found or is not ready yet.')
            : Response::json(200, ['eventId' => $eventId], ['Cache-Control' => 'no-store']);
    }

    /**
     * GET  api/session.php — what this browser has unlocked.
     * POST api/session.php {"pin": "1234", "eventId": 5} — guest sign-in: only that event's PIN works.
     * POST api/session.php {"pin": "1234", "admin": true} — admin sign-in: only the admin PIN works.
     * POST api/session.php {"action": "lock"} — end the admin session (guest unlocks stay).
     * POST api/session.php {"action": "forget", "eventId": 5} — guest sign-out of one event.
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
            $session = $session->withoutEvent($forgetId);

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
                $unlocked = ['admin', $now + $this->config->adminSessionMinutes * 60];

                return true;
            }
            $event = $this->events->find((int) $eventId);
            if ($event === null || $event->pin === '' || !hash_equals($event->pin, $pin)) {
                return false;
            }
            // Guest unlocks don't expire in practice (eventSessionDays, default 400 = browser cookie limit).
            $unlocked = [$event->id, $now + $this->config->eventSessionDays * 86400];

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
        $session = $unlocked[0] === 'admin' ? $session->withAdmin($unlocked[1]) : $session->withEvent($unlocked[0], $unlocked[1]);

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
     * POST api/event.php {"id": 5, "action": "update", "name": "...", "start": ISO, "end": ISO}
     * POST api/event.php {"id": 5, "action": "delete"} — deletes the event and its photo files.
     * Admin only.
     */
    public function changeEvent(Request $request): Response
    {
        if ($error = $this->requireMethod($request, ['POST'])) {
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
            $deleted = $this->events->delete($id, $photos, $this->fileDeleter());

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
        $pin = $data['pin'] ?? null;
        // An empty PIN makes the event open: anyone with the link can see it.
        if ($pin !== null && (!is_string($pin) || ($pin !== '' && !preg_match('/^\d{4,12}$/', $pin)) || $pin === $this->config->adminPin)) {
            return Response::error(400, 'invalid_request', 'The event PIN must be empty or 4 to 12 digits and differ from the admin PIN.');
        }
        $event = $this->events->update($id, $name, $start, $end, $pin);

        return $event === null
            ? Response::error(404, 'event_not_found', 'This event does not exist.')
            : Response::json(200, ['id' => $event->id], ['Cache-Control' => 'no-store']);
    }

    /**
     * POST api/photo.php {"photo": "<filename>", "action": "delete"} — admin only.
     * Deletes one photo; deleting a collage also deletes its original photos.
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
        $filename = $data['photo'] ?? null;
        if ($data === null || ($data['action'] ?? null) !== 'delete' || !$this->library->isSafeFilename($filename)) {
            return Response::error(400, 'invalid_request', 'Expected {"photo": "<filename>", "action": "delete"}.');
        }
        $catalog = $this->catalog();
        if ($catalog instanceof Response) {
            return $catalog;
        }
        $eventId = $catalog->eventIdForPhoto($filename);
        if ($eventId === null) {
            return Response::error(404, 'photo_not_found', 'The photo was not found.');
        }
        $eventPhotos = $catalog->photos($eventId);
        $names = [$filename, ...(CollageGrouper::group($eventPhotos, $this->config->collageWindowSeconds)[$filename] ?? [])];
        $targets = array_values(array_filter($eventPhotos, static fn (Photo $p): bool => in_array($p->filename, $names, true)));

        $deleted = $this->events->deletePhotos($targets, $this->fileDeleter());

        return Response::json(200, ['deletedPhotos' => $deleted], ['Cache-Control' => 'no-store']);
    }

    /** @return \Closure(Photo): void deletes a validated photo file directly inside mediaDir only */
    private function fileDeleter(): \Closure
    {
        $mediaDir = realpath($this->config->mediaDir);

        return static function (Photo $photo) use ($mediaDir): void {
            if ($mediaDir !== false && dirname($photo->path) === $mediaDir && is_file($photo->path) && !is_link($photo->path)) {
                @unlink($photo->path);
            }
        };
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

    /** GET api/image.php?photo={filename}&v={revision} — the original image, for viewing. */
    public function image(Request $request): Response
    {
        $photo = $this->authorizedPhoto($request);
        if ($photo instanceof Response) {
            return $photo;
        }

        return $this->original($photo);
    }

    /** GET api/download.php?photo={filename}&v={revision} — the original image as an attachment. */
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

    /** GET api/thumbnail.php?photo={filename}&v={revision} — cached gallery thumbnail. */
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
            return $this->events->reconcile($this->library->listPhotos());
        } catch (MediaUnavailableException) {
            return Response::error(503, 'media_unavailable', 'The photo gallery is temporarily unavailable.');
        }
    }

    private function authorizedPhoto(Request $request): Photo|Response
    {
        if ($error = $this->requireMethod($request, ['GET', 'HEAD'])) {
            return $error;
        }
        $filename = $request->query['photo'] ?? null;
        if (!$this->library->isSafeFilename($filename)) {
            return Response::error(400, 'invalid_photo', 'The photo name is not valid.');
        }
        $photo = $this->library->findPhoto($filename);
        $event = $photo === null ? null : $this->events->eventForPhoto($photo);
        if ($photo === null || $event === null) {
            return Response::error(404, 'photo_not_found', 'The photo was not found or is not ready yet.');
        }
        if (!self::canView($this->sessionFor($request), $event, $request->time())) {
            return Response::error(401, 'locked', 'Enter the PIN to see this photo.');
        }

        return $photo;
    }

    /** Events without a PIN are open to everyone; the others need an unlock (or admin). */
    private static function canView(Session $session, Event $event, int $now): bool
    {
        return $event->pin === '' || $session->canView($event->id, $now);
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
        return Response::json(200, [
            'admin' => $session->isAdmin($now),
            'unlockedEventIds' => $session->unlockedEventIds($now),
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
