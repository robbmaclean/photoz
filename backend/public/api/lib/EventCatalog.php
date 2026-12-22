<?php

declare(strict_types=1);

namespace Photoz;

/** Result of grouping the current photos into events. */
final readonly class EventCatalog
{
    /**
     * @param list<Event> $events newest first
     * @param array<int, list<Photo>> $photosByEvent newest photo first
     * @param list<Photo> $unassigned photos not covered by any event (only after manual edits)
     */
    public function __construct(
        public array $events,
        public array $photosByEvent,
        public array $unassigned,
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

    /** @return list<Photo> */
    public function photos(int $eventId): array
    {
        return $this->photosByEvent[$eventId] ?? [];
    }

    public function activeEvent(): ?Event
    {
        return $this->events[0] ?? null;
    }

    public function eventIdForPhoto(string $filename): ?int
    {
        foreach ($this->photosByEvent as $eventId => $photos) {
            foreach ($photos as $photo) {
                if ($photo->filename === $filename) {
                    return $eventId;
                }
            }
        }

        return null;
    }
}
