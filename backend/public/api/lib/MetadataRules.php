<?php

declare(strict_types=1);

namespace Photoz;

/** Version-independent validation helpers shared by the photobooth adapters. */
final class MetadataRules
{
    public const CONTENT_TYPES = ['image/jpeg', 'image/png', 'image/gif'];
    private const FILENAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9 ._()~+\-]{0,250}$/';

    /** Canonical lower-case hyphenated UUID, accepting the 32-digit form too; null when invalid. */
    public static function uuid(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $hex = strtolower(str_replace('-', '', trim($value, " {}\t")));
        if (!preg_match('/^[0-9a-f]{32}$/', $hex)) {
            return null;
        }
        if (strlen(trim($value, " {}\t")) === 36 && !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', trim($value, " {}\t"))) {
            return null;
        }

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }

    public static function sha256(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[0-9a-fA-F]{64}$/', $value) ? strtolower($value) : null;
    }

    public static function filename(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $name = basename(str_replace('\\', '/', $value));
        if ($name !== $value || !preg_match(self::FILENAME_PATTERN, $name) || str_contains($name, '..')) {
            return null;
        }
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return in_array($extension, ['jpg', 'jpeg', 'png', 'gif'], true) ? $name : null;
    }

    public static function time(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/i', $value)) {
            return null;
        }
        try {
            // Without an offset the time is interpreted as UTC.
            return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->getTimestamp();
        } catch (\Exception) {
            return null;
        }
    }

    public static function bool(mixed $value): ?bool
    {
        return match (true) {
            is_bool($value) => $value,
            $value === 1, $value === '1', $value === 'true' => true,
            $value === 0, $value === '0', $value === 'false' => false,
            default => null,
        };
    }

    public static function nonNegativeInt(mixed $value): ?int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d{1,9}$/', $value)) {
            return (int) $value;
        }

        return null;
    }

    public static function deviceId(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $uuid = self::uuid($value);
        if ($uuid !== null) {
            return $uuid;
        }

        return preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $value) ? $value : null;
    }

    public static function invalid(string $message): IngestException
    {
        return new IngestException(400, 'invalid_metadata', $message);
    }
}
