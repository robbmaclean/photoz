<?php

declare(strict_types=1);

namespace Photoz;

/** The parts of an HTTP request the API uses, so endpoint logic is testable without a server. */
final readonly class Request
{
    /**
     * @param array<string, mixed> $query
     * @param string $path for api/v1: the path below /api/v1/ (e.g. "media/<id>")
     * @param array<string, mixed> $post multipart form fields
     * @param array<string, UploadedFile> $files multipart files
     */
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
        public string $path = '',
        public ?string $authorization = null,
        public array $post = [],
        public array $files = [],
    ) {
    }

    public static function fromGlobals(): self
    {
        $https = (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        $contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
        $uri = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $v1 = strpos($uri, '/api/v1/');

        $files = [];
        foreach ($_FILES as $name => $entry) {
            $file = is_array($entry) ? UploadedFile::fromPhpEntry($entry) : null;
            if ($file !== null) {
                $files[(string) $name] = $file;
            }
        }
        // Some FastCGI setups only pass the Authorization header through the rewrite environment.
        $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
        if ($authorization === null && function_exists('getallheaders')) {
            foreach (getallheaders() as $name => $value) {
                if (strtolower((string) $name) === 'authorization') {
                    $authorization = (string) $value;
                }
            }
        }

        return new self(
            method: strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            query: $_GET,
            body: str_starts_with(strtolower($contentType), 'multipart/') ? '' : (string) file_get_contents('php://input', length: 64 * 1024),
            sessionCookie: isset($_COOKIE[Session::COOKIE]) ? (string) $_COOKIE[Session::COOKIE] : null,
            ifNoneMatch: $_SERVER['HTTP_IF_NONE_MATCH'] ?? null,
            contentType: $contentType,
            ip: (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'),
            https: $https,
            path: $v1 === false ? '' : rawurldecode(substr($uri, $v1 + 8)),
            authorization: is_string($authorization) && $authorization !== '' ? $authorization : null,
            post: $_POST,
            files: $files,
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

    public function bearerToken(): ?string
    {
        if ($this->authorization === null || !preg_match('/^Bearer\s+(\S+)$/i', trim($this->authorization), $m)) {
            return null;
        }

        return $m[1];
    }
}
