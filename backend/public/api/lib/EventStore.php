<?php

declare(strict_types=1);

namespace Photoz;

/**
 * The gallery state, persisted in dataDir/events.json and always changed under one file lock so
 * uploads, deletions, revocations and event changes are atomic:
 *
 *   nextId, events[]            event definitions (see Event); ids are never reused
 *   deleted{filename: t}        legacy (rclone) files deleted in the gallery stay hidden
 *   deletedHashes{sha256: t}    content of deleted photos never comes back (legacy copies or re-uploads)
 *   retiredSlugs[]              slugs of deleted events (slugs are never reused)
 *   media{uuid: MediaRecord}    GallerySync uploads
 *   tombstones{media, jobs}     intentional deletions: uploads of these identifiers get 410
 *   deletions[], nextDeletionSeq, deletionOps{}   deletion log for GET /api/v1/deletions (cursor = seq)
 *   tokens{id: record}          share tokens (hash, type, media|eventId, source, revokedAt)
 *   tokenEpochs{key: n}, tokenRevokedAt{key: t}   per-photo share link generations/revocations
 *
 * Legacy photos are assigned lazily whenever photos are listed (no background jobs):
 *   - A photo taken after the newest event's end starts a new event: start = photo time,
 *     end = eventEndHour:00 the next morning (config time zone), random PIN, empty name, date slug.
 *   - When that happens, the previous newest event's end shrinks to its last photo.
 *   - A photo belongs to the event whose [start, end] contains it (latest start wins).
 * GallerySync media get their event when the first file arrives (persisted, shared by the job);
 * delayed uploads that fall between existing events get an event of their own.
 */
final class EventStore
{
    /** @var \Closure(): string */
    private \Closure $pinGenerator;
    private MediaArchive $archive;

    /** @param (\Closure(): string)|null $pinGenerator */
    public function __construct(
        private readonly Config $config,
        private readonly JsonFile $file,
        ?\Closure $pinGenerator = null,
        ?MediaArchive $archive = null,
    ) {
        $this->pinGenerator = $pinGenerator ?? fn (): string => $this->randomPin();
        $this->archive = $archive ?? MediaArchive::forConfig($config);
    }

    public static function forConfig(Config $config): self
    {
        return new self($config, new JsonFile($config->dataDir . '/events.json'));
    }

    public function archive(): MediaArchive
    {
        return $this->archive;
    }

    /**
     * @param list<Photo> $photos legacy photos from mediaDir
     * @param (\Closure(Photo): ?string)|null $contentHash SHA-256 of a legacy file (to hide duplicates of synced/deleted content)
     */
    public function reconcile(array $photos, ?\Closure $contentHash = null): EventCatalog
    {
        return $this->file->updateIfChanged(fn (array $data): array => $this->reconcileData($data, $photos, $contentHash));
    }

    /** Read-only lookup used when serving legacy images; does not create events. */
    public function eventForPhoto(Photo $photo, ?string $contentHash = null): ?Event
    {
        $data = $this->normalize($this->file->read());
        if (isset($data['deleted'][$photo->filename]) || ($contentHash !== null && isset($data['deletedHashes'][$contentHash]))) {
            return null;
        }

        return $this->containing($this->events($data), $photo->modifiedAt);
    }

    public function mediaRecord(string $id): ?MediaRecord
    {
        $raw = $this->file->read()['media'][$id] ?? null;

        return is_array($raw) ? MediaRecord::fromArray($raw) : null;
    }

    public function isDeleted(string $filename): bool
    {
        return isset($this->file->read()['deleted'][$filename]);
    }

    /** @return array<string, mixed>|null a share token record (read-only) */
    public function token(string $id): ?array
    {
        $record = $this->file->read()['tokens'][$id] ?? null;

        return is_array($record) ? $record : null;
    }

    public function find(int $id): ?Event
    {
        foreach ($this->events($this->normalize($this->file->read())) as $event) {
            if ($event->id === $id) {
                return $event;
            }
        }

        return null;
    }

