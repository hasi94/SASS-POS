<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

use Flexipos\Finance\Cash\BodyKeys;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Support\Input;
use Flexipos\Finance\Support\Limits;

/**
 * Turns a submitted category body into a draft or a set of changes, refusing
 * the whole request on the first problem (T-046 plan Ruling 5; AC-1 to AC-3,
 * AC-5, AC-6, D-23, D-33).
 *
 * Pure: it checks what a request can be checked for without the database,
 * which is every field on its own. Whatever needs a stored row (the account,
 * the code's holder, the expenses that name the category) is a handler's,
 * under a lock.
 *
 * **Order is the contract** (AC-5, AC-6). A create: unknown keys, `code`,
 * `name`, the shape of `account_id`. An update: `code` is `field_immutable`
 * first, even beside an unknown key; then `is_active`, which has its own
 * operations, is `not_updatable_here`; then any other unknown key; then an empty
 * body; then `name`; then the shape of `account_id`. The id of the category an
 * update names is checked by the handler before this class is called (D-33).
 *
 * Regular expressions here and in {@see Input} end with `\z`, never `$`, so a
 * trailing newline is not forgiven.
 */
final class CategoryInput
{
    /** The keys a create accepts (AC-1). */
    private const CREATE_KEYS = ['code', 'name', 'account_id'];

    /** The keys an update accepts (AC-6). */
    private const UPDATE_KEYS = ['name', 'account_id'];

    private function __construct() {}

    /**
     * @param  array<array-key, mixed>  $body
     *
     * @throws FinanceRefused
     */
    public static function forCreate(array $body): CategoryDraft
    {
        BodyKeys::only($body, self::CREATE_KEYS);

        $code = Input::code($body['code'] ?? null);
        $name = (string) Input::text($body['name'] ?? null, Limits::ACCOUNT_NAME, true, 'name');
        $accountId = Input::id($body['account_id'] ?? null, 'account_id');

        return new CategoryDraft($code, $name, $accountId);
    }

    /**
     * Only the fields the body names.
     *
     * @param  array<array-key, mixed>  $body
     *
     * @throws FinanceRefused field_immutable, not_updatable_here, unknown_field, validation
     */
    public static function forUpdate(array $body): CategoryChanges
    {
        if (array_key_exists('code', $body)) {
            throw FinanceRefused::because(
                FinanceRefusal::FieldImmutable,
                'The code cannot be changed after the category is created.',
                'code',
                ['fields' => ['code']],
            );
        }

        if (array_key_exists('is_active', $body)) {
            throw FinanceRefused::because(
                FinanceRefusal::NotUpdatableHere,
                'Activation has its own operations: deactivate and reactivate.',
                'is_active',
            );
        }

        BodyKeys::only($body, self::UPDATE_KEYS);

        if ($body === []) {
            throw FinanceRefused::because(FinanceRefusal::Validation, 'The request names no field to change.');
        }

        $values = [];

        // The fixed order of the checks, whatever order the body names them in (AC-6): name, then the account's shape.
        foreach (self::UPDATE_KEYS as $field) {
            if (! array_key_exists($field, $body)) {
                continue;
            }

            $values[$field] = match ($field) {
                'name' => (string) Input::text($body['name'], Limits::ACCOUNT_NAME, true, 'name'),
                default => Input::id($body['account_id'], 'account_id'),
            };
        }

        return new CategoryChanges($values);
    }
}
