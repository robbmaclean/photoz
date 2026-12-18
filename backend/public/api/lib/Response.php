<?php

declare(strict_types=1);

namespace Photoz;

/**
 * A plain HTTP response value so endpoint logic can be unit tested without a web server.
 */
final readonly class Response
{
    /**
     * @param array<string, string> $headers
     * @param string|null $file absolute path streamed as the body (instead of $body)
     */
    public function __construct(
        public int $status,
        public array $headers = [],
        public string $body = '',
        public ?string $file = null,
    ) {
    }

    /** @param array<string, string> $headers */
    public static function json(int $status, mixed $data, array $headers = []): self
    {
        return new self(
            $status,
            ['Content-Type' => 'application/json; charset=utf-8'] + $headers,
            json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        );
    }

    /** Error body defined by contracts/error.schema.json. */
    public static function error(int $status, string $code, string $message): self
    {
        return self::json($status, ['error' => ['code' => $code, 'message' => $message]], [
            'Cache-Control' => 'no-store',
        ]);
    }

    public function send(bool $includeBody = true): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }
        if (!$includeBody || $this->status === 304) {
            return;
        }
        if ($this->file !== null) {
            $handle = @fopen($this->file, 'rb');
            if ($handle === false) {
                http_response_code(404);

                return;
            }
            // Use the size of the file actually being streamed, in case it was replaced since validation.
            $stat = fstat($handle);
            if ($stat !== false && isset($this->headers['Content-Length'])) {
                header('Content-Length: ' . $stat['size']);
            }
            fpassthru($handle);
            fclose($handle);
        } else {
            echo $this->body;
        }
    }
}
