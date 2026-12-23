<?php

declare(strict_types=1);

namespace Photoz;

final readonly class Config
{
    /** Public default from the repository; only usable locally or during the first 24 h on a server. */
    public const DEFAULT_ADMIN_PIN = '1234';

    /**
     * @param list<string> $extensions
     */
    public function __construct(
        public string $mediaDir,
        public string $apiUrl,
        public ?string $cacheDir,
        public string $dataDir,
        public ?string $archiveDir = null,
        public string $adminPin = '1234',
        public array $extensions = ['jpg', 'jpeg', 'png'],
        public int $settleSeconds = 2,
        public int $minBytes = 1024,
        public bool $thumbnails = true,
        public int $thumbnailMaxSize = 720,
        public int $thumbnailQuality = 80,
        public string $timeZone = 'America/Los_Angeles',
        public int $eventEndHour = 6,
        public int $eventPinDigits = 6,
        public int $adminSessionMinutes = 15,
        public int $eventSessionDays = 400,
        public string $newEventPin = '',
        public int $collageWindowSeconds = 30,
        public int $pinAttemptWindowMinutes = 15,
        public int $pinAttemptsPerIp = 8,
        public int $pinAttemptsGlobal = 30,
        public int $pinGlobalLockoutMinutes = 60,
        public int $shareAttemptsPerIp = 1000,
        public string $photoboothVersion = 'v9',
        public int $maxUploadBytes = 52_428_800,
    ) {
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function fromArray(array $values): self
    {
        return new self(
            mediaDir: rtrim((string) $values['mediaDir'], '/\\'),
            apiUrl: trim((string) $values['apiUrl'], '/'),
            cacheDir: isset($values['cacheDir']) ? rtrim((string) $values['cacheDir'], '/\\') : null,
            dataDir: rtrim((string) $values['dataDir'], '/\\'),
            archiveDir: isset($values['archiveDir']) ? rtrim((string) $values['archiveDir'], '/\\') : null,
            adminPin: (string) ($values['adminPin'] ?? '1234'),
            extensions: array_values(array_map(
                static fn ($ext): string => strtolower((string) $ext),
                (array) ($values['extensions'] ?? ['jpg', 'jpeg', 'png']),
            )),
            settleSeconds: (int) ($values['settleSeconds'] ?? 2),
            minBytes: (int) ($values['minBytes'] ?? 1024),
            thumbnails: (bool) ($values['thumbnails'] ?? true),
            thumbnailMaxSize: (int) ($values['thumbnailMaxSize'] ?? 720),
            thumbnailQuality: (int) ($values['thumbnailQuality'] ?? 80),
            timeZone: (string) ($values['timeZone'] ?? 'America/Los_Angeles'),
            eventEndHour: (int) ($values['eventEndHour'] ?? 6),
            eventPinDigits: max(4, min(9, (int) ($values['eventPinDigits'] ?? 6))),
            adminSessionMinutes: (int) ($values['adminSessionMinutes'] ?? 15),
            eventSessionDays: (int) ($values['eventSessionDays'] ?? 400),
            newEventPin: (string) ($values['newEventPin'] ?? ''),
            collageWindowSeconds: (int) ($values['collageWindowSeconds'] ?? 30),
            pinAttemptWindowMinutes: (int) ($values['pinAttemptWindowMinutes'] ?? 15),
            pinAttemptsPerIp: (int) ($values['pinAttemptsPerIp'] ?? 8),
            pinAttemptsGlobal: (int) ($values['pinAttemptsGlobal'] ?? 30),
            pinGlobalLockoutMinutes: (int) ($values['pinGlobalLockoutMinutes'] ?? 60),
            shareAttemptsPerIp: (int) ($values['shareAttemptsPerIp'] ?? 1000),
            photoboothVersion: (string) ($values['photoboothVersion'] ?? 'v9'),
            maxUploadBytes: (int) ($values['maxUploadBytes'] ?? 52_428_800),
        );
    }
}