    /**
     * Changes an event. $pin null = unchanged; a changed PIN signs out every guest of the event (auth
     * generation). $visibility/$sharing null = unchanged; a PIN-protected event must have a PIN.
     * $slug null = unchanged; a new slug is added to the permanent aliases.
     *
     * @throws \InvalidArgumentException when the slug is invalid or belongs to another event, or a PIN is missing
     */
    public function update(int $id, string $name, int $start, int $end, ?string $pin = null, ?string $slug = null, ?bool $sharing = null, ?string $visibility = null): ?Event
    {
        return $this->file->update(function (array $data) use ($id, $name, $start, $end, $pin, $slug, $sharing, $visibility): array {
            $data = $this->normalize($data);
            $index = $this->eventIndex($data, $id);
            if ($index === null) {
                return [$data, null];
            }
            $event = Event::fromArray($data['events'][$index]);
            $changes = ['name' => $name, 'start' => $start, 'end' => $end];
            if ($pin !== null && $pin !== $event->pin) {
                $changes['pin'] = $pin;
                $changes['authGeneration'] = $event->authGeneration + 1;
            }
            if ($sharing !== null) {
                $changes['sharing'] = $sharing;
            }
            if ($visibility !== null) {
                $changes['visibility'] = $visibility;
            }
            if (($visibility ?? $event->visibility) === Event::PIN && ($pin ?? $event->pin) === '') {
                throw new \InvalidArgumentException('A PIN-protected event needs a PIN (4 to 12 digits).');
            }
            if ($slug !== null && $slug !== $event->slug) {
                if (!Slugs::isValid($slug)) {
                    throw new \InvalidArgumentException('The URL name may use lower-case letters, digits and hyphens (not only digits), up to 60 characters.');
                }
                if (!in_array($slug, $event->slugs, true) && isset($this->claimedSlugs($data)[$slug])) {
                    throw new \InvalidArgumentException('That URL name is already used by another event.');
                }
                $changes['slug'] = $slug;
                $changes['slugs'] = array_values(array_unique([...$event->slugs, $slug]));
            }
            $updated = $event->with($changes);
            $data['events'][$index] = $updated->toArray();
            $data = $this->moveSyncedJobs($data, $updated);

            return [$this->roundTrip($data), $updated];
        });
    }

    /**
     * Ingests one verified GallerySync file. Checks tombstones, ownership and immutability, publishes
     * the staged file, assigns (or creates) the event and registers the photo share token — atomically.
     *
     * @param array{width: int, height: int, contentType: string} $info
     * @param list<Photo> $legacyPhotos
     * @return array{record: MediaRecord, event: Event, eventCreated: bool, duplicate: bool, token: string}
     * @throws IngestException
     */
    public function ingest(NormalizedMetadata $m, string $device, array $info, string $staged, array $legacyPhotos, ?\Closure $contentHash, int $now): array
    {
        return $this->file->update(function (array $data) use ($m, $device, $info, $staged, $legacyPhotos, $contentHash, $now): array {
            [$data, $catalog] = $this->reconcileData($data, $legacyPhotos, $contentHash);

            if (isset($data['tombstones']['media'][$m->identifier]) || isset($data['tombstones']['jobs'][$m->job]) || isset($data['deletedHashes'][$m->sha256])) {
                throw new IngestException(410, 'deleted', 'This item was intentionally deleted and will not be republished.');
            }
            $existing = isset($data['media'][$m->identifier]) ? MediaRecord::fromArray($data['media'][$m->identifier]) : null;
            if ($existing !== null && ($existing->device !== $device || $existing->job !== $m->job)) {
                throw new IngestException(409, 'identifier_conflict', 'This identifier belongs to another device or capture job.');
            }
            $jobEventId = null;
            foreach ($data['media'] as $raw) {
                if ($raw['job'] === $m->job) {
                    if ($raw['device'] !== $device) {
                        throw new IngestException(409, 'identifier_conflict', 'This capture job belongs to another device.');
                    }
                    $jobEventId ??= (int) $raw['eventId'];
                }
            }

            $duplicate = false;
            if ($m->role === MediaFile::PROCESSED && isset($existing?->revisions[$m->revision])) {
                if ($existing->revisions[$m->revision]->sha256 !== $m->sha256) {
                    throw new IngestException(409, 'revision_conflict', "Revision {$m->revision} was already archived with different content.");
                }
                $duplicate = true;
            } elseif ($m->role === MediaFile::ORIGINAL && $existing?->file($m->sha256)?->role === MediaFile::ORIGINAL) {
                $duplicate = true;
            }

            $eventCreated = false;
            $eventId = $existing?->eventId ?? $jobEventId;
            if ($eventId === null || $this->eventIndex($data, $eventId) === null) {
                $provisional = new MediaRecord($m->identifier, $device, $m->job, $m->type, $m->visible, $m->capturedAt, $m->captureTrusted, $now, 0, $m->order);
                [$data, $eventId, $eventCreated] = $this->assignEvent($data, $catalog, Photo::effectiveTime($provisional));
            }

            $record = $existing ?? new MediaRecord($m->identifier, $device, $m->job, $m->type, $m->visible, $m->capturedAt, $m->captureTrusted, $now, $eventId, $m->order);
            if (!$duplicate) {
                $this->archive->publish($staged, $m->sha256, $info['contentType']);
                $file = new MediaFile($m->sha256, $m->byteSize, $info['contentType'], $info['width'], $info['height'], $m->filename, $m->role, $m->role === MediaFile::PROCESSED ? $m->revision : null, $now);
                $changes = $m->role === MediaFile::PROCESSED
                    ? ['revisions' => array_replace($record->revisions, [$m->revision => $file])]
                    : ['originals' => [...$record->originals, $file]];
                $record = $record->with($changes);
            }
            // Descriptive metadata follows the newest revision (arrival order does not matter).
            if ($m->revision >= $record->metadataRevision) {
                $record = $record->with([
                    'type' => $m->type,
                    'visible' => $m->visible,
                    'order' => $m->order,
                    'capturedAt' => $m->capturedAt,
                    'captureTrusted' => $m->captureTrusted,
                    'metadataRevision' => $m->revision,
                ]);
            }

            [$data, $record, $tokenStatus] = $this->registerDeviceToken($data, $record, $m->tokenHash, $now);
            $data['media'][$record->id] = $record->toArray();
            $data = $this->roundTrip($data);
            $event = Event::fromArray($data['events'][$this->eventIndex($data, $eventId)]);

            return [$data, ['record' => $record, 'event' => $event, 'eventCreated' => $eventCreated, 'duplicate' => $duplicate, 'token' => $tokenStatus]];
        });
    }

