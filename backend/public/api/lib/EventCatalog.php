<?php

declare(strict_types=1);

namespace Photoz;

/**
 * Result of reconciling the gallery state: events with their photos (legacy rclone files and
 * GallerySync media), relationships, share tokens and media records.
 *
 * Photo keys ("ids") are the filename for legacy photos and the media UUID for GallerySync media.
 */
final readonly class EventCatalog
{
    /**
     * @param list<Event> $events newest first
     * @param array<int, list<Photo>> $photosByEvent newest photo first (gallery items and collage components)
     * @param list<Photo> $unassigned legacy photos not covered by any event (only after manual edits)
     * @param array<string, MediaRecord> $media all GallerySync media records
     * @param array<string, array<string, mixed>> $tokens share token records by token id
     * @param array<string, string> $legacyAliases legacy filename => media id that superseded it (same content)
     */
    public function __construct(
        public array $events,
        public array $photosByEvent,
        public array $unassigned,
        public array $media = [],
        public array $tokens = [],
        public int $collageWindowSeconds = 30,
        public array $legacyAliases = [],
    ) {
    }

    public function event(int $id): ?Event
    {
        foreach ($this->events as $event) {
            if ($event->id === $id) {
                return $event;
            }
        }

        return null;
    }

    /** Finds an event by numeric id, current slug or any historical alias. */
    public function eventByRef(string $ref): ?Event
    {
        $ref = strtolower(trim($ref));
        if (preg_match('/^[1-9]\d{0,8}$/', $ref)) {
            return $this->event((int) $ref);
        }
        foreach ($this->events as $event) {
            if (in_array($ref, $event->slugs, true)) {
                return $event;
            }
        }

        return null;
    }

    /** @return list<Photo> */
    public function photos(int $eventId): array
    {
        return $this->photosByEvent[$eventId] ?? [];
    }

    /**
     * The event shown by default: the newest event, skipping events that have ended without any
     * gallery photos (e.g. all photos were deleted). Those stay stored as definitions but are hidden.
     */
    public function activeEvent(?int $now = null): ?Event
    {
        foreach ($this->events as $event) {
            if (!$this->isHidden($event, $now ?? time())) {
                return $event;
            }
        }

        return null;
    }

    /** An event that has ended and has no gallery photos is kept but not listed anywhere. */
    public function isHidden(Event $event, int $now): bool
    {
        return $event->end < $now && $this->galleryCount($event->id) === 0;
    }

    public function eventIdForPhoto(string $key): ?int
    {
        foreach ($this->photosByEvent as $eventId => $photos) {
            foreach ($photos as $photo) {
                if ($photo->id === $key) {
                    return $eventId;
                }
            }
        }

        return null;
    }

    /** Event of a photo key, including GallerySync media that is not (yet) shown in the gallery. */
    public function eventIdForKey(string $key): ?int
    {
        if (isset($this->media[$key])) {
            return $this->event($this->media[$key]->eventId) === null ? null : $this->media[$key]->eventId;
        }

        return $this->eventIdForPhoto($key);
    }

    public function photo(string $key): ?Photo
    {
        foreach ($this->photosByEvent as $photos) {
            foreach ($photos as $photo) {
                if ($photo->id === $key) {
                    return $photo;
                }
            }
        }

        return null;
    }

    /**
     * Collage relationships of an event's photos: GallerySync capture jobs for synced media, the
     * size/time heuristic (CollageGrouper) for legacy photos only.
     *
     * @return array{originals: array<string, list<string>>, collageOf: array<string, string>}
     */
    public function relations(int $eventId): array
    {
        $photos = $this->photos($eventId);
        $legacy = array_values(array_filter($photos, static fn (Photo $p): bool => $p->media === null));
        $originals = CollageGrouper::group($legacy, $this->collageWindowSeconds);

        $jobs = [];
        foreach ($photos as $photo) {
            if ($photo->media !== null) {
                $jobs[$photo->media->job][] = $photo;
            }
        }
        foreach ($jobs as $members) {
            $visible = array_values(array_filter($members, static fn (Photo $p): bool => $p->media?->visible === true));
            $hidden = array_values(array_filter($members, static fn (Photo $p): bool => $p->media?->visible !== true));
            if ($visible === [] || $hidden === []) {
                continue;
            }
            $main = $visible[0];
            foreach ($visible as $candidate) {
                if (in_array($candidate->media?->type, ['collage', 'animation', 'multicamera'], true)) {
                    $main = $candidate;
                    break;
                }
            }
            usort($hidden, static fn (Photo $a, Photo $b): int => [$a->media?->order ?? PHP_INT_MAX, $a->modifiedAt, $a->id] <=> [$b->media?->order ?? PHP_INT_MAX, $b->modifiedAt, $b->id]);
            $originals[$main->id] = array_map(static fn (Photo $p): string => $p->id, $hidden);
        }

        $collageOf = [];
        foreach ($originals as $collage => $list) {
            foreach ($list as $original) {
                $collageOf[$original] = $collage;
            }
        }

        return ['originals' => $originals, 'collageOf' => $collageOf];
    }

    /** Gallery items of an event: collages count once, their originals are hidden behind them. */
    public function galleryCount(int $eventId): int
    {
        return count($this->photos($eventId)) - count($this->relations($eventId)['collageOf']);
    }

    /**
     * A photo together with the photos shown with it (its collage, the collage's originals). A photo share
     * link grants access to exactly this set. For GallerySync media the whole capture job is included.
     *
     * @return list<string>
     */
    public function relatedKeys(string $key): array
    {
        $eventId = $this->eventIdForKey($key);
        if ($eventId === null) {
            return [$key];
        }
        $keys = [$key];
        if (isset($this->media[$key])) {
            foreach ($this->media as $record) {
                if ($record->job === $this->media[$key]->job && $record->eventId === $eventId) {
                    $keys[] = $record->id;
                }
            }
        }
        $relations = $this->relations($eventId);
        $collage = $relations['collageOf'][$key] ?? $key;
        $keys[] = $collage;
        foreach ($relations['originals'][$collage] ?? [] as $original) {
            $keys[] = $original;
        }

        return array_values(array_unique($keys));
    }

    /** @return array<string, mixed>|null */
    public function token(string $id): ?array
    {
        return $this->tokens[$id] ?? null;
    }

    /** Event a share token refers to (photo tokens follow their photo), or null when gone. */
    public function tokenEventId(array $token): ?int
    {
        if (($token['type'] ?? '') === 'event') {
            $id = (int) ($token['eventId'] ?? 0);

            return $this->event($id) === null ? null : $id;
        }

        return $this->eventIdForKey((string) ($token['media'] ?? ''));
    }
}
