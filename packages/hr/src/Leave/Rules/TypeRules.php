<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Rules;

use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Support\CountsAs;
use Flexipos\Hr\Leave\Support\LeaveDays;
use Flexipos\Hr\Leave\Support\LeaveLimits;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;

/**
 * The shape of a leave type, pure (T-044 AC-14 to AC-16, D-4, D-38).
 *
 * **A request names its fields and nothing else**: an unknown field, and a
 * supplied `is_active`, `id` or `deleted_at`, refuse the whole request naming
 * every offender; on an update `code`, `is_active`, `id` and `deleted_at` are
 * `not_updatable_here`. **An update is judged on the merged result**, so a
 * change that is fine alone but breaks an existing field (switching
 * `requires_balance` off over a positive entitlement) is refused.
 *
 * Checks run in one fixed order and the first failure names its field: code,
 * name, the three flags, `counts_as`, the half-day and negative flags,
 * `annual_entitlement`, `max_consecutive_days`, then the two cross rules (a
 * positive entitlement and a negative allowance both need a balance). No
 * message echoes a submitted value.
 *
 * `is_paid`, `requires_balance`, `counts_as`, `allows_half_day` and
 * `allows_negative_balance` have no default (D-4): a create without them is
 * refused. Only `annual_entitlement` (0) and `max_consecutive_days` (none) may
 * be left out.
 */
final class TypeRules
{
    /** @var list<string> */
    public const CREATE_FIELDS = [
        'code', 'name', 'is_paid', 'requires_balance', 'counts_as', 'allows_half_day', 'allows_negative_balance',
        'annual_entitlement', 'max_consecutive_days',
    ];

    /** @var list<string> */
    public const UPDATE_FIELDS = [
        'name', 'is_paid', 'requires_balance', 'counts_as', 'allows_half_day', 'allows_negative_balance',
        'annual_entitlement', 'max_consecutive_days',
    ];

    /** @var list<string> */
    public const NOT_UPDATABLE = ['code', 'is_active', 'id', 'deleted_at'];

    /** The fields a create must carry; the other two are optional. */
    private const REQUIRED = [
        'code', 'name', 'is_paid', 'requires_balance', 'counts_as', 'allows_half_day', 'allows_negative_balance',
    ];

    /**
     * @param  array<array-key, mixed>  $body
     *
     * @throws HrRefused validation
     */
    public static function forCreate(array $body): TypeInput
    {
        Fields::only($body, self::CREATE_FIELDS);

        foreach (self::REQUIRED as $field) {
            if (! array_key_exists($field, $body)) {
                throw HrRefused::validation($field, "The {$field} is required.");
            }
        }

        return self::build($body);
    }

    /**
     * @param  array<array-key, mixed>  $body
     *
     * @throws HrRefused validation, not_updatable_here
     */
    public static function forUpdate(array $body, TypeInput $current): TypeInput
    {
        Fields::only($body, self::UPDATE_FIELDS, self::NOT_UPDATABLE);

        $merged = array_merge($current->fields(), $body);

        return self::build($merged);
    }

    /**
     * @param  array<array-key, mixed>  $fields  every type field, supplied or carried
     */
    private static function build(array $fields): TypeInput
    {
        $code = Input::code($fields['code'] ?? null, 'code');
        $name = Input::text($fields['name'] ?? null, LeaveLimits::NAME, true, 'name');
        $isPaid = Input::flag($fields['is_paid'] ?? null, 'is_paid');
        $requiresBalance = Input::flag($fields['requires_balance'] ?? null, 'requires_balance');
        $countsAs = Input::enum($fields['counts_as'] ?? null, CountsAs::class, 'counts_as');
        $allowsHalfDay = Input::flag($fields['allows_half_day'] ?? null, 'allows_half_day');
        $allowsNegative = Input::flag($fields['allows_negative_balance'] ?? null, 'allows_negative_balance');

        $entitlement = array_key_exists('annual_entitlement', $fields)
            ? LeaveDays::parse($fields['annual_entitlement'], 'annual_entitlement')
            : LeaveDays::zero();

        $maxConsecutive = ($fields['max_consecutive_days'] ?? null) === null
            ? null
            : Input::integer($fields['max_consecutive_days'], 1, LeaveLimits::MAX_CONSECUTIVE_MAX, 'max_consecutive_days');

        if (! $requiresBalance && ! $entitlement->isZero()) {
            throw HrRefused::validation('annual_entitlement', 'The annual_entitlement must be 0 on a type that does not use a balance.');
        }

        if (! $requiresBalance && $allowsNegative) {
            throw HrRefused::validation('allows_negative_balance', 'The allows_negative_balance must be false on a type that does not use a balance.');
        }

        return new TypeInput(
            $code,
            (string) $name,
            $isPaid,
            $requiresBalance,
            $countsAs,
            $allowsHalfDay,
            $allowsNegative,
            $entitlement,
            $maxConsecutive,
        );
    }

    private function __construct() {}
}
