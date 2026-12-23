<?php

declare(strict_types=1);

namespace Photoz;

/**
 * Throttles wrong PIN guesses (dataDir/pin-attempts.json):
 *   - per IP: pinAttemptsPerIp failures per pinAttemptWindowMinutes;
 *   - site-wide: pinAttemptsGlobal failures per hour, then a lockout of pinGlobalLockoutMinutes that
 *     doubles on each repeat (max 24 h) and resets after a day without lockouts. This bounds distributed
 *     guessing of 4-digit PINs to a few dozen tries per day.
 * Checking the limits, verifying the PIN and recording a failure happen under one lock, so parallel
 * requests cannot slip extra guesses through. A correct PIN does not reset anyone's failure count.
 */
final class PinGuard
{
    private const GLOBAL = '*';
    private const MAX_LOCKOUT_SECONDS = 86400;

    public function __construct(
        private readonly Config $config,
        private readonly JsonFile $file,
        private readonly ?int $perIpLimit = null,
        private readonly bool $globalLimit = true,
    ) {
    }

    public static function forConfig(Config $config): self
    {
        return new self($config, new JsonFile($config->dataDir . '/pin-attempts.json'));
    }

    /**
     * Separate, more generous limits for share links: tokens have 256 bits, so throttling only stops
     * floods; there is no site-wide lockout (a guest waiting for an upload retries the same link).
     */
    public static function forShareTokens(Config $config): self
    {
        return new self($config, new JsonFile($config->dataDir . '/share-attempts.json'), $config->shareAttemptsPerIp, false);
    }

    /** Failed photo booth (device credential) sign-ins; separate so guest traffic can never lock out a booth. */
    public static function forDevices(Config $config): self
    {
        return new self($config, new JsonFile($config->dataDir . '/device-auth-attempts.json'), $config->pinAttemptsPerIp * 4, false);
    }

    /**
     * Runs $verify unless the caller is throttled.
     *
     * @param callable(): bool $verify returns true when the PIN is correct
     * @return 'ok'|'wrong'|'blocked'
     */
    public function attempt(string $ip, int $now, callable $verify): string
    {
        return $this->file->update(function (array $data) use ($ip, $now, $verify): array {
            $data = $this->prune($data, $now);
            $lock = (array) ($data['lockout'] ?? []);
            $ipFailures = count($data['ip'][$ip] ?? []);

            if ((int) ($lock['until'] ?? 0) > $now || $ipFailures >= ($this->perIpLimit ?? $this->config->pinAttemptsPerIp)) {
                return [$data, 'blocked'];
            }
            if ($verify()) {
                return [$data, 'ok'];
            }

            $data['ip'][$ip][] = $now;
            if (!$this->globalLimit) {
                return [$data, 'wrong'];
            }
            $data['global'][] = $now;
            if (count($data['global']) >= $this->config->pinAttemptsGlobal) {
                $level = (int) ($lock['level'] ?? 0);
                $seconds = min(self::MAX_LOCKOUT_SECONDS, $this->config->pinGlobalLockoutMinutes * 60 * 2 ** $level);
                $data['lockout'] = ['until' => $now + $seconds, 'level' => $level + 1];
                $data['global'] = [];
            }

            return [$data, 'wrong'];
        });
    }

    /**
     * @param array<mixed> $data
     * @return array{ip: array<string, list<int>>, global: list<int>, lockout?: array{until: int, level: int}}
     */
    private function prune(array $data, int $now): array
    {
        $ipSince = $now - $this->config->pinAttemptWindowMinutes * 60;
        $recent = static fn (array $times, int $since): array => array_values(array_map('intval', array_filter($times, static fn ($t): bool => (int) $t > $since)));

        $result = ['ip' => [], 'global' => $recent((array) ($data['global'] ?? []), $now - 3600)];
        foreach ((array) ($data['ip'] ?? []) as $ip => $times) {
            $kept = $recent((array) $times, $ipSince);
            if ($kept !== []) {
                $result['ip'][(string) $ip] = $kept;
            }
        }
        $lock = (array) ($data['lockout'] ?? []);
        // Forget escalation after a quiet day.
        if ((int) ($lock['until'] ?? 0) > $now - self::MAX_LOCKOUT_SECONDS) {
            $result['lockout'] = ['until' => (int) $lock['until'], 'level' => (int) ($lock['level'] ?? 1)];
        }

        return $result;
    }
}
