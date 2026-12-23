<?php

declare(strict_types=1);

namespace Photoz\Tests;

use Photoz\DeviceRegistry;
use Photoz\Request;
use Photoz\Response;
use Photoz\UploadedFile;

/** Helpers for simulated photo booth requests (no Raspberry Pi needed). */
trait BoothFixtures
{
    private int $seed = 1;

    private function device(string $id = 'booth-1'): string
    {
        [, $credential] = DeviceRegistry::forConfig($this->config())->create('Booth ' . $id, $id, $this->now);

        return $credential;
    }

    private static function uuid(string $label): string
    {
        $hex = substr(hash('sha256', $label), 0, 32);

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }

    /** A unique JPEG. */
    private function jpeg(int $width = 64, int $height = 48): string
    {
        return self::imageBytes('jpg', $width, $height, $this->seed++);
    }

    /**
     * @param array<string, mixed> $meta overrides (identifier/job given as labels are turned into UUIDs)
     */
    private function upload(string $credential, array $meta = [], ?string $bytes = null, string $device = 'booth-1'): Response
    {
        $bytes ??= $this->jpeg();
        $tmp = $this->root . '/upload-' . bin2hex(random_bytes(4));
        file_put_contents($tmp, $bytes);
        $meta += [
            'device_id' => $device,
            'photobooth_version' => '9.2.2',
            'identifier' => 'photo-1',
            'job_identifier' => 'job-1',
            'revision' => 1,
            'media_type' => 'image',
            'show_in_gallery' => true,
            'captured_at' => gmdate('Y-m-d\TH:i:s\Z', $this->now - 300),
            'capture_time_trusted' => true,
            'file_role' => 'processed',
            'filename' => 'clicked.jpg',
            'content_type' => 'image/jpeg',
            'byte_size' => strlen($bytes),
            'sha256' => hash('sha256', $bytes),
        ];
        foreach (['identifier', 'job_identifier'] as $key) {
            if (is_string($meta[$key]) && !preg_match('/^[0-9a-f-]{32,36}$/i', $meta[$key])) {
                $meta[$key] = self::uuid($meta[$key]);
            }
        }

        return $this->syncApi()->handle(new Request(
            'POST',
            contentType: 'multipart/form-data; boundary=x',
            ip: '10.0.0.9',
            now: $this->now,
            path: 'media',
            authorization: "Bearer {$credential}",
            post: ['metadata' => (string) json_encode($meta)],
            files: ['file' => new UploadedFile($tmp, strlen($bytes))],
        ));
    }

    private function deviceRequest(string $credential, string $method, string $path, ?array $body = null, array $query = []): Response
    {
        return $this->syncApi()->handle(new Request(
            $method,
            $query,
            $body === null ? '' : (string) json_encode($body),
            contentType: $body === null ? '' : 'application/json',
            ip: '10.0.0.9',
            now: $this->now,
            path: $path,
            authorization: "Bearer {$credential}",
        ));
    }

    private function decode(Response $response): array
    {
        return json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
    }

    private function adminCookieFor(): string
    {
        $response = $this->api()->session(new Request('POST', [], '{"pin":"1234","admin":true}', contentType: 'application/json', ip: '10.0.0.1', now: $this->now));
        preg_match('/^photoz_session=([^;]*)/', $response->headers['Set-Cookie'], $m);

        return $m[1];
    }

    private function call(string $method, array $query = [], ?string $cookie = null, ?array $body = null): Response
    {
        return $this->api()->{$method}(new Request(
            $body === null ? 'GET' : 'POST',
            $query,
            $body === null ? '' : (string) json_encode($body),
            $cookie,
            contentType: $body === null ? '' : 'application/json',
            ip: '10.0.0.1',
            now: $this->now,
        ));
    }

    private static function cookieOf(Response $response, ?string $previous = null): ?string
    {
        if (!isset($response->headers['Set-Cookie']) || !preg_match('/^photoz_session=([^;]*)/', $response->headers['Set-Cookie'], $m)) {
            return $previous;
        }

        return $m[1];
    }
}
