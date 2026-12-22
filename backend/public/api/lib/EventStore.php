<?php

declare(strict_types=1);

namespace Photoz;

/**
 * Event ("photo burst") definitions, persisted in dataDir/events.json:
 *   {"nextId": 3, "events": [{id, name, start, end, pin}], "deleted": {"<filename>": <deletedAt>}}
 *
 * Events are maintained lazily whenever photos are listed (no background jobs):
 *   - A photo taken after the newest event's end starts a new event: start = photo time,
 *     end = eventEndHour:00 the next morning (config time zone), random PIN, empty name.
 *   - When that happens, the previous newest event's end shrinks to its last photo.
 *   - A photo belongs to the event whose [start, end] contains it (latest start wins).
 * Running this over the existing photos the first time back-fills events for the archive.
 */
final class EventStore
{
    /** @var \Closure(): string */
    private \Closure $pinGenerator;

    /** @param (\Closure(): string)|null $pinGenerator */
    public function __construct(
        private readonly Config $config,
        private readonly JsonFile $file,
        ?\Closure $pinGenerator = null,
    ) {
        $this->pinGenerator = $pinGenerator ?? fn (): string => $this->randomPin();
    }

    public static function forConfig(Config $config): self
    {
        return new self($config, new JsonFile($config->dataDir . '/events.json'));
    }

    /** @param list<Photo> $photos */
    public function reconcile(array $photos): EventCatalog
    {
        return $this->file->update(fn (array $data): array => $this->reconcileData($data, $photos));
    }

    /** Read-only lookup used when serving images; does not create events. */
    public function eventForPhoto(Photo $photo): ?Event
    {
        $data = $this->file->read();
        if (isset($data['deleted'][$photo->filename])) {
            return null;
        }

        return $this->containing($this->events($data), $photo->modifiedAt);
    }

    public function isDeleted(string $filename): bool
    {
        return isset($this->file->read()['deleted'][$filename]);
    }

    public function find(int $id): ?Event
    {
        foreach ($this->events($this->file->read()) as $event) {
            if ($event->id === $id) {
                return $event;
            }
        }

        return null;
    }

    public function update(int $id, string $name, int $start, int $end, ?string $pin = null): ?Event
    {
        return $this->file->update(function (array $data) use ($id, $name, $start, $end, $pin): array {
            $updated = null;
            foreach ($data['events'] ?? [] as $i => $raw) {
                if ((int) $raw['id'] === $id) {
                    $updated = new Event($id, $name, $start, $end, $pin ?? (string) ($raw['pin'] ?? $this->randomPin()));
                    $data['events'][$i] = $updated->toArray();
                }
            }

            return [$data, $updated];
        });
    }

    /**
     * Deletes individual photos (e.g. one photo, or a collage with its originals) and remembers
     * their filenames so copies re-uploaded by sync stay hidden.
     *
     * @param list<Photo> $photos
     * @param callable(Photo): void $deleteFile
     */
    public function deletePhotos(array $photos, callable $deleteFile): int
    {
        return $this->file->update(function (array $data) use ($photos, $deleteFile): array {
            $now = time();
            foreach ($photos as $photo) {
                $data['deleted'][$photo->filename] = $now;
                $deleteFile($photo);
            }

            return [$data, count($photos)];
        });
    }

    /**
     * Deletes an event definition and all of its photos. Deleted filenames are remembered so
     * copies re-uploaded by Photobooth-App's sync stay hidden.
     *
     * @param list<Photo> $photos all current photos (to determine the event's members)
     * @param callable(Photo): void $deleteFile
     * @return int|null number of photos removed, or null if the event does not exist
     */
    public function delete(int $id, array $photos, callable $deleteFile): ?int
    {
        return $this->file->update(function (array $data) use ($id, $photos, $deleteFile): array {
            [$data, $catalog] = $this->reconcileData($data, $photos);
            if ($catalog->event($id) === null) {
                return [$data, null];
            }
            $members = $catalog->photos($id);
            $now = time();
            foreach ($members as $photo) {
                $data['deleted'][$photo->filename] = $now;
                $deleteFile($photo);
            }
            $data['events'] = array_values(array_filter(
                $data['events'],
                static fn (array $raw): bool => (int) $raw['id'] !== $id,
            ));

            return [$data, count($members)];
        });
    }

