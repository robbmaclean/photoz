<?php

declare(strict_types=1);

namespace Photoz;

/**
 * Endpoint logic. Each method maps a request to a Response; the thin files in
 * api/*.php only gather request data and send the result.
 */
final class Api
{
    public function __construct(
        private readonly Config $config,
        private readonly PhotoLibrary $library,
        private readonly Thumbnailer $thumbnailer,
    ) {
    }

    /** GET api/photos.php — gallery listing with ETag support. */
    public function listPhotos(string $method, ?string $ifNoneMatch): Response
    {
        if ($error = $this->rejectMethod($method)) {
            return $error;
        }
        try {
            $photos = $this->library->listPhotos();
        } catch (MediaUnavailableException) {
            return Response::error(503, 'media_unavailable', 'The photo gallery is temporarily unavailable.');
        }

        $payload = ['photos' => array_map(fn (Photo $p): array => $p->toApi($this->config), $photos)];
        $response = Response::json(200, $payload);
        $etag = '"' . substr(hash('sha256', $response->body), 0, 32) . '"';
        $headers = [
            'ETag' => $etag,
            // Clients may store the listing but must revalidate it on every poll.
            'Cache-Control' => 'no-cache',
        ];

        if ($ifNoneMatch !== null && self::etagMatches($ifNoneMatch, $etag)) {
            return new Response(304, $headers);
        }

        return new Response(200, $response->headers + $headers, $response->body);
    }

    /** GET api/download.php?photo={filename} — original file as an attachment. */
    public function download(string $method, mixed $filename): Response
    {
        if ($error = $this->rejectMethod($method)) {
            return $error;
        }
        $photo = $this->findOrError($filename);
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
            'Cache-Control' => 'public, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ], file: $photo->path);
    }

    /** GET api/thumbnail.php?photo={filename}&v={revision} — cached gallery thumbnail. */
    public function thumbnail(string $method, mixed $filename): Response
    {
        if ($error = $this->rejectMethod($method)) {
            return $error;
        }
        $photo = $this->findOrError($filename);
        if ($photo instanceof Response) {
            return $photo;
        }

        $thumbnail = $this->thumbnailer->thumbnailFor($photo);
        if ($thumbnail === null) {
            // Fall back to the original image if thumbnails are unavailable.
            return new Response(302, [
                'Location' => '../' . $photo->toApi($this->config)['url'],
                'Cache-Control' => 'no-store',
            ]);
        }

        return new Response(200, [
            'Content-Type' => 'image/jpeg',
            'Content-Length' => (string) filesize($thumbnail),
            // URLs include the revision, so a changed photo gets a new URL.
            'Cache-Control' => 'public, max-age=31536000, immutable',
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

    private function rejectMethod(string $method): ?Response
    {
        if ($method === 'GET' || $method === 'HEAD') {
            return null;
        }
        $response = Response::error(405, 'method_not_allowed', 'Only GET requests are supported.');

        return new Response(405, $response->headers + ['Allow' => 'GET, HEAD'], $response->body);
    }

    private function findOrError(mixed $filename): Photo|Response
    {
        if (!$this->library->isSafeFilename($filename)) {
            return Response::error(400, 'invalid_photo', 'The photo name is not valid.');
        }
        $photo = $this->library->findPhoto($filename);

        return $photo ?? Response::error(404, 'photo_not_found', 'The photo was not found or is not ready yet.');
    }
}
