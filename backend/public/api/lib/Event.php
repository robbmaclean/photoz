<?php

declare(strict_types=1);

namespace Photoz;

/** One photo burst. Times are Unix timestamps; the PIN is never sent to non-admins. */
final readonly class Event
{
    public function __construct(
        public int $id,
        public string $name,
        public int $start,
        public int $end,
        public string $pin,
    ) {
    }

    public function contains(int $time): bool
    {
        return $time >= $this->start && $time <= $this->end;
    }

    public function withEnd(int $end): self
    {
        return new self($this->id, $this->name, $this->start, $end, $this->pin);
    }

    /** @return array{id: int, name: string, start: int, end: int, pin: string} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'start' => $this->start, 'end' => $this->end, 'pin' => $this->pin];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (int) $data['id'],
            (string) ($data['name'] ?? ''),
            (int) $data['start'],
            (int) $data['end'],
            (string) ($data['pin'] ?? ''),
        );
    }
}