    /**
     * Deletes legacy photos and GallerySync items in the gallery (admin). Collages delete their whole
     * capture job. Tombstones are stored before files are removed.
     *
     * @param list<Photo> $legacy
     * @param list<array{0: 'media'|'job', 1: string}> $synced
     * @param callable(Photo): void $deleteLegacyFile
     */
    public function deletePhotos(array $legacy, array $synced, callable $deleteLegacyFile, int $now): int
    {
        [$count, $files] = $this->file->update(function (array $data) use ($legacy, $synced, $deleteLegacyFile, $now): array {
            $data = $this->normalize($data);
            $count = 0;
            $files = [];
            foreach ($legacy as $photo) {
                $this->forgetLegacy($data, $photo, $deleteLegacyFile, $now);
                $count++;
            }
            foreach ($synced as [$scope, $target]) {
                [$removed, $orphans] = $this->deleteSyncedData($data, $this->targetIds($data, $scope, $target), $scope, $target, self::operationId(), 'gallery', null, $now);
                $count += $removed;
                $files += $orphans;
            }

            return [$this->roundTrip($data), [$count, $files]];
        });
        $this->removeFiles($files);

        return $count;
    }

    /**
     * Deletes an event definition with all of its photos (legacy files and GallerySync jobs).
     *
     * @param list<Photo> $photos all current legacy photos (to determine the event's members)
     * @param callable(Photo): void $deleteFile
     * @return int|null number of photos removed, or null if the event does not exist
     */
    public function delete(int $id, array $photos, callable $deleteFile, ?\Closure $contentHash = null): ?int
    {
        $now = time();
        [$count, $files] = $this->file->update(function (array $data) use ($id, $photos, $deleteFile, $contentHash, $now): array {
            [$data, $catalog] = $this->reconcileData($data, $photos, $contentHash);
            $event = $catalog->event($id);
            if ($event === null) {
                return [$data, [null, []]];
            }
            $count = 0;
            $files = [];
            foreach ($catalog->photos($id) as $photo) {
                if ($photo->media === null) {
                    $this->forgetLegacy($data, $photo, $deleteFile, $now);
                    $count++;
                }
            }
            $jobs = [];
            foreach ($data['media'] as $raw) {
                if ((int) $raw['eventId'] === $id) {
                    $jobs[$raw['job']] = true;
                }
            }
            foreach (array_keys($jobs) as $job) {
                [$removed, $orphans] = $this->deleteSyncedData($data, $this->targetIds($data, 'job', (string) $job), 'job', (string) $job, self::operationId(), 'gallery', null, $now);
                $count += $removed;
                $files += $orphans;
            }
            $data['retiredSlugs'] = array_values(array_unique([...$data['retiredSlugs'], ...$event->slugs]));
            $data['events'] = array_values(array_filter($data['events'], static fn (array $raw): bool => (int) $raw['id'] !== $id));

            return [$this->roundTrip($data), [$count, $files]];
        });
        $this->removeFiles($files);

        return $count;
    }

