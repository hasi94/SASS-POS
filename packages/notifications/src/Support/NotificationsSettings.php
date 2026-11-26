<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Support;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use LogicException;

/**
 * The validated view of `config/notifications.php` (T-040 plan section 3,
 * AC-116).
 *
 * **Validated at use, never defaulted.** A key outside its range, or not a
 * whole number, throws a `LogicException` that names the key and the range,
 * so a misconfigured shop fails loudly instead of running on a number nobody
 * chose. A missing key is the same failure: the shipped file declares every
 * one.
 *
 * The ranges live here, in one place, and the shipped defaults are asserted
 * to sit inside them by `NotificationsProviderTest`.
 */
final class NotificationsSettings
{
    /**
     * Each key and the inclusive range its value must lie in.
     *
     * @var array<string, array{0: int, 1: int}>
     */
    public const RANGES = [
        'max_attempts' => [1, 20],
        'backoff_base_seconds' => [1, 86400],
        'backoff_cap_seconds' => [1, 86400],
        'dispatch_batch' => [1, 1000],
        'redispatch_after_seconds' => [1, 86400],
        'retention_days' => [7, 3650],
        'purge_batch' => [1, 5000],
        'page_size' => [1, 1000],
        'max_page_size' => [1, 1000],
    ];

    public function __construct(private readonly ConfigRepository $config) {}

    /**
     * One validated value.
     *
     * @throws LogicException when the key is unknown, missing, not a whole
     *                        number, or outside its range
     */
    public function int(string $key): int
    {
        if (! array_key_exists($key, self::RANGES)) {
            throw new LogicException("Configuration [notifications.{$key}] is not a notifications setting.");
        }

        [$min, $max] = self::RANGES[$key];
        $raw = $this->config->get('notifications.'.$key);

        if (is_string($raw) && preg_match('/\A-?\d{1,18}\z/', $raw) === 1) {
            $raw = (int) $raw;
        }

        if (! is_int($raw) || $raw < $min || $raw > $max) {
            $shown = is_scalar($raw) ? (string) $raw : get_debug_type($raw);

            throw new LogicException("Configuration [notifications.{$key}] must be a whole number from {$min} to {$max}, got [{$shown}].");
        }

        return $raw;
    }

    /**
     * The three values one delivery attempt needs, validated, and no others:
     * an attempt must not fail on a setting it never reads. The cap is never
     * below its base, as in {@see self::all()}.
     *
     * @return array{max_attempts: int, backoff_base_seconds: int, backoff_cap_seconds: int}
     *
     * @throws LogicException
     */
    public function retryLimits(): array
    {
        $limits = [
            'max_attempts' => $this->int('max_attempts'),
            'backoff_base_seconds' => $this->int('backoff_base_seconds'),
            'backoff_cap_seconds' => $this->int('backoff_cap_seconds'),
        ];

        if ($limits['backoff_cap_seconds'] < $limits['backoff_base_seconds']) {
            throw new LogicException('Configuration [notifications.backoff_cap_seconds] must not be below [notifications.backoff_base_seconds].');
        }

        return $limits;
    }

    /**
     * Every value, validated, plus the two cross-key rules: the back-off cap
     * is never below its base, and the largest page is never below the
     * default page.
     *
     * @return array<string, int>
     *
     * @throws LogicException
     */
    public function all(): array
    {
        $values = [];

        foreach (array_keys(self::RANGES) as $key) {
            $values[$key] = $this->int($key);
        }

        if ($values['backoff_cap_seconds'] < $values['backoff_base_seconds']) {
            throw new LogicException('Configuration [notifications.backoff_cap_seconds] must not be below [notifications.backoff_base_seconds].');
        }

        if ($values['max_page_size'] < $values['page_size']) {
            throw new LogicException('Configuration [notifications.max_page_size] must not be below [notifications.page_size].');
        }

        return $values;
    }
}
