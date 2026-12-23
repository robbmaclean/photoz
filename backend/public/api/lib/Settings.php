<?php

declare(strict_types=1);

namespace Photoz;

/**
 * App settings that admins can change in the UI (App settings page). Stored in
 * dataDir/settings.json and applied on top of config.php / config.local.php, so they
 * survive deployments. Only the keys below can be changed this way.
 */
final class Settings
{
    private const FILE = 'settings.json';

    /** key => [min, max] for integer settings */
    private const INTEGERS = [
        'adminSessionMinutes' => [1, 1440],
        'eventSessionDays' => [1, 400],
        'eventEndHour' => [0, 23],
        'collageWindowSeconds' => [0, 600],
    ];

    /**
     * Merges saved settings into a raw config array (from config.php) before it becomes a Config.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function apply(array $config): array
    {
        $dataDir = rtrim((string) ($config['dataDir'] ?? ''), '/\\');
        if ($dataDir === '') {
            return $config;
        }
        $saved = (new JsonFile($dataDir . '/' . self::FILE))->read();
        [$valid] = self::validate($saved, $config['adminPin'] ?? null);

        return array_replace($config, $valid);
    }

    /**
     * Validates submitted settings (all keys optional).
     *
     * @param array<mixed> $input
     * @return array{0: array<string, int|string>, 1: string|null} [valid values, first error]
     */
    public static function validate(array $input, mixed $currentAdminPin): array
    {
        $valid = [];
        foreach (self::INTEGERS as $key => [$min, $max]) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $value = $input[$key];
            if (!is_int($value) || $value < $min || $value > $max) {
                return [$valid, "{$key} must be a whole number from {$min} to {$max}."];
            }
            $valid[$key] = $value;
        }

        if (array_key_exists('adminPin', $input)) {
            if (!is_string($input['adminPin']) || !preg_match('/^\d{4,12}$/', $input['adminPin'])) {
                return [$valid, 'The admin PIN must be 4 to 12 digits.'];
            }
            $valid['adminPin'] = $input['adminPin'];
        }
        if (array_key_exists('newEventPin', $input)) {
            $pin = $input['newEventPin'];
            if (!is_string($pin) || ($pin !== '' && !preg_match('/^\d{4,12}$/', $pin))) {
                return [$valid, 'The PIN for new events must be empty (random) or 4 to 12 digits.'];
            }
            $valid['newEventPin'] = $pin;
        }
        $adminPin = $valid['adminPin'] ?? $currentAdminPin;
        if (($valid['newEventPin'] ?? '') !== '' && $valid['newEventPin'] === $adminPin) {
            return [$valid, 'The PIN for new events must differ from the admin PIN.'];
        }
        if (array_key_exists('photoboothVersion', $input)) {
            if (!is_string($input['photoboothVersion']) || PhotoboothVersion::tryFrom($input['photoboothVersion']) === null) {
                return [$valid, 'Choose a supported photobooth-app version.'];
            }
            $valid['photoboothVersion'] = $input['photoboothVersion'];
        }

        return [$valid, null];
    }

    /** @param array<string, int|string> $values */
    public static function save(string $dataDir, array $values): void
    {
        (new JsonFile($dataDir . '/' . self::FILE))->update(static fn (array $data): array => [array_replace($data, $values), null]);
    }

    /**
     * Current values for the settings page (the admin PIN itself is never returned).
     *
     * @return array<string, mixed>
     */
    public static function current(Config $config): array
    {
        return [
            'adminSessionMinutes' => $config->adminSessionMinutes,
            'eventSessionDays' => $config->eventSessionDays,
            'eventEndHour' => $config->eventEndHour,
            'collageWindowSeconds' => $config->collageWindowSeconds,
            'newEventPin' => $config->newEventPin,
            'adminPinIsDefault' => $config->adminPin === Config::DEFAULT_ADMIN_PIN,
            'photoboothVersion' => PhotoboothVersion::fromSetting($config->photoboothVersion)->value,
            'photoboothVersions' => PhotoboothVersion::options(),
        ];
    }
}