    /**
     * An intentional deletion requested by a photo booth (POST /api/v1/deletions). Idempotent per
     * operation id; the tombstone is stored even when the item never reached the gallery.
     *
     * @return array{operationId: string, scope: string, target: string, deletedMedia: int, seq: int, repeated: bool}
     * @throws IngestException
     */
    public function deviceDeletion(string $operationId, string $device, string $scope, string $target, int $now): array
    {
        [$result, $files] = $this->file->update(function (array $data) use ($operationId, $device, $scope, $target, $now): array {
            $data = $this->normalize($data);
            $previous = $data['deletionOps'][$operationId] ?? null;
            if (is_array($previous)) {
                if ($previous['device'] !== $device || $previous['scope'] !== $scope || $previous['target'] !== $target) {
                    throw new IngestException(409, 'operation_conflict', 'This operation id was already used for a different deletion.');
                }

                return [$data, [$this->deletionResult($operationId, $previous, true), []]];
            }
            $ids = $this->targetIds($data, $scope, $target);
            foreach ($ids as $id) {
                if ($data['media'][$id]['device'] !== $device) {
                    throw new IngestException(403, 'forbidden', 'This media belongs to another device.');
                }
            }
            $seq = (int) $data['nextDeletionSeq'];
            [$removed, $files] = $this->deleteSyncedData($data, $ids, $scope, $target, $operationId, 'device', $device, $now);
            $data['deletionOps'][$operationId] = ['device' => $device, 'scope' => $scope, 'target' => $target, 'seq' => $seq, 'deletedMedia' => $removed, 'at' => $now];

            return [$this->roundTrip($data), [$this->deletionResult($operationId, $data['deletionOps'][$operationId], false), $files]];
        });
        $this->removeFiles($files);

        return $result;
    }

    /**
     * Deletions affecting a device's media after a cursor position (sequence number).
     *
     * @return array{0: list<array<string, mixed>>, 1: int, 2: bool} [entries, next cursor, has more]
     */
    public function deletionsSince(string $device, int $after, int $limit): array
    {
        $entries = array_values(array_filter(
            (array) ($this->file->read()['deletions'] ?? []),
            static fn (array $e): bool => ($e['device'] ?? null) === $device && (int) $e['seq'] > $after,
        ));
        $page = array_slice($entries, 0, $limit);
        $next = $page === [] ? $after : (int) $page[array_key_last($page)]['seq'];

        return [$page, $next, count($entries) > count($page)];
    }

    /** @return array{at: int, scope: string}|null */
    public function tombstone(string $id): ?array
    {
        $data = $this->file->read();
        $entry = $data['tombstones']['media'][$id] ?? null;

        return is_array($entry) ? ['at' => (int) $entry['at'], 'scope' => (string) ($entry['scope'] ?? 'media'), 'device' => (string) ($entry['device'] ?? '')] : null;
    }

    /**
     * Returns the gallery-issued share token for a photo (type photo, target = photo key) or an event
     * (type event, target = event id), creating its record on first use.
     */
    public function issueToken(string $type, string $target, int $eventId, string $secret, int $now): string
    {
        return $this->file->update(function (array $data) use ($type, $target, $eventId, $secret, $now): array {
            $data = $this->normalize($data);
            $index = $this->eventIndex($data, $eventId);
            $epoch = $type === 'event' ? (int) ($data['events'][$index]['eventTokenEpoch'] ?? 0) : (int) ($data['tokenEpochs'][$target] ?? 0);
            while (true) {
                $token = ShareTokens::derive($secret, $type, $target, $epoch);
                $hash = ShareTokens::hash($token);
                $id = ShareTokens::idForHash($hash);
                $record = $data['tokens'][$id] ?? null;
                if ($record === null || ($record['revokedAt'] ?? null) === null) {
                    break;
                }
                $epoch++;
            }
            if ($type === 'event') {
                $data['events'][$index]['eventTokenEpoch'] = $epoch;
            } else {
                $data['tokenEpochs'][$target] = $epoch;
            }
            $data['tokens'][$id] ??= array_filter([
                'hash' => $hash,
                'type' => $type,
                'media' => $type === 'photo' ? $target : null,
                'eventId' => $eventId,
                'source' => 'gallery',
                'createdAt' => $now,
                'revokedAt' => null,
            ], static fn ($v): bool => $v !== null);

            return [$this->roundTrip($data), $token];
        });
    }

