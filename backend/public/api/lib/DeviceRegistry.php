<?php

declare(strict_types=1);

namespace Photoz;

/**
 * Photo booths allowed to use the GallerySync API (dataDir/devices.json). Each device has its own
 * random API credential; only its SHA-256 hash is stored, so a credential is shown once when it is
 * created or rotated. Device credentials are unrelated to PINs, admin sessions and share tokens.
 */
final class DeviceRegistry
{
    public function __construct(private readonly JsonFile $file)
    {
    }

    public static function forConfig(Config $config): self
    {
        return new self(new JsonFile($config->dataDir . '/devices.json'));
    }

    /** @return list<array{id: string, name: string, enabled: bool, createdAt: int, rotatedAt: int}> */
    public function list(): array
    {
        $devices = array_map(static fn (array $d): array => [
            'id' => (string) $d['id'],
            'name' => (string) ($d['name'] ?? ''),
            'enabled' => (bool) ($d['enabled'] ?? false),
            'createdAt' => (int) ($d['createdAt'] ?? 0),
            'rotatedAt' => (int) ($d['rotatedAt'] ?? 0),
        ], array_values((array) ($this->file->read()['devices'] ?? [])));
        usort($devices, static fn (array $a, array $b): int => [$a['createdAt'], $a['id']] <=> [$b['createdAt'], $b['id']]);

        return $devices;
    }

    /**
     * @return array{0: array{id: string, name: string}, 1: string}|null [device, credential]; null if the id is taken
     */
    public function create(string $name, ?string $id, int $now): ?array
    {
        $id ??= self::uuid();
        $credential = self::newCredential();

        return $this->file->update(static function (array $data) use ($name, $id, $credential, $now): array {
            if (isset($data['devices'][$id])) {
                return [$data, null];
            }
            $data['devices'][$id] = [
                'id' => $id,
                'name' => $name,
                'credentialHash' => hash('sha256', $credential),
                'enabled' => true,
                'createdAt' => $now,
                'rotatedAt' => $now,
            ];

            return [$data, [['id' => $id, 'name' => $name], $credential]];
        });
    }

    /** Issues a new credential; the old one stops working immediately. */
    public function rotate(string $id, int $now): ?string
    {
        $credential = self::newCredential();

        return $this->file->update(static function (array $data) use ($id, $credential, $now): array {
            if (!isset($data['devices'][$id])) {
                return [$data, null];
            }
            $data['devices'][$id]['credentialHash'] = hash('sha256', $credential);
            $data['devices'][$id]['rotatedAt'] = $now;

            return [$data, $credential];
        });
    }

    public function setEnabled(string $id, bool $enabled): bool
    {
        return $this->file->update(static function (array $data) use ($id, $enabled): array {
            if (!isset($data['devices'][$id])) {
                return [$data, false];
            }
            $data['devices'][$id]['enabled'] = $enabled;

            return [$data, true];
        });
    }

    public function delete(string $id): bool
    {
        return $this->file->update(static function (array $data) use ($id): array {
            if (!isset($data['devices'][$id])) {
                return [$data, false];
            }
            unset($data['devices'][$id]);

            return [$data, true];
        });
    }

    /** The enabled device owning this credential, or null. */
    public function authenticate(?string $credential): ?string
    {
        if ($credential === null || strlen($credential) < 20 || strlen($credential) > 200) {
            return null;
        }
        $hash = hash('sha256', $credential);
        $match = null;
        foreach ((array) ($this->file->read()['devices'] ?? []) as $device) {
            if (hash_equals((string) ($device['credentialHash'] ?? ''), $hash) && ($device['enabled'] ?? false) === true) {
                $match = (string) $device['id'];
            }
        }

        return $match;
    }

    private static function newCredential(): string
    {
        return 'pzd_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
