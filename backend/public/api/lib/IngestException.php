<?php

declare(strict_types=1);

namespace Photoz;

/** A machine-readable failure of the GallerySync API (contracts/gallerysync-v1). */
final class IngestException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly bool $retryable = false,
    ) {
        parent::__construct($message);
    }

    public function toResponse(): Response
    {
        return Response::json($this->status, ['error' => [
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            'retryable' => $this->retryable,
        ]], ['Cache-Control' => 'no-store']);
    }
}
