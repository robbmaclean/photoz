<?php

declare(strict_types=1);

namespace Photoz;

/**
 * Small JSON cache of image inspection results, stored outside the
 * Photobooth-App synchronised directory. It only avoids re-reading files on
 * every poll; deleting it is always safe.
 *
 * Entries are keyed by filename and invalidated by a fingerprint of the
 * file's size, modification time, change time and inode.
 */
final class MetadataCache
{
    private const FILE_NAME = 'metadata-v1.json';

    /** @var array<string, array{fingerprint: string, valid: bool, width?: int, height?: int, contentType?: string}> */
    private array $entries = [];
    private bool $dirty = false;

    public function __construct(private readonly ?string $cacheDir)
    {
        if ($cacheDir === null) {
            return;
        }
        $json = @file_get_contents($cacheDir . '/' . self::FILE_NAME);
        $data = $json === false ? null : json_decode($json, true);
        if (is_array($data)) {
            $this->entries = $data;
        }
    }

    /**
     * @return array{fingerprint: string, valid: bool, width?: int, height?: int, contentType?: string}|null
     */
    public function get(string $filename, string $fingerprint): ?array
    {
        $entry = $this->entries[$filename] ?? null;

        return is_array($entry) && ($entry['fingerprint'] ?? null) === $fingerprint ? $entry : null;
    }

    /**
     * @param array{width: int, height: int, contentType: string}|null $info
     */
    public function put(string $filename, string $fingerprint, ?array $info): void
    {
        $this->entries[$filename] = $info === null
            ? ['fingerprint' => $fingerprint, 'valid' => false]
            : ['fingerprint' => $fingerprint, 'valid' => true] + $info;
        $this->dirty = true;
    }

    /** Cached content hash for the file version identified by $fingerprint. */
    public function hash(string $filename, string $fingerprint): ?string
    {
        $entry = $this->get($filename, $fingerprint);

        return is_string($entry['sha256'] ?? null) ? $entry['sha256'] : null;
    }

    public function putHash(string $filename, string $fingerprint, string $hash): void
    {
        if ($this->get($filename, $fingerprint) !== null) {
            $this->entries[$filename]['sha256'] = $hash;
            $this->dirty = true;
        }
    }

    /** @param list<string> $existingFilenames */
    public function retainOnly(array $existingFilenames): void
    {
        $keep = array_flip($existingFilenames);
        foreach (array_keys($this->entries) as $filename) {
            if (!isset($keep[$filename])) {
                unset($this->entries[$filename]);
                $this->dirty = true;
            }
        }
    }

    public function save(): void
    {
        if (!$this->dirty || $this->cacheDir === null) {
            return;
        }
        if (!is_dir($this->cacheDir) && !@mkdir($this->cacheDir, 0750, true) && !is_dir($this->cacheDir)) {
            return;
        }
        // Write-then-rename so concurrent readers never see a partial file.
        $target = $this->cacheDir . '/' . self::FILE_NAME;
        $temp = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temp, json_encode($this->entries, JSON_UNESCAPED_SLASHES)) !== false) {
            if (!@rename($temp, $target)) {
                @unlink($temp);
            }
        }
        $this->dirty = false;
    }
}
