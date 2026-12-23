<?php

declare(strict_types=1);

namespace Photoz;

/**
 * Supported photobooth-app major versions (App settings → "Photobooth-app version").
 * Adding a version = a new case, a new PhotoboothAdapter and a registration in PhotoboothAdapterFactory.
 */
enum PhotoboothVersion: string
{
    case V9 = 'v9';

    public const DEFAULT = self::V9;

    public function label(): string
    {
        return match ($this) {
            self::V9 => 'Version 9.x',
        };
    }

    /** The upstream release this adapter was verified against. */
    public function verifiedRelease(): string
    {
        return match ($this) {
            self::V9 => '9.2.2',
        };
    }

    public static function fromSetting(mixed $value): self
    {
        return is_string($value) ? (self::tryFrom($value) ?? self::DEFAULT) : self::DEFAULT;
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(static fn (self $v): array => ['value' => $v->value, 'label' => $v->label()], self::cases());
    }
}