    /**
     * Emergency revocation for an event: all event share links, optionally all photo share links of
     * the event's photos, and optionally a new PIN (which signs out every guest). Atomic.
     *
     * @param list<string> $photoKeys keys of all photos in the event (legacy filenames; synced ids are added here)
     */
    public function revokeEventTokens(int $eventId, bool $includePhotos, ?string $newPin, array $photoKeys, int $now): ?Event
    {
        return $this->file->update(function (array $data) use ($eventId, $includePhotos, $newPin, $photoKeys, $now): array {
            $data = $this->normalize($data);
            $index = $this->eventIndex($data, $eventId);
            if ($index === null) {
                return [$data, null];
            }
            $event = Event::fromArray($data['events'][$index]);
            foreach ($data['tokens'] as $id => $token) {
                if ($token['type'] === 'event' && (int) $token['eventId'] === $eventId) {
                    $data['tokens'][$id]['revokedAt'] ??= $now;
                }
            }
            $changes = ['eventTokenEpoch' => $event->eventTokenEpoch + 1];
            if ($includePhotos) {
                foreach ($data['media'] as $raw) {
                    if ((int) $raw['eventId'] === $eventId) {
                        $photoKeys[] = (string) $raw['id'];
                    }
                }
                $this->revokePhotoKeys($data, array_values(array_unique($photoKeys)), $now, false);
                $changes['photoTokensRevokedAt'] = $now;
            }
            if ($newPin !== null && $newPin !== $event->pin) {
                $changes['pin'] = $newPin;
                $changes['authGeneration'] = $event->authGeneration + 1;
            }
            $updated = $event->with($changes);
            $data['events'][$index] = $updated->toArray();

            return [$this->roundTrip($data), $updated];
        });
    }