    /** Next eventEndHour:00 on the day after $time, in the configured time zone. */
    public function defaultEnd(int $time): int
    {
        $zone = new \DateTimeZone($this->config->timeZone);

        return (new \DateTimeImmutable('@' . $time))
            ->setTimezone($zone)
            ->modify('+1 day')
            ->setTime($this->config->eventEndHour, 0)
            ->getTimestamp();
    }

    /**
     * @param array<mixed> $data
     * @param list<Photo> $photos
     * @return array{0: array<mixed>, 1: EventCatalog}
     */
    private function reconcileData(array $data, array $photos): array
    {
        $events = $this->events($data);
        $deleted = (array) ($data['deleted'] ?? []);
        $nextId = (int) ($data['nextId'] ?? 1);
        foreach ($events as $event) {
            $nextId = max($nextId, $event->id + 1);
        }

        usort($photos, static fn (Photo $a, Photo $b): int => [$a->modifiedAt, $a->filename] <=> [$b->modifiedAt, $b->filename]);

        $assigned = [];
        $unassigned = [];
        foreach ($photos as $photo) {
            if (isset($deleted[$photo->filename])) {
                continue;
            }
            $time = $photo->modifiedAt;
            $event = $this->containing($events, $time);
            if ($event !== null) {
                $assigned[$event->id][] = $photo;
                continue;
            }

            $latest = $events === [] ? null : $events[array_key_last($events)];
            if ($latest !== null && $time <= $latest->end) {
                $unassigned[] = $photo;
                continue;
            }

            if ($latest !== null) {
                // The previous burst is over: shrink it to its last photo.
                $lastPhoto = isset($assigned[$latest->id]) ? end($assigned[$latest->id]) : false;
                $events[array_key_last($events)] = $latest->withEnd($lastPhoto ? $lastPhoto->modifiedAt : $latest->start);
            }
            $event = new Event($nextId++, '', $time, $this->defaultEnd($time), ($this->pinGenerator)());
            $events[] = $event;
            $assigned[$event->id][] = $photo;
        }

        $data['nextId'] = $nextId;
        $data['events'] = array_map(static fn (Event $e): array => $e->toArray(), $events);
        $data['deleted'] = $deleted;
        // Normalise so an unchanged file compares equal and is not rewritten.
        $data = json_decode((string) json_encode($data), true);

        $newestFirst = static fn (Photo $a, Photo $b): int => [$b->modifiedAt, $b->filename] <=> [$a->modifiedAt, $a->filename];
        foreach ($assigned as &$list) {
            usort($list, $newestFirst);
        }
        unset($list);
        usort($unassigned, $newestFirst);
        $sorted = array_reverse($events);

        return [$data, new EventCatalog($sorted, $assigned, $unassigned)];
    }

    /**
     * @param array<mixed> $data
     * @return list<Event> oldest start first
     */
    private function events(array $data): array
    {
        $events = array_map(static fn (array $raw): Event => Event::fromArray($raw), (array) ($data['events'] ?? []));
        usort($events, static fn (Event $a, Event $b): int => [$a->start, $a->id] <=> [$b->start, $b->id]);

        return $events;
    }

    /** @param list<Event> $events oldest first */
    private function containing(array $events, int $time): ?Event
    {
        $match = null;
        foreach ($events as $event) {
            if ($event->contains($time)) {
                $match = $event; // later starts win
            }
        }

        return $match;
    }

    private function randomPin(): string
    {
        $fixed = $this->config->newEventPin;
        if (preg_match('/^\d{4,12}$/', $fixed) && $fixed !== $this->config->adminPin) {
            return $fixed;
        }
        $digits = $this->config->eventPinDigits;
        do {
            $pin = str_pad((string) random_int(0, 10 ** $digits - 1), $digits, '0', STR_PAD_LEFT);
        } while ($pin === $this->config->adminPin);

        return $pin;
    }
}
