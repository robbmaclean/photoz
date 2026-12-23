<?php

declare(strict_types=1);

namespace Photoz;

/**
 * A small JSON document on disk with read-modify-write under an exclusive lock,
 * so concurrent requests on shared hosting never lose updates. Lives in the
 * application data directory (never inside photobooth/).
 */
final class JsonFile
{
    public function __construct(private readonly string $path)
    {
    }

    /**
     * Runs $mutate with the current data (empty array if missing) and saves the result
     * when it differs. Returns whatever $mutate returns as its second tuple element.
     *
     * @template T
     * @param callable(array<mixed>): array{0: array<mixed>, 1: T} $mutate
     * @return T
     */
    public function update(callable $mutate): mixed
    {
        $dir = dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Data directory is not writable.');
        }
        $lock = fopen($this->path . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Could not lock data file.');
        }
        try {
            $data = $this->readUnlocked();
            [$updated, $result] = $mutate($data);
            if ($updated !== $data) {
                $this->writeUnlocked($updated);
            }

            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Like update(), but first evaluates $mutate on an unlocked read and only takes the lock (and
     * re-runs $mutate) when it would change the data. $mutate must not have side effects.
     *
     * @template T
     * @param callable(array<mixed>): array{0: array<mixed>, 1: T} $mutate
     * @return T
     */
    public function updateIfChanged(callable $mutate): mixed
    {
        $data = $this->readUnlocked();
        [$updated, $result] = $mutate($data);
        if ($updated === $data) {
            return $result;
        }

        // Reuse the computed result when nobody changed the file in between (avoids re-running $mutate).
        return $this->update(static fn (array $current): array => $current === $data ? [$updated, $result] : $mutate($current));
    }

    /** @return array<mixed> */
    public function read(): array
    {
        return $this->readUnlocked();
    }

    /** @return array<mixed> */
    private function readUnlocked(): array
    {
        $json = @file_get_contents($this->path);
        if ($json === false || $json === '') {
            return [];
        }
        $data = json_decode($json, true);

        return is_array($data) ? $data : [];
    }

    /** @param array<mixed> $data */
    private function writeUnlocked(array $data): void
    {
        $temp = $this->path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (@file_put_contents($temp, $json) === false || !@rename($temp, $this->path)) {
            @unlink($temp);
            throw new \RuntimeException('Could not write data file.');
        }
        @chmod($this->path, 0640);
    }
}
