<?php

declare(strict_types=1);

namespace Photoz;

/**
 * Sign-ins stored in a signed, HttpOnly cookie (HMAC-SHA256 with a random key kept in dataDir).
 * The server keeps no session table; tampering invalidates the cookie. Share tokens themselves are
 * never stored in the cookie (only the internal token id), and the cookie is not a session id, so
 * there is nothing to fixate.
 *
 * Payload: {"a": <admin expiry>, "e": {"<eventId>": [<expiry>, <generation>]}, "t": {"<tokenId>": [<expiry>, <generation>]}}
 *   e = event PIN sign-ins, t = share links opened (provenance). <generation> is the event's
 *   authGeneration at sign-in: changing an event's PIN increments it, which ends these grants.
 * Version 1 cookies ({"e": {"<eventId>": <expiry>}}) are read as generation 0.
 */
final readonly class Session
{
    public const COOKIE = 'photoz_session';
    /** Keeps the cookie well below browser size limits. */
    private const MAX_TOKENS = 40;

    /**
     * @param array<int, array{0: int, 1: int}> $events eventId => [expiry, generation]
     * @param array<string, array{0: int, 1: int}> $tokens token id => [expiry, generation]
     */
    public function __construct(public int $adminUntil = 0, public array $events = [], public array $tokens = [])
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
        foreach ((array) ($data['e'] ?? []) as $id => $grant) {
            [$until, $generation] = is_array($grant) ? [(int) ($grant[0] ?? 0), (int) ($grant[1] ?? 0)] : [(int) $grant, 0];
            if ($until > $now) {
                $events[(int) $id] = [$until, $generation];
            }
        }
        $tokens = [];
        foreach ((array) ($data['t'] ?? []) as $id => $grant) {
            if (is_array($grant) && (int) ($grant[0] ?? 0) > $now && preg_match('/^[0-9a-f]{16}$/', (string) $id)) {
                $tokens[(string) $id] = [(int) $grant[0], (int) ($grant[1] ?? 0)];
            }
        }
        $admin = (int) ($data['a'] ?? 0);

        return new self($admin > $now ? $admin : 0, $events, $tokens);
    }

    public function toCookie(string $key): string
    {
        $payload = self::base64UrlEncode((string) json_encode([
            'a' => $this->adminUntil,
            'e' => (object) $this->events,
            't' => (object) $this->tokens,
        ]));

        return $payload . '.' . self::sign($payload, $key);
    }

    public function isAdmin(int $now): bool
    {
        return $this->adminUntil > $now;
    }

    /** A PIN sign-in for the event that is still valid for the given auth generation. */
    public function hasPinGrant(int $eventId, int $generation, int $now): bool
    {
        $grant = $this->events[$eventId] ?? null;

        return $grant !== null && $grant[0] > $now && $grant[1] === $generation;
    }

    public function withAdmin(int $until): self
    {
        return new self(max($this->adminUntil, $until), $this->events, $this->tokens);
    }

    public function withEvent(int $eventId, int $until, int $generation): self
    {
        $events = $this->events;
        $events[$eventId] = [$until, $generation];

        return new self($this->adminUntil, $events, $this->tokens);
    }

    public function withToken(string $tokenId, int $until, int $generation): self
    {
        $tokens = $this->tokens;
        unset($tokens[$tokenId]);
        $tokens[$tokenId] = [$until, $generation];
        if (count($tokens) > self::MAX_TOKENS) {
            $tokens = array_slice($tokens, -self::MAX_TOKENS, preserve_keys: true);
        }

        return new self($this->adminUntil, $this->events, $tokens);
    }

    public function withoutAdmin(): self
    {
        return new self(0, $this->events, $this->tokens);
    }

    /** @param list<string> $tokenIds share grants of the event to forget as well */
    public function withoutEvent(int $eventId, array $tokenIds = []): self
    {
        $events = $this->events;
        unset($events[$eventId]);
        $tokens = array_diff_key($this->tokens, array_flip($tokenIds));

        return new self($this->adminUntil, $events, $tokens);
    }

    public function expiresAt(): int
    {
        return max([
            $this->adminUntil,
            ...array_map(static fn (array $g): int => $g[0], array_values($this->events)),
            ...array_map(static fn (array $g): int => $g[0], array_values($this->tokens)),
        ]);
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
