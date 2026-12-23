<?php

declare(strict_types=1);

namespace Photoz;

/**
 * GallerySync REST API v1 for photo booths (contracts/gallerysync-v1.openapi.yaml). Every request
 * needs "Authorization: Bearer <device credential>" (DeviceRegistry). Routes, below /api/v1/:
 *
 *   POST media                       upload one immutable file + metadata (multipart)
 *   GET  media/{identifier}          archival status of a media item (own items only)
 *   POST deletions                   intentional deletion (idempotent per operation_id)
 *   GET  deletions?cursor=&limit=    deletions affecting this device, after an opaque cursor
 *   GET  events/{event_id}/settings  event metadata and integration settings
 *
 * The integration API version (v1) is independent of the photobooth-app version; version-specific
 * metadata handling lives in the PhotoboothAdapter selected in the app settings.
 */
final class GallerySyncApi
{
    public function __construct(
        private readonly Config $config,
        private readonly EventStore $events,
        private readonly DeviceRegistry $devices,
        private readonly PhotoLibrary $library,
        private readonly PinGuard $authGuard,
    ) {
    }

    public function handle(Request $request): Response
    {
        try {
            $device = $this->authenticate($request);
            $path = trim($request->path, '/');

            return match (true) {
                $path === 'media' => $this->method($request, 'POST') ?? $this->upload($request, $device),
                (bool) preg_match('#^media/([^/]+)$#', $path, $m) => $this->method($request, 'GET') ?? $this->status($m[1], $device),
                $path === 'deletions' && $request->method === 'POST' => $this->delete($request, $device),
                $path === 'deletions' => $this->method($request, 'GET') ?? $this->deletions($request, $device),
                (bool) preg_match('#^events/([^/]+)/settings$#', $path, $m) => $this->method($request, 'GET') ?? $this->eventSettings($m[1]),
                default => throw new IngestException(404, 'not_found', 'Unknown API endpoint.'),
            };
        } catch (IngestException $e) {
            return $e->toResponse();
        } catch (MediaUnavailableException) {
            return (new IngestException(503, 'media_unavailable', 'The gallery is temporarily unavailable.', true))->toResponse();
        }
    }

    private function authenticate(Request $request): string
    {
        $device = null;
        $credential = $request->bearerToken();
        $result = $this->authGuard->attempt($request->ip, $request->time(), function () use ($credential, &$device): bool {
            $device = $this->devices->authenticate($credential);

            return $device !== null;
        });
        if ($result === 'blocked') {
            throw new IngestException(429, 'rate_limited', 'Too many failed authentication attempts. Retry later.', true);
        }
        if ($device === null) {
            throw new IngestException(401, 'unauthorized', 'A valid device credential is required.');
        }

        return $device;
    }

