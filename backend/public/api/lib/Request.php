<?php

declare(strict_types=1);

namespace Photoz;

/** The parts of an HTTP request the API uses, so endpoint logic is testable without a server. */
final readonly class Request
{
    /** @param array<string, mixed> $query */
    public function __construct(
        public string $method = 'GET',
        public array $query = [],
        public string $body = '',
        public ?string $sessionCookie = null,
        public ?string $ifNoneMatch = null,
        public string $contentType = '',
        public string $ip = '0.0.0.0',
        public bool $https = false,
        public ?int $now = null,
    ) {
    }

    public static function fromGlobals(): self
    {
        $https = (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';

        return new self(
            method: strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            query: $_GET,
            body: (string) file_get_contents('php://input', length: 64 * 1024),
            sessionCookie: isset($_COOKIE[Session::COOKIE]) ? (string) $_COOKIE[Session::COOKIE] : null,
            ifNoneMatch: $_SERVER['HTTP_IF_NONE_MATCH'] ?? null,
            contentType: (string) ($_SERVER['CONTENT_TYPE'] ?? ''),
            ip: (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'),
            https: $https,
        );
    }

    public function time(): int
    {
        return $this->now ?? time();
    }

    /** @return array<string, mixed>|null */
    public function json(): ?array
    {
        if (!str_starts_with(strtolower($this->contentType), 'application/json')) {
            return null;
        }
        $data = json_decode($this->body, true);

        return is_array($data) ? $data : null;
    }
}
