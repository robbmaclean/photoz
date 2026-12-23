<?php

declare(strict_types=1);

namespace Photoz;

/**
 * A media item uploaded by GallerySync (stored in events.json under "media", keyed by identifier).
 *
 * The event assignment is persisted when the first file arrives and shared by every member of the
 * capture job, so retries, later revisions and late components never move to another event.
 * Descriptive metadata (type, visibility, order) follows the highest processed revision received.
 */
final readonly class MediaRecord
{
    /**
     * @param list<MediaFile> $originals camera originals, deduplicated by content hash
     * @param array<int, MediaFile> $revisions processed revisions keyed by revision number
     * @param list<string> $tokenIds share tokens registered by the device for this item
     */
    public function __construct(
        public string $id,
        public string $device,
        public string $job,
        public string $type,
        public bool $visible,
        public int $capturedAt,
        public bool $captureTrusted,
        public int $receivedAt,
        public int $eventId,
        public ?int $order,
        public array $originals = [],
        public array $revisions = [],
        public array $tokenIds = [],
        public int $metadataRevision = -1,
    ) {
    }

    public function latest(): ?MediaFile
    {
        if ($this->revisions === []) {
            return null;
        }

        return $this->revisions[max(array_keys($this->revisions))];
    }

    public function file(string $sha256): ?MediaFile
    {
        foreach ([...array_values($this->revisions), ...$this->originals] as $file) {
            if ($file->sha256 === $sha256) {
                return $file;
            }
        }

        return null;
    }

    /** @return list<string> */
    public function hashes(): array
    {
        return array_values(array_unique(array_map(
            static fn (MediaFile $file): string => $file->sha256,
            [...array_values($this->revisions), ...$this->originals],
        )));
    }

    /** @param array<string, mixed> $changes */
    public function with(array $changes): self
    {
        return self::fromArray(array_replace($this->toArray(), $changes));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $revisions = [];
        foreach ($this->revisions as $number => $file) {
            $revisions[(string) $number] = $file->toArray();
        }

        return [
            'id' => $this->id,
            'device' => $this->device,
            'job' => $this->job,
            'type' => $this->type,
            'visible' => $this->visible,
            'capturedAt' => $this->capturedAt,
            'captureTrusted' => $this->captureTrusted,
            'receivedAt' => $this->receivedAt,
            'eventId' => $this->eventId,
            'order' => $this->order,
            'originals' => array_map(static fn (MediaFile $f): array => $f->toArray(), $this->originals),
            'revisions' => (object) $revisions,
            'tokenIds' => $this->tokenIds,
            'metadataRevision' => $this->metadataRevision,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $revisions = [];
        foreach ((array) ($data['revisions'] ?? []) as $number => $file) {
            $revisions[(int) $number] = $file instanceof MediaFile ? $file : MediaFile::fromArray((array) $file);
        }
        ksort($revisions);

        return new self(
            (string) $data['id'],
            (string) $data['device'],
            (string) $data['job'],
            (string) ($data['type'] ?? 'image'),
            (bool) ($data['visible'] ?? true),
            (int) $data['capturedAt'],
            (bool) ($data['captureTrusted'] ?? false),
            (int) ($data['receivedAt'] ?? 0),
            (int) $data['eventId'],
            isset($data['order']) ? (int) $data['order'] : null,
            array_values(array_map(
                static fn ($f): MediaFile => $f instanceof MediaFile ? $f : MediaFile::fromArray((array) $f),
                (array) ($data['originals'] ?? []),
            )),
            $revisions,
            array_values(array_map('strval', (array) ($data['tokenIds'] ?? []))),
            (int) ($data['metadataRevision'] ?? -1),
        );
    }
}
