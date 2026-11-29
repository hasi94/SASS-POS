<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Brick\Math\BigDecimal;
use Flexipos\Contracts\Finance\FinancialAccountType;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Journal\PostingInput;
use Flexipos\Finance\Support\Input;
use Flexipos\Finance\Support\Limits;

/**
 * Turns a submitted financial account body into a draft or a set of changes,
 * refusing the whole request on the first problem (T-042 plan Ruling 10;
 * AC-5 to AC-8, AC-11 to AC-20, AC-24).
 *
 * Pure: it checks what a request can be checked for without the database,
 * which is every field on its own and the pairings that need only the
 * request (a bank detail on a type that is not `bank`; an opening balance with
 * its date and offset). Whatever needs a stored row (the code, the ledger
 * account, the branch, the balance) is a handler's, under a lock.
 *
 * **Order is the contract** (D-21, AC-15): unknown keys first, then `code`,
 * `name`, `type`, `account_id`, `branch_id`, the five bank details in the
 * order below, `allow_negative`, `notes`, and the opening fields. A body with
 * two wrong fields is refused on the earlier one.
 *
 * Regular expressions here and in {@see Input} end with `\z`, never `$`, so a
 * trailing newline is not forgiven.
 */
final class FinancialAccountInput
{
    /**
     * The bank detail request fields, in the order they are checked.
     *
     * @var list<string>
     */
    public const BANK_FIELDS = ['bank_name', 'bank_branch_name', 'account_no', 'iban', 'swift'];

    /** The width and the case rule of each bank detail: `[max characters, upper-case it]`. */
    private const BANK_RULES = [
        'bank_name' => [Limits::BANK_NAME, false],
        'bank_branch_name' => [Limits::BANK_BRANCH_NAME, false],
        'account_no' => [Limits::ACCOUNT_NO, false],
        'iban' => [Limits::IBAN, true],
        'swift' => [Limits::SWIFT, true],
    ];

    /** The keys a create accepts (AC-14, AC-69). */
    private const CREATE_KEYS = [
        'code', 'name', 'type', 'account_id', 'branch_id', 'bank_name', 'bank_branch_name', 'account_no', 'iban',
        'swift', 'allow_negative', 'notes', 'opening_balance', 'opening_date', 'opening_offset_account_id',
    ];

    /** The fields that never change after creation (AC-24, D-7). */
    private const IMMUTABLE = ['code', 'type', 'account_id', 'branch_id'];

    /** The keys an update accepts (AC-24). */
    private const UPDATE_KEYS = ['name', 'notes', 'allow_negative', ...self::BANK_FIELDS];

    private function __construct() {}

    /**
     * @param  array<array-key, mixed>  $body
     *
     * @throws FinanceRefused
     */
    public static function forCreate(array $body): FinancialAccountDraft
    {
        BodyKeys::only($body, self::CREATE_KEYS);

        $code = Input::code($body['code'] ?? null);
        $name = (string) Input::text($body['name'] ?? null, Limits::ACCOUNT_NAME, true, 'name');
        $type = self::type($body['type'] ?? null);
        $accountId = Input::id($body['account_id'] ?? null, 'account_id');
        $branchId = self::branch($body['branch_id'] ?? null);
        $details = self::bankDetails($body, $type);
        $allowNegative = array_key_exists('allow_negative', $body) ? Input::flag($body['allow_negative'], 'allow_negative') : false;
        $notes = Input::text($body['notes'] ?? null, Limits::DESCRIPTION, false, 'notes');

        [$opening, $date, $offset] = self::opening($body);

        return new FinancialAccountDraft(
            $code,
            $name,
            $type,
            $accountId,
            $branchId,
            $details['bank_name'] ?? null,
            $details['bank_branch_name'] ?? null,
            $details['account_no'] ?? null,
            $details['iban'] ?? null,
            $details['swift'] ?? null,
            $allowNegative,
            $notes,
            $opening,
            $date,
            $offset,
        );
    }

