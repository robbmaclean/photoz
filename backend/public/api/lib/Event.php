<?php

declare(strict_types=1);

namespace Photoz;

/**
 * One photo burst. Times are Unix timestamps. The PIN is only sent to admins and (when event
 * sharing is enabled) to guests with event-wide access.
 *
 *   slug / slugs           current URL slug and every slug the event ever had (aliases are permanent)
 *   sharing                event sharing policy (share links grant event-wide access when true)
 *   authGeneration         incremented when the PIN changes: guest sessions from older generations are ignored
 *   eventTokenEpoch        incremented when the event's share links are revoked (new links get new tokens)
 *   photoTokensRevokedAt   last time all photo share links of the event were revoked (0 = never)
 */
final readonly class Event
{
    /** @param list<string> $slugs */
    public function __construct(
        public int $id,
        public string $name,
        public int $start,
        public int $end,
        public string $pin,
        public string $slug = '',
        public array $slugs = [],
        public bool $sharing = true,
        public int $authGeneration = 0,
        public int $eventTokenEpoch = 0,
        public int $photoTokensRevokedAt = 0,
    ) {
    }

    public function contains(int $time): bool
    {
        return $time >= $this->start && $time <= $this->end;
    }

    public function withEnd(int $end): self
    {
        return $this->with(['end' => $end]);
    }

    /** @param array<string, mixed> $changes */
    public function with(array $changes): self
    {
        return self::fromArray(array_replace($this->toArray(), $changes));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'start' => $this->start,
            'end' => $this->end,
            'pin' => $this->pin,
            'slug' => $this->slug,
            'slugs' => $this->slugs,
            'sharing' => $this->sharing,
            'authGeneration' => $this->authGeneration,
            'eventTokenEpoch' => $this->eventTokenEpoch,
            'photoTokensRevokedAt' => $this->photoTokensRevokedAt,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $slug = (string) ($data['slug'] ?? '');
        $slugs = array_values(array_unique(array_map('strval', (array) ($data['slugs'] ?? []))));
        if ($slug !== '' && !in_array($slug, $slugs, true)) {
            $slugs[] = $slug;
        }

        return new self(
            (int) $data['id'],
            (string) ($data['name'] ?? ''),
            (int) $data['start'],
            (int) $data['end'],
            (string) ($data['pin'] ?? ''),
            $slug,
            $slugs,
            (bool) ($data['sharing'] ?? true),
            (int) ($data['authGeneration'] ?? 0),
            (int) ($data['eventTokenEpoch'] ?? 0),
            (int) ($data['photoTokensRevokedAt'] ?? 0),
        );
    }

    /** Name shown in the UI: the admin's name, or "<Season> <year>" of the start (event time zone). */
    public function displayName(string $timeZone): string
    {
        $name = trim($this->name);
        if ($name !== '') {
            return $name;
        }
        $date = (new \DateTimeImmutable('@' . $this->start))->setTimezone(new \DateTimeZone($timeZone));
        $md = (int) $date->format('n') * 100 + (int) $date->format('j');
        $season = match (true) {
            $md >= 1221 || $md < 320 => 'Winter',
            $md < 621 => 'Spring',
            $md < 923 => 'Summer',
            default => 'Fall',
        };

        return $season . ' ' . $date->format('Y');
    }
}
