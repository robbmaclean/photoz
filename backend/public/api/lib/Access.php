<?php

declare(strict_types=1);

namespace Photoz;

/**
 * Server-side authorization for one request. Access levels for an event:
 *
 *   admin  admin PIN (everything)
 *   open   the event is public
 *   pin    the browser signed in with the current PIN of a PIN-protected event
 *   share  a share link of a PIN-protected event with event sharing enabled (or of a public event)
 *   photo  only photo share links (the linked photo, its revisions, originals and collage parts);
 *          always the case for share links of private events
 *   none
 *
 * Every check is evaluated against the current state, so changing the visibility, disabling sharing,
 * revoking tokens or changing the PIN (auth generation) takes effect immediately for existing sessions.
 */
final class Access
{
    /** @var list<array{record: array<string, mixed>, eventId: int}>|null */
    private ?array $tokens = null;

    public function __construct(
        private readonly Session $session,
        private readonly ?EventCatalog $catalog,
        private readonly int $now,
    ) {
    }

    public function isAdmin(): bool
    {
        return $this->session->isAdmin($this->now);
    }

    /** @return 'admin'|'open'|'pin'|'share'|'photo'|'none' */
    public function eventAccess(Event $event): string
    {
        if ($this->isAdmin()) {
            return 'admin';
        }
        if ($event->visibility === Event::PUBLIC) {
            return 'open';
        }
        if ($event->visibility === Event::PIN && $this->session->hasPinGrant($event->id, $event->authGeneration, $this->now)) {
            return 'pin';
        }
        $photo = false;
        foreach ($this->validTokens() as $token) {
            if ($token['eventId'] !== $event->id) {
                continue;
            }
            if ($event->eventSharing()) {
                return 'share';
            }
            $photo = $photo || ($token['record']['type'] ?? '') === 'photo';
        }

        return $photo ? 'photo' : 'none';
    }

    public function canViewEvent(Event $event): bool
    {
        return in_array($this->eventAccess($event), ['admin', 'open', 'pin', 'share'], true);
    }

    public function canViewPhoto(Event $event, string $key): bool
    {
        return $this->canViewEvent($event) || in_array($key, $this->photoKeys($event), true);
    }

    /**
     * Photos a photo-only guest may see in an event (empty without photo share links).
     *
     * @return list<string>
     */
    public function photoKeys(Event $event): array
    {
        if ($this->catalog === null) {
            return [];
        }
        $keys = [];
        foreach ($this->validTokens() as $token) {
            if ($token['eventId'] === $event->id && ($token['record']['type'] ?? '') === 'photo') {
                array_push($keys, ...$this->catalog->relatedKeys((string) $token['record']['media']));
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Events with a guest sign-in (PIN or event-wide share link), regardless of admin mode.
     *
     * @return list<int>
     */
    public function guestEventIds(): array
    {
        $ids = [];
        foreach ($this->catalog?->events ?? [] as $event) {
            $guest = new self(new Session(0, $this->session->events, $this->session->tokens), $this->catalog, $this->now);
            if (in_array($guest->eventAccess($event), ['pin', 'share'], true)) {
                $ids[] = $event->id;
            }
        }
        sort($ids);

        return $ids;
    }

    /** Share-link grants of an event in this session (to sign out of it). @return list<string> */
    public function tokenIdsForEvent(int $eventId): array
    {
        $ids = [];
        foreach (array_keys($this->session->tokens) as $id) {
            $record = $this->catalog?->token((string) $id);
            if ($record !== null && $this->catalog?->tokenEventId($record) === $eventId) {
                $ids[] = (string) $id;
            }
        }

        return $ids;
    }

    /** @return list<array{record: array<string, mixed>, eventId: int}> */
    private function validTokens(): array
    {
        if ($this->tokens !== null) {
            return $this->tokens;
        }
        $this->tokens = [];
        if ($this->catalog === null) {
            return $this->tokens;
        }
        foreach ($this->session->tokens as $id => [$until, $generation]) {
            $record = $this->catalog->token((string) $id);
            if ($record === null || $until <= $this->now || ($record['revokedAt'] ?? null) !== null) {
                continue;
            }
            $eventId = $this->catalog->tokenEventId($record);
            $event = $eventId === null ? null : $this->catalog->event($eventId);
            if ($event !== null && $event->authGeneration === $generation) {
                $this->tokens[] = ['record' => $record, 'eventId' => $event->id];
            }
        }

        return $this->tokens;
    }
}