    /**
     * Only the fields the body names. A field that never changes is refused
     * `field_immutable` naming each, **before** an unknown key is looked at
     * (Q-4 b); then any other unknown key; then an empty body (`validation`).
     *
     * @param  array<array-key, mixed>  $body
     *
     * @throws FinanceRefused
     */
    public static function forUpdate(array $body): FinancialAccountChanges
    {
        $immutable = BodyKeys::present($body, self::IMMUTABLE);

        if ($immutable !== []) {
            throw FinanceRefused::because(
                FinanceRefusal::FieldImmutable,
                implode(', ', $immutable).' cannot be changed after the account is created.',
                $immutable[0],
                ['fields' => $immutable],
            );
        }

        BodyKeys::only($body, self::UPDATE_KEYS);

        if ($body === []) {
            throw FinanceRefused::because(FinanceRefusal::Validation, 'The request names no field to change.');
        }

        $values = [];

        foreach (array_keys($body) as $key) {
            $field = (string) $key;

            $values[$field] = match ($field) {
                'name' => (string) Input::text($body['name'], Limits::ACCOUNT_NAME, true, 'name'),
                'notes' => Input::text($body['notes'], Limits::DESCRIPTION, false, 'notes'),
                'allow_negative' => Input::flag($body['allow_negative'], 'allow_negative'),
                default => self::bankDetail($field, $body[$field]),
            };
        }

        return new FinancialAccountChanges($values);
    }

    /**
     * @throws FinanceRefused invalid_type, type_not_supported
     */
    private static function type(mixed $value): FinancialAccountType
    {
        $type = is_string($value) ? FinancialAccountType::tryFrom($value) : null;

        if ($type === null) {
            throw FinanceRefused::because(FinanceRefusal::InvalidType, 'The type is not one of the documented lower-case values.', 'type');
        }

        if (! $type->isSupported()) {
            throw FinanceRefused::because(FinanceRefusal::TypeNotSupported, "The type [{$type->value}] is not supported yet.", 'type');
        }

        return $type;
    }

    /**
     * Null (company-wide) or a ULID folded to upper case.
     *
     * @throws FinanceRefused invalid_branch
     */
    private static function branch(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        try {
            return Input::id($value, 'branch_id');
        } catch (FinanceRefused) {
            throw FinanceRefused::because(FinanceRefusal::InvalidBranch, 'The branch_id is not a 26-character ULID.', 'branch_id');
        }
    }

    /**
     * The bank details a create names, normalised, keyed by request field. A
     * detail on a type that is not `bank` is refused only when it would store
     * a value: a null or blank one stores nothing (AC-12).
     *
     * @param  array<array-key, mixed>  $body
     * @return array<string, ?string>
     *
     * @throws FinanceRefused validation
     */
    private static function bankDetails(array $body, FinancialAccountType $type): array
    {
        $details = [];

        foreach (self::BANK_FIELDS as $field) {
            if (! array_key_exists($field, $body)) {
                continue;
            }

            $details[$field] = self::bankDetail($field, $body[$field]);

            if ($details[$field] !== null && $type !== FinancialAccountType::Bank) {
                throw FinanceRefused::validation($field, "The {$field} is accepted for a bank account only.");
            }
        }

        return $details;
    }

    /**
     * One bank detail: null or blank is null, else trimmed text of the
     * column's width, and `iban` and `swift` upper-cased (AC-12).
     *
     * @throws FinanceRefused validation
     */
    private static function bankDetail(string $field, mixed $value): ?string
    {
        [$max, $upper] = self::BANK_RULES[$field];

        if ($value === null || PostingInput::isBlank($value)) {
            return null;
        }

        $text = Input::text($value, $max, false, $field);

        return $upper && $text !== null ? strtoupper($text) : $text;
    }

    /**
     * The opening fields: `[amount, date, offset account]`, all null when
     * there is no opening (AC-16 to AC-20).
     *
     * An absent key is "no opening", but a key present with null is an
     * invalid amount (Q-4 c, the T-033 rule for an explicit null side). A
     * zero amount is no opening, and a date or offset supplied beside it is
     * refused so the caller is not left believing an entry was posted.
     *
     * @param  array<array-key, mixed>  $body
     * @return array{0: ?BigDecimal, 1: ?string, 2: ?string}
     *
     * @throws FinanceRefused invalid_amount, invalid_date, validation
     */
    private static function opening(array $body): array
    {
        $amount = array_key_exists('opening_balance', $body) ? Money::parse($body['opening_balance'], 'opening_balance') : null;

        if ($amount === null || ! $amount->isPositive()) {
            foreach (['opening_date', 'opening_offset_account_id'] as $field) {
                if (($body[$field] ?? null) !== null) {
                    throw FinanceRefused::validation($field, "The {$field} is accepted only with a positive opening_balance.");
                }
            }

            return [null, null, null];
        }

        $date = Input::date($body['opening_date'] ?? null, 'opening_date');
        $offset = Input::id($body['opening_offset_account_id'] ?? null, 'opening_offset_account_id');

        return [$amount, $date, $offset];
    }
}
