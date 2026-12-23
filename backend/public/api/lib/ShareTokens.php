<?php

declare(strict_types=1);

namespace Photoz;

/**
 * Share tokens are bearer credentials in share URLs (/share/{token}, ?token=). Only their SHA-256
 * hash is stored (events.json "tokens", keyed by the first 16 hex digits of the hash).
 *
 * Photo booth QR tokens are random and generated offline by GallerySync, which registers the hash.
 * Gallery-issued tokens are derived as HMAC-SHA256(secret, kind|target|epoch): repeated "Share"
 * clicks give the same link without storing plaintext, and revoking bumps the epoch so the next
 * link is new. Both have 256 bits and are base64url encoded (43 characters).
 */
final class ShareTokens
{
    public static function isWellFormed(mixed $token): bool
    {
        return is_string($token) && (bool) preg_match('/^[A-Za-z0-9_-]{32,128}$/', $token);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function idForHash(string $hash): string
    {
        return substr($hash, 0, 16);
    }

    public static function derive(string $secret, string $kind, string $target, int $epoch): string
    {
        $mac = hash_hmac('sha256', "photoz-share|{$kind}|{$target}|{$epoch}", $secret, true);

        return rtrim(strtr(base64_encode($mac), '+/', '-_'), '=');
    }
}
