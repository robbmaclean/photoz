<?php

declare(strict_types=1);

namespace Photoz;

/**
 * PIN unlocks stored in a signed, HttpOnly cookie (HMAC-SHA256 with a random key kept in
 * dataDir). The server stays stateless per request; tampering invalidates the cookie.
 *
 * Payload: {"a": <admin expiry>, "e": {"<eventId>": <expiry>}}
 */
final readonly class Session
{
    public const COOKIE = 'photoz_session';

    /** @param array<int, int> $events eventId => expiry timestamp */
    public function __construct(public int $adminUntil = 0, public array $events = [])
    {
    }

    public static function fromCookie(?string $cookie, string $key, int $now): self
    {
        if ($cookie === null || !str_contains($cookie, '.')) {
            return new self();
        }
        [$payload, $signature] = explode('.', $cookie, 2);
        if (!hash_equals(self::sign($payload, $key), $signature)) {
            return new self();
        }
        $data = json_decode((string) self::base64UrlDecode($payload), true);
        if (!is_array($data)) {
            return new self();
        }
        $events = [];
        foreach ((array) ($data['e'] ?? []) as $id => $until) {
            if ((int) $until > $now) {
                $events[(int) $id] = (int) $until;
            }
        }
        $admin = (int) ($data['a'] ?? 0);

        return new self($admin > $now ? $admin : 0, $events);
    }

    public function toCookie(string $key): string
    {
        $payload = self::base64UrlEncode((string) json_encode(['a' => $this->adminUntil, 'e' => (object) $this->events]));

        return $payload . '.' . self::sign($payload, $key);
    }

    public function isAdmin(int $now): bool
    {
        return $this->adminUntil > $now;
    }

    public function canView(int $eventId, int $now): bool
    {
        return $this->isAdmin($now) || ($this->events[$eventId] ?? 0) > $now;
    }

    public function withAdmin(int $until): self
    {
        return new self(max($this->adminUntil, $until), $this->events);
    }

    public function withEvent(int $eventId, int $until): self
    {
        $events = $this->events;
        $events[$eventId] = max($events[$eventId] ?? 0, $until);

        return new self($this->adminUntil, $events);
    }

    public function withoutAdmin(): self
    {
        return new self(0, $this->events);
    }

    public function withoutEvent(int $eventId): self
    {
        $events = $this->events;
        unset($events[$eventId]);

        return new self($this->adminUntil, $events);
    }

    public function expiresAt(): int
    {
        return max([$this->adminUntil, ...array_values($this->events)]);
    }

    /** @return list<int> */
    public function unlockedEventIds(int $now): array
    {
        return array_keys(array_filter($this->events, static fn (int $until): bool => $until > $now));
    }

    /** Loads the signing key from dataDir, creating it on first use. */
    public static function key(Config $config): string
    {
        return self::keyData($config)['key'];
    }

    /** When this installation first created its data (used for the default-PIN grace period). */
    public static function installedAt(Config $config): int
    {
        return self::keyData($config)['createdAt'];
    }

    /** @return array{key: string, createdAt: int} */
    private static function keyData(Config $config): array
    {
        return (new JsonFile($config->dataDir . '/session-key.json'))->update(static function (array $data): array {
            if (!is_string($data['key'] ?? null) || strlen($data['key']) < 64) {
                $data['key'] = bin2hex(random_bytes(32));
            }
            if (!is_int($data['createdAt'] ?? null)) {
                $data['createdAt'] = time();
            }

            return [$data, ['key' => $data['key'], 'createdAt' => $data['createdAt']]];
        });
    }

    private static function sign(string $payload, string $key): string
    {
        return self::base64UrlEncode(hash_hmac('sha256', $payload, $key, true));
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): string|false
    {
        return base64_decode(strtr($data, '-_', '+/'), true);
    }
}