    /**
     * Revokes every share link of the given photos (a photo and the photos shown with it), including
     * the booth's QR token. Later registrations of booth tokens for them are rejected.
     *
     * @param list<string> $keys
     */
    public function revokePhotoTokens(array $keys, int $now): int
    {
        return $this->file->update(function (array $data) use ($keys, $now): array {
            $data = $this->normalize($data);
            $count = $this->revokePhotoKeys($data, $keys, $now, true);

            return [$this->roundTrip($data), $count];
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
    private function reconcileData(array $data, array $photos, ?\Closure $contentHash): array
    {
        $data = $this->normalize($data);
        $events = $this->events($data);
        $nextId = (int) $data['nextId'];

        $media = [];
        $syncedHashes = [];
        $syncedLast = [];
        foreach ($data['media'] as $id => $raw) {
            $record = MediaRecord::fromArray($raw);
            $media[(string) $id] = $record;
            foreach ($record->hashes() as $hash) {
                $syncedHashes[$hash] = $record->id;
            }
            $syncedLast[$record->eventId] = max($syncedLast[$record->eventId] ?? 0, Photo::effectiveTime($record));
        }

        usort($photos, static fn (Photo $a, Photo $b): int => [$a->modifiedAt, $a->filename] <=> [$b->modifiedAt, $b->filename]);

        $checkHashes = $contentHash !== null && ($syncedHashes !== [] || $data['deletedHashes'] !== []);
        $assigned = [];
        $unassigned = [];
        $aliases = [];
        $claimed = $this->claimedSlugs($data);
        foreach ($photos as $photo) {
            if (isset($data['deleted'][$photo->filename])) {
                continue;
            }
            if ($checkHashes) {
                $hash = $contentHash($photo);
                if ($hash !== null && isset($data['deletedHashes'][$hash])) {
                    continue;
                }
                if ($hash !== null && isset($syncedHashes[$hash])) {
                    $aliases[$photo->filename] = $syncedHashes[$hash]; // same content arrived through GallerySync
                    continue;
                }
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
                $lastPhoto = isset($assigned[$latest->id]) ? end($assigned[$latest->id])->modifiedAt : 0;
                $last = max($lastPhoto, $syncedLast[$latest->id] ?? 0);
                $events[array_key_last($events)] = $latest->withEnd($last > 0 ? $last : $latest->start);
            }
            $event = $this->newEvent($nextId++, $time, $this->defaultEnd($time), $claimed);
            $events[] = $event;
            $assigned[$event->id][] = $photo;
        }

        // GallerySync items: shown once a processed revision exists; hidden components only with their job's visible item.
        $visibleJobs = [];
        foreach ($media as $record) {
            if ($record->visible && $record->latest() !== null) {
                $visibleJobs[$record->eventId . '|' . $record->job] = true;
            }
        }
        foreach ($media as $record) {
            if ($record->visible || isset($visibleJobs[$record->eventId . '|' . $record->job])) {
                $photo = Photo::fromMedia($record, $this->archive);
                if ($photo !== null) {
                    $assigned[$record->eventId][] = $photo;
                }
            }
        }

        $data['nextId'] = $nextId;
        $data['events'] = array_map(static fn (Event $e): array => $e->toArray(), $events);
        $data = $this->roundTrip($data);

        $known = array_flip(array_map(static fn (Event $e): int => $e->id, $events));
        $newestFirst = static fn (Photo $a, Photo $b): int => [$b->modifiedAt, $b->filename, $b->id] <=> [$a->modifiedAt, $a->filename, $a->id];
        foreach ($assigned as $eventId => &$list) {
            if (!isset($known[$eventId])) {
                unset($assigned[$eventId]);
                continue;
            }
            usort($list, $newestFirst);
        }
        unset($list);
        usort($unassigned, $newestFirst);

        return [$data, new EventCatalog(array_reverse($events), $assigned, $unassigned, $media, $data['tokens'], $this->config->collageWindowSeconds, $aliases)];
    }

    /**
     * Event for a GallerySync item at $time: the containing event, a new newest event, or a new event
     * in the gap between existing events (a booth uploading a past event late).
     *
     * @param array<mixed> $data
     * @return array{0: array<mixed>, 1: int, 2: bool}
     */
    private function assignEvent(array $data, EventCatalog $catalog, int $time): array
    {
        $events = $this->events($data);
        $match = $this->containing($events, $time);
        if ($match !== null) {
            return [$data, $match->id, false];
        }
        $claimed = $this->claimedSlugs($data);
        $nextId = (int) $data['nextId'];
        $latest = $events === [] ? null : $events[array_key_last($events)];
        if ($latest === null || $time > $latest->end) {
            if ($latest !== null) {
                $last = 0;
                foreach ($catalog->photos($latest->id) as $photo) {
                    $last = max($last, $photo->modifiedAt);
                }
                foreach ($catalog->media as $record) {
                    if ($record->eventId === $latest->id) {
                        $last = max($last, Photo::effectiveTime($record));
                    }
                }
                $events[array_key_last($events)] = $latest->withEnd($last > 0 ? $last : $latest->start);
            }
            $end = $this->defaultEnd($time);
        } else {
            $end = $this->defaultEnd($time);
            foreach ($events as $event) {
                if ($event->start > $time) {
                    $end = min($end, $event->start - 1);
                    break;
                }
            }
        }
        $event = $this->newEvent($nextId++, $time, $end, $claimed);
        $events[] = $event;
        $data['nextId'] = $nextId;
        $data['events'] = array_map(static fn (Event $e): array => $e->toArray(), $events);

        return [$data, $event->id, true];
    }

    /** @param array<string, true> $claimed */
    private function newEvent(int $id, int $start, int $end, array &$claimed): Event
    {
        $slug = Slugs::unique(Slugs::defaultFor($start, $this->config->timeZone), $claimed);
        $claimed[$slug] = true;

        return new Event($id, '', $start, $end, ($this->pinGenerator)(), $slug, [$slug]);
    }

    /**
     * After an admin changes an event's range, GallerySync jobs follow the ranges like legacy photos:
     * jobs of this event, or jobs whose time now falls into its range, move to the event containing them.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private function moveSyncedJobs(array $data, Event $changed): array
    {
        $events = $this->events($data);
        $jobs = [];
        foreach ($data['media'] as $raw) {
            $record = MediaRecord::fromArray($raw);
            $jobs[$record->job][] = $record;
        }
        foreach ($jobs as $members) {
            $time = min(array_map(static fn (MediaRecord $r): int => Photo::effectiveTime($r), $members));
            $current = $members[0]->eventId;
            if ($current !== $changed->id && !$changed->contains($time)) {
                continue;
            }
            $target = $this->containing($events, $time)?->id ?? $current;
            foreach ($members as $record) {
                $data['media'][$record->id]['eventId'] = $target;
            }
        }

        return $data;
    }

    /**
     * @param array<mixed> $data
     * @return array{0: array<mixed>, 1: MediaRecord, 2: string} status: none | registered | revoked | rejected
     */
    private function registerDeviceToken(array $data, MediaRecord $record, ?string $hash, int $now): array
    {
        if ($hash === null) {
            return [$data, $record, 'none'];
        }
        $id = ShareTokens::idForHash($hash);
        $existing = $data['tokens'][$id] ?? null;
        if (is_array($existing)) {
            if ($existing['hash'] !== $hash || ($existing['media'] ?? null) !== $record->id) {
                return [$data, $record, 'rejected'];
            }

            return [$data, $record, ($existing['revokedAt'] ?? null) !== null ? 'revoked' : 'registered'];
        }
        // Conservative offline rule: a token that arrives after a revocation covering this photo could
        // be one of the revoked links, so it is not accepted (the photo itself is still archived).
        if ((int) ($data['tokenRevokedAt'][$record->id] ?? 0) > 0) {
            return [$data, $record, 'rejected'];
        }
        $index = $this->eventIndex($data, $record->eventId);
        $revokedAt = $index === null ? 0 : (int) ($data['events'][$index]['photoTokensRevokedAt'] ?? 0);
        if ($revokedAt > 0 && !($record->receivedAt > $revokedAt && $record->captureTrusted && $record->capturedAt > $revokedAt)) {
            return [$data, $record, 'rejected'];
        }
        $data['tokens'][$id] = [
            'hash' => $hash,
            'type' => 'photo',
            'media' => $record->id,
            'eventId' => $record->eventId,
            'source' => 'device',
            'createdAt' => $now,
        ];
        $record = $record->with(['tokenIds' => array_values(array_unique([...$record->tokenIds, $id]))]);

        return [$data, $record, 'registered'];
    }

    /**
     * @param array<mixed> $data
     * @param list<string> $keys
     */
    private function revokePhotoKeys(array &$data, array $keys, int $now, bool $markKeys): int
    {
        $keySet = array_flip($keys);
        $count = 0;
        foreach ($data['tokens'] as $id => $token) {
            if ($token['type'] === 'photo' && isset($keySet[$token['media'] ?? '']) && ($token['revokedAt'] ?? null) === null) {
                $data['tokens'][$id]['revokedAt'] = $now;
                $count++;
            }
        }
        foreach ($keys as $key) {
            $data['tokenEpochs'][$key] = (int) ($data['tokenEpochs'][$key] ?? 0) + 1;
            if ($markKeys) {
                $data['tokenRevokedAt'][$key] = $now;
            }
        }

        return $count;
    }

    /**
     * @param array<mixed> $data
     * @param callable(Photo): void $deleteFile
     */
    private function forgetLegacy(array &$data, Photo $photo, callable $deleteFile, int $now): void
    {
        $data['deleted'][$photo->filename] = $now;
        $hash = is_file($photo->path) ? @hash_file('sha256', $photo->path) : false;
        if (is_string($hash)) {
            $data['deletedHashes'][$hash] = $now;
        }
        $this->revokePhotoKeys($data, [$photo->id], $now, true);
        $deleteFile($photo);
    }

    /**
     * Tombstones and removes GallerySync media and logs the deletion for the owning device.
     *
     * @param array<mixed> $data
     * @param list<string> $ids
     * @return array{0: int, 1: array<string, string>} [removed count, unreferenced files sha256 => content type]
     */
    private function deleteSyncedData(array &$data, array $ids, string $scope, string $target, string $operationId, string $origin, ?string $device, int $now): array
    {
        $files = [];
        foreach ($ids as $id) {
            $record = MediaRecord::fromArray($data['media'][$id]);
            $device ??= $record->device;
            foreach ([...array_values($record->revisions), ...$record->originals] as $file) {
                $files[$file->sha256] = $file->contentType;
                $data['deletedHashes'][$file->sha256] = $now;
            }
            $data['tombstones']['media'][$id] = ['at' => $now, 'device' => $record->device, 'scope' => $scope];
            unset($data['media'][$id]);
            $this->revokePhotoKeys($data, [$id], $now, true);
        }
        if ($scope === 'job') {
            $data['tombstones']['jobs'][$target] = ['at' => $now, 'device' => $device];
        } elseif ($ids === []) {
            $data['tombstones']['media'][$target] = ['at' => $now, 'device' => $device, 'scope' => 'media'];
        }
        if ($device !== null) {
            $data['deletions'][] = [
                'seq' => (int) $data['nextDeletionSeq'],
                'operationId' => $operationId,
                'device' => $device,
                'scope' => $scope,
                'target' => $target,
                'origin' => $origin,
                'at' => $now,
            ];
            $data['nextDeletionSeq'] = (int) $data['nextDeletionSeq'] + 1;
        }
        foreach ($data['media'] as $raw) {
            foreach (MediaRecord::fromArray($raw)->hashes() as $hash) {
                unset($files[$hash]); // still used by another item
            }
        }

        return [count($ids), $files];
    }

    /**
     * @param array<mixed> $data
     * @return list<string>
     */
    private function targetIds(array $data, string $scope, string $target): array
    {
        if ($scope === 'media') {
            return isset($data['media'][$target]) ? [$target] : [];
        }

        return array_values(array_map('strval', array_keys(array_filter($data['media'], static fn (array $raw): bool => $raw['job'] === $target))));
    }

    /** @param array<string, string> $files */
    private function removeFiles(array $files): void
    {
        foreach ($files as $sha => $contentType) {
            $this->archive->remove($sha, $contentType);
        }
    }

    /** @param array<string, mixed> $op */
    private function deletionResult(string $operationId, array $op, bool $repeated): array
    {
        return [
            'operationId' => $operationId,
            'scope' => (string) $op['scope'],
            'target' => (string) $op['target'],
            'deletedMedia' => (int) $op['deletedMedia'],
            'seq' => (int) $op['seq'],
            'repeated' => $repeated,
        ];
    }

    /**
     * Fills in defaults and migrates older files (adds slugs to events that have none). Idempotent.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private function normalize(array $data): array
    {
        $defaults = [
            'nextId' => 1,
            'events' => [],
            'deleted' => [],
            'deletedHashes' => [],
            'retiredSlugs' => [],
            'media' => [],
            'tombstones' => ['media' => [], 'jobs' => []],
            'deletions' => [],
            'nextDeletionSeq' => 1,
            'deletionOps' => [],
            'tokens' => [],
            'tokenEpochs' => [],
            'tokenRevokedAt' => [],
        ];
        foreach ($defaults as $key => $value) {
            if (!isset($data[$key]) || !is_array($data[$key]) && is_array($value)) {
                $data[$key] = $value;
            }
        }
        $data['tombstones'] += ['media' => [], 'jobs' => []];

        $events = array_map(static fn (array $raw): Event => Event::fromArray($raw), (array) $data['events']);
        usort($events, static fn (Event $a, Event $b): int => $a->id <=> $b->id);
        $claimed = $this->claimedSlugs($data);
        $nextId = (int) $data['nextId'];
        foreach ($events as $i => $event) {
            $nextId = max($nextId, $event->id + 1);
            if ($event->slug === '') {
                $slug = Slugs::unique(Slugs::defaultFor($event->start, $this->config->timeZone), $claimed);
                $claimed[$slug] = true;
                $events[$i] = $event->with(['slug' => $slug, 'slugs' => [$slug]]);
            }
        }
        $data['nextId'] = $nextId;
        $data['events'] = array_map(static fn (Event $e): array => $e->toArray(), $events);

        return $this->roundTrip($data);
    }

    /**
     * @param array<mixed> $data
     * @return array<string, true>
     */
    private function claimedSlugs(array $data): array
    {
        $claimed = [];
        foreach ((array) ($data['events'] ?? []) as $raw) {
            foreach ([(string) ($raw['slug'] ?? ''), ...array_map('strval', (array) ($raw['slugs'] ?? []))] as $slug) {
                if ($slug !== '') {
                    $claimed[$slug] = true;
                }
            }
        }
        foreach ((array) ($data['retiredSlugs'] ?? []) as $slug) {
            $claimed[(string) $slug] = true;
        }

        return $claimed;
    }

    /** @param array<mixed> $data */
    private function eventIndex(array $data, int $id): ?int
    {
        foreach ($data['events'] as $i => $raw) {
            if ((int) $raw['id'] === $id) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Normalises so an unchanged file compares equal and is not rewritten.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private function roundTrip(array $data): array
    {
        return json_decode((string) json_encode($data), true);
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

    private static function operationId(): string
    {
        $hex = bin2hex(random_bytes(16));

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3) . '-a' . substr($hex, 17, 3) . '-' . substr($hex, 20);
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
