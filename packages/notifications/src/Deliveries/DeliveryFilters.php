<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Deliveries;

use Carbon\CarbonImmutable;
use Flexipos\Contracts\Notifications\Category;
use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\DeliveryStatus;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Contracts\Notifications\RecipientType;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Support\Fields;
use Flexipos\Notifications\Support\Input;
use Flexipos\Notifications\Templates\TemplateInput;

/**
 * Parses the filters of a delivery list and the range of a count (T-040
 * AC-91, AC-93). Pure.
 *
 * **Nothing is trimmed, folded or coerced**, and a filter that does not exist
 * is refused with every offender named. Dates are strict: `Y-m-d`, which is
 * the whole UTC day, or a UTC date-time `Y-m-d\TH:i:s[.fff]Z`, which is that
 * exact millisecond. `created_from` is inclusive and `created_to` is
 * inclusive too, so a date `created_to` runs to the end of that day; both are
 * returned as a half-open range `[created_from, created_before)` of
 * `DATETIME(3)` text, which the query compares as written.
 */
final class DeliveryFilters
{
    /** @var list<string> */
    public const LIST = ['status', 'channel', 'recipient_type', 'recipient_id', 'template_key', 'category', 'created_from', 'created_to'];

    /** @var list<string> */
    public const RANGE = ['created_from', 'created_to'];

    private const DATE = '/\A(\d{4})-(\d{2})-(\d{2})\z/';

    private const MOMENT = '/\A(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):([0-5]\d):([0-5]\d)(?:\.(\d{1,3}))?Z\z/';

    /**
     * @param  array<array-key, mixed>  $filters
     * @param  list<string>  $allowed  which of the filters this operation takes
     * @return array{status?: string, channel?: string, recipient_type?: string, recipient_id?: string, template_key?: string, category?: string, created_from?: string, created_before?: string}
     *
     * @throws NotificationRefused
     */
    public static function parse(array $filters, array $allowed = self::LIST): array
    {
        Fields::only($filters, $allowed);

        $parsed = [];

        if (array_key_exists('status', $filters)) {
            $parsed['status'] = Input::enum($filters['status'], DeliveryStatus::class, 'status')->value;
        }

        if (array_key_exists('channel', $filters)) {
            $parsed['channel'] = Input::enum($filters['channel'], Channel::class, 'channel')->value;
        }

        if (array_key_exists('recipient_type', $filters)) {
            $parsed['recipient_type'] = Input::enum($filters['recipient_type'], RecipientType::class, 'recipient_type')->value;
        }

        if (array_key_exists('recipient_id', $filters)) {
            $parsed['recipient_id'] = Input::id($filters['recipient_id'], 'recipient_id');
        }

        if (array_key_exists('template_key', $filters)) {
            $parsed['template_key'] = TemplateInput::key($filters['template_key'], 'template_key');
        }

        if (array_key_exists('category', $filters)) {
            $parsed['category'] = Input::enum($filters['category'], Category::class, 'category')->value;
        }

        if (array_key_exists('created_from', $filters)) {
            $parsed['created_from'] = self::from($filters['created_from']);
        }

        if (array_key_exists('created_to', $filters)) {
            $parsed['created_before'] = self::before($filters['created_to']);
        }

        if (isset($parsed['created_from'], $parsed['created_before']) && $parsed['created_from'] >= $parsed['created_before']) {
            throw NotificationRefused::validation('created_to', 'The created_to must not be before the created_from.');
        }

        return $parsed;
    }

    /**
     * The first instant a range includes.
     *
     * @throws NotificationRefused
     */
    private static function from(mixed $value): string
    {
        return self::moment($value, 'created_from', false)->format(RunnerClock::PRECISION);
    }

    /**
     * The first instant a range no longer includes: the end of a whole day,
     * or one millisecond past an exact moment.
     *
     * @throws NotificationRefused
     */
    private static function before(mixed $value): string
    {
        return self::moment($value, 'created_to', true)->format(RunnerClock::PRECISION);
    }

    /**
     * @throws NotificationRefused
     */
    private static function moment(mixed $value, string $field, bool $upper): CarbonImmutable
    {
        if (is_string($value) && preg_match(self::DATE, $value, $parts) === 1 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $day = new CarbonImmutable($value.' 00:00:00.000', 'UTC');

            return $upper ? $day->addDay() : $day;
        }

        if (is_string($value) && preg_match(self::MOMENT, $value, $parts) === 1 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $fraction = str_pad($parts[7] ?? '0', 3, '0');
            $at = new CarbonImmutable("{$parts[1]}-{$parts[2]}-{$parts[3]} {$parts[4]}:{$parts[5]}:{$parts[6]}.{$fraction}", 'UTC');

            return $upper ? $at->addMillisecond() : $at;
        }

        throw NotificationRefused::validation($field, "The {$field} must be a date (YYYY-MM-DD) or a UTC date-time (YYYY-MM-DDTHH:MM:SSZ).");
    }
}