    private function upload(Request $request, string $device): Response
    {
        $metadata = $this->metadata($request);
        $adapter = PhotoboothAdapterFactory::forConfig($this->config);
        $m = $adapter->normalize($metadata);
        if ($m->deviceId !== $device) {
            throw new IngestException(403, 'device_mismatch', 'device_id does not match the authenticated device.');
        }

        $file = $request->files['file'] ?? null;
        if ($file === null || $file->error === UPLOAD_ERR_NO_FILE) {
            throw new IngestException(400, 'invalid_request', 'The multipart "file" part is missing.');
        }
        if (in_array($file->error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $file->size > $this->config->maxUploadBytes || $m->byteSize > $this->config->maxUploadBytes) {
            throw new IngestException(413, 'payload_too_large', 'The file is larger than this gallery accepts.');
        }
        if ($file->error !== UPLOAD_ERR_OK) {
            throw new IngestException(400, 'upload_incomplete', 'The upload did not complete. Please retry.', true);
        }

        $archive = $this->events->archive();
        $archive->cleanStaging($request->time());
        $staged = $archive->stage($file);
        try {
            clearstatcache(true, $staged);
            $size = (int) filesize($staged);
            if ($size !== $m->byteSize || hash_file('sha256', $staged) !== $m->sha256) {
                throw new IngestException(422, 'integrity_mismatch', 'The received file does not match byte_size/sha256.', true);
            }
            $info = ImageValidator::inspect($staged, $size);
            if ($info === null) {
                throw new IngestException(422, 'invalid_image', 'The file is not a complete JPEG, PNG or GIF image.');
            }
            if ($info['contentType'] !== $m->contentType) {
                throw new IngestException(422, 'content_type_mismatch', "The file is {$info['contentType']}, not {$m->contentType}.");
            }
            try {
                $legacy = $this->library->listPhotos();
            } catch (MediaUnavailableException) {
                $legacy = [];
            }
            $result = $this->events->ingest($m, $device, $info, $staged, $legacy, fn (Photo $p): ?string => $this->library->contentHash($p), $request->time());
        } finally {
            $archive->discard($staged);
        }

        return Response::json($result['duplicate'] ? 200 : 201, [
            'status' => 'archived',
            'identifier' => $m->identifier,
            'job_identifier' => $m->job,
            'revision' => $m->revision,
            'file_role' => $m->role,
            'sha256' => $m->sha256,
            'byte_size' => $m->byteSize,
            'duplicate' => $result['duplicate'],
            'event_created' => $result['eventCreated'],
            'event' => $this->eventPayload($result['event']),
            'share_token' => ['status' => $result['token']],
        ], ['Cache-Control' => 'no-store']);
    }

    private function status(string $rawId, string $device): Response
    {
        $id = MetadataRules::uuid($rawId) ?? throw new IngestException(400, 'invalid_request', 'The identifier must be a UUID.');
        $record = $this->events->mediaRecord($id);
        if ($record === null || $record->device !== $device) {
            $tombstone = $this->events->tombstone($id);
            if ($tombstone !== null && ($tombstone['device'] ?? '') === $device) {
                return Response::json(200, [
                    'identifier' => $id,
                    'status' => 'deleted',
                    'deleted_at' => gmdate('Y-m-d\TH:i:s\Z', $tombstone['at']),
                ], ['Cache-Control' => 'no-store']);
            }
            throw new IngestException(404, 'media_not_found', 'This media item has not been archived.');
        }
        $event = $this->events->find($record->eventId);
        $file = static fn (MediaFile $f): array => ['sha256' => $f->sha256, 'byte_size' => $f->size, 'filename' => $f->filename, 'content_type' => $f->contentType];
        $tokenStatus = 'none';
        $catalogTokens = $record->tokenIds;
        if ($catalogTokens !== []) {
            $tokenStatus = 'registered';
            foreach ($catalogTokens as $tokenId) {
                if ($this->tokenRevoked($tokenId)) {
                    $tokenStatus = 'revoked';
                }
            }
        }

        return Response::json(200, [
            'identifier' => $record->id,
            'job_identifier' => $record->job,
            'status' => 'archived',
            'event' => $event === null ? null : $this->eventPayload($event),
            'originals' => array_map($file, $record->originals),
            'revisions' => array_map(static fn (MediaFile $f): array => ['revision' => $f->revision] + $file($f), array_values($record->revisions)),
            'share_token' => ['status' => $tokenStatus],
        ], ['Cache-Control' => 'no-store']);
    }

    private function delete(Request $request, string $device): Response
    {
        $data = $request->json() ?? throw new IngestException(400, 'invalid_request', 'Expected a JSON request.');
        $operation = MetadataRules::uuid($data['operation_id'] ?? null) ?? throw new IngestException(400, 'invalid_request', 'operation_id must be a UUID.');
        if (MetadataRules::deviceId($data['device_id'] ?? null) !== $device) {
            throw new IngestException(403, 'device_mismatch', 'device_id does not match the authenticated device.');
        }
        $scope = $data['scope'] ?? null;
        $target = match ($scope) {
            'media' => MetadataRules::uuid($data['identifier'] ?? null),
            'job' => MetadataRules::uuid($data['job_identifier'] ?? null),
            default => throw new IngestException(400, 'invalid_request', 'scope must be "media" or "job".'),
        } ?? throw new IngestException(400, 'invalid_request', $scope === 'media' ? 'identifier must be a UUID.' : 'job_identifier must be a UUID.');

        $result = $this->events->deviceDeletion($operation, $device, $scope, $target, $request->time());

        return Response::json(200, [
            'status' => 'deleted',
            'operation_id' => $result['operationId'],
            'scope' => $result['scope'],
            $scope === 'media' ? 'identifier' : 'job_identifier' => $result['target'],
            'deleted_media' => $result['deletedMedia'],
            'repeated' => $result['repeated'],
        ], ['Cache-Control' => 'no-store']);
    }

    private function deletions(Request $request, string $device): Response
    {
        $cursor = $request->query['cursor'] ?? '';
        $after = 0;
        if (is_string($cursor) && $cursor !== '') {
            $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
            if ($decoded === false || !preg_match('/^d1:(\d{1,12})$/', $decoded, $m)) {
                throw new IngestException(400, 'invalid_cursor', 'The cursor is not valid.');
            }
            $after = (int) $m[1];
        }
        $limit = max(1, min(500, (int) ($request->query['limit'] ?? 100)));
        [$entries, $next, $more] = $this->events->deletionsSince($device, $after, $limit);

        return Response::json(200, [
            'deletions' => array_map(static fn (array $e): array => [
                'operation_id' => $e['operationId'],
                'scope' => $e['scope'],
                $e['scope'] === 'media' ? 'identifier' : 'job_identifier' => $e['target'],
                'origin' => $e['origin'],
                'deleted_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $e['at']),
            ], $entries),
            'next_cursor' => rtrim(strtr(base64_encode("d1:{$next}"), '+/', '-_'), '='),
            'has_more' => $more,
        ], ['Cache-Control' => 'no-store']);
    }

    private function eventSettings(string $rawId): Response
    {
        $event = preg_match('/^[1-9]\d{0,8}$/', $rawId) ? $this->events->find((int) $rawId) : null;
        if ($event === null) {
            throw new IngestException(404, 'event_not_found', 'This event does not exist.');
        }

        return Response::json(200, $this->eventPayload($event), ['Cache-Control' => 'no-store']);
    }

    /** @return array{id: string, name: string, slug: string, settings: array<string, mixed>} */
    private function eventPayload(Event $event): array
    {
        return [
            'id' => (string) $event->id,
            'name' => $event->displayName($this->config->timeZone),
            'slug' => $event->slug,
            // Small and extensible; devices must ignore settings they don't know.
            'settings' => ['event_sharing_enabled' => $event->eventSharing()],
        ];
    }

    /** @return array<string, mixed> */
    private function metadata(Request $request): array
    {
        $json = $request->post['metadata'] ?? null;
        if (!is_string($json) && isset($request->files['metadata']) && $request->files['metadata']->error === UPLOAD_ERR_OK && $request->files['metadata']->size <= 65536) {
            $json = (string) file_get_contents($request->files['metadata']->tmpPath);
        }
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data)) {
            throw new IngestException(400, 'invalid_metadata', 'The multipart "metadata" part must be a JSON object.');
        }

        return $data;
    }

    private function tokenRevoked(string $tokenId): bool
    {
        $record = $this->events->token($tokenId);

        return $record !== null && ($record['revokedAt'] ?? null) !== null;
    }

    private function method(Request $request, string $allowed): ?Response
    {
        if ($request->method === $allowed || ($allowed === 'GET' && $request->method === 'HEAD')) {
            return null;
        }
        $response = (new IngestException(405, 'method_not_allowed', 'This request method is not supported.'))->toResponse();

        return new Response(405, $response->headers + ['Allow' => $allowed], $response->body);
    }
}
