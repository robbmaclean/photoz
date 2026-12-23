<?php

declare(strict_types=1);

namespace Photoz;

/**
 * Event URL slugs: lower-case letters, digits and hyphens, never all digits (numeric routes are
 * event ids). Every slug an event ever had stays reserved for it forever, also after deletion.
 */
final class Slugs
{
    private const RESERVED = ['photo', 'photos', 'share', 'archive', 'settings', 'events', 'event', 'api', 'new', 'admin'];

    public static function normalize(string $value): string
    {
        $slug = strtolower(trim($value));
        $slug = (string) preg_replace('/[\s_.]+/', '-', $slug);
        $slug = (string) preg_replace('/[^a-z0-9-]/', '', $slug);
        $slug = (string) preg_replace('/-{2,}/', '-', $slug);

        return trim($slug, '-');
    }

    public static function isValid(string $slug): bool
    {
        return strlen($slug) <= 60
            && (bool) preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $slug)
            && !preg_match('/^\d+$/', $slug)
            && !in_array($slug, self::RESERVED, true);
    }

    /** Event date in the event time zone, e.g. 2026-12-22. */
    public static function defaultFor(int $start, string $timeZone): string
    {
        return (new \DateTimeImmutable('@' . $start))->setTimezone(new \DateTimeZone($timeZone))->format('Y-m-d');
    }

    /** @param array<string, true> $claimed */
    public static function unique(string $base, array $claimed): string
    {
        if (!isset($claimed[$base])) {
            return $base;
        }
        for ($n = 2; ; $n++) {
            if (!isset($claimed["{$base}-{$n}"])) {
                return "{$base}-{$n}";
            }
        }
    }
}
