<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

use Flexipos\Finance\Cash\BodyKeys;
use Flexipos\Finance\Cash\Money;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Journal\PostingInput;
use Flexipos\Finance\Support\Input;
use Flexipos\Finance\Support\Limits;
use LogicException;

/**
 * The pure checks of recording, deciding, paying and reversing an expense, in
 * request order (T-046 plan Rulings 3, 6, 7, 9 and 10; AC-11 to AC-19, AC-26 to
 * AC-28, AC-32, AC-33, AC-48, D-23).
 *
 * Nothing here touches a database, so a refusal from this class has issued no
 * statement. **Order is the contract** (D-23): unknown keys first, then the
 * fields in the order each method names, and a body with two wrong fields is
 * refused on the earlier one.
 *
 * - **Record** (AC-19): `expense_id`, `category_id` (its shape), `branch_id`
 *   (its presence, then its shape), `expense_date`, `amount` (its shape, then
 *   its zero check, in one step), `reference`, `description`.
 * - **Decide** (AC-31): `expense_id`, and for a rejection or a cancellation the
 *   `reason`.
 * - **Pay** (AC-33): `expense_payment_id`, `expense_id`, `financial_account_id`,
 *   `payment_date`, `reference`.
 * - **Reverse** (AC-48): `expense_payment_id`, `reversal_date`, `reason`.
 *
 * Regular expressions here and in {@see Input} end with `\z`, never `$`, so a
 * trailing newline is not forgiven.
 */
final class ExpenseInput
{
    /** The three decisions {@see self::forDecision()} knows. */
    public const APPROVE = 'approve';

    public const REJECT = 'reject';

    public const CANCEL = 'cancel';

    /** The keys a record accepts (AC-18). No attachment, tax, supplier or line is built. */
    private const RECORD_KEYS = ['expense_id', 'category_id', 'branch_id', 'expense_date', 'amount', 'reference', 'description'];

    /** The keys a pay accepts (AC-32): never an amount, a method, a description or a branch. */
    private const PAY_KEYS = ['expense_payment_id', 'expense_id', 'financial_account_id', 'payment_date', 'reference'];

    /** The keys a reversal accepts (AC-48). */
    private const REVERSE_KEYS = ['expense_payment_id', 'reversal_date', 'reason'];

    private function __construct() {}

    /**
     * @param  array<array-key, mixed>  $body
     *
     * @throws FinanceRefused
     */
    public static function forRecord(array $body): ExpenseDraft
    {
        BodyKeys::only($body, self::RECORD_KEYS);

        $expenseId = self::expenseId($body['expense_id'] ?? null);
        $categoryId = self::categoryId($body['category_id'] ?? null);
        $branchId = self::branchId($body);
        $date = Input::date($body['expense_date'] ?? null, 'expense_date');
        $amount = Money::parse($body['amount'] ?? null, 'amount');

        if (! $amount->isPositive()) {
            throw FinanceRefused::because(FinanceRefusal::AmountNotPositive, 'The amount must be greater than zero.', 'amount');
        }

        $reference = self::optionalText($body['reference'] ?? null, Limits::REFERENCE, 'reference');
        $description = (string) Input::text($body['description'] ?? null, Limits::DESCRIPTION, true, 'description');

        return new ExpenseDraft($expenseId, $categoryId, $branchId, $date, $amount, $reference, $description);
    }

    /**
     * An approval takes the expense id alone; a rejection and a cancellation
     * take it and a reason.
     *
     * @param  string  $kind  one of {@see self::APPROVE}, {@see self::REJECT} and {@see self::CANCEL}
     * @param  array<array-key, mixed>  $body
     *
     * @throws FinanceRefused
     * @throws LogicException for a kind this class does not know
     */
    public static function forDecision(string $kind, array $body): DecisionDraft
    {
        $keys = match ($kind) {
            self::APPROVE => ['expense_id'],
            self::REJECT, self::CANCEL => ['expense_id', 'reason'],
            default => throw new LogicException("[{$kind}] is not a decision."),
        };

        BodyKeys::only($body, $keys);

        $expenseId = self::expenseId($body['expense_id'] ?? null);
        $reason = $kind === self::APPROVE ? null : self::reason($body['reason'] ?? null, 'A '.$kind.' needs a reason.');

        return new DecisionDraft($expenseId, $reason);
    }

    /**
     * @param  array<array-key, mixed>  $body
     *
     * @throws FinanceRefused
     */
    public static function forPay(array $body): PaymentDraft
    {
        BodyKeys::only($body, self::PAY_KEYS);

        $paymentId = self::paymentId($body['expense_payment_id'] ?? null);
        $expenseId = self::expenseId($body['expense_id'] ?? null);
        $accountId = Input::id($body['financial_account_id'] ?? null, 'financial_account_id');
        $date = Input::date($body['payment_date'] ?? null, 'payment_date');
        $reference = self::optionalText($body['reference'] ?? null, Limits::REFERENCE, 'reference');

        return new PaymentDraft($paymentId, $expenseId, $accountId, $date, $reference);
    }

    /**
     * @param  array<array-key, mixed>  $body
     *
     * @throws FinanceRefused
     */
    public static function forReverse(array $body): PaymentReversalDraft
    {
        BodyKeys::only($body, self::REVERSE_KEYS);

        $paymentId = self::paymentId($body['expense_payment_id'] ?? null);
        $date = Input::date($body['reversal_date'] ?? null, 'reversal_date');
        $reason = self::reason($body['reason'] ?? null, 'A reversal needs a reason.');

        return new PaymentReversalDraft($paymentId, $date, $reason);
    }

    /**
     * An expense id, folded to upper case (AC-12). Also what a read slice asks
     * of the id it is given.
     *
     * @throws FinanceRefused invalid_expense_id
     */
    public static function expenseId(mixed $value): string
    {
        try {
            return Input::id($value, 'expense_id');
        } catch (FinanceRefused) {
            throw FinanceRefused::because(
                FinanceRefusal::InvalidExpenseId,
                'The expense_id is not a 26-character ULID.',
                'expense_id',
            );
        }
    }

    /**
     * An expense payment id, folded to upper case (AC-32, AC-48).
     *
     * @throws FinanceRefused invalid_expense_payment_id
     */
    public static function paymentId(mixed $value): string
    {
        try {
            return Input::id($value, 'expense_payment_id');
        } catch (FinanceRefused) {
            throw FinanceRefused::because(
                FinanceRefusal::InvalidExpensePaymentId,
                'The expense_payment_id is not a 26-character ULID.',
                'expense_payment_id',
            );
        }
    }

    /**
     * A category id, folded to upper case; a malformed one is `validation`
     * naming `category_id` (AC-6, AC-13, D-33).
     *
     * @throws FinanceRefused validation
     */
    public static function categoryId(mixed $value): string
    {
        return Input::id($value, 'category_id');
    }

    /**
     * The branch of a record: absent or null is `validation` (every expense
     * belongs to a branch, D-21), a value that is not a ULID is
     * `invalid_branch` (AC-14).
     *
     * @param  array<array-key, mixed>  $body
     *
     * @throws FinanceRefused validation, invalid_branch
     */
    private static function branchId(array $body): string
    {
        $value = $body['branch_id'] ?? null;

        if ($value === null) {
            throw FinanceRefused::validation('branch_id', 'The branch_id is required: every expense belongs to a branch.');
        }

        try {
            return Input::id($value, 'branch_id');
        } catch (FinanceRefused) {
            throw FinanceRefused::because(FinanceRefusal::InvalidBranch, 'The branch_id is not a 26-character ULID.', 'branch_id');
        }
    }

    /**
     * Null, or trimmed text of 1 to `$max` characters. A value made only of
     * whitespace is null; a control character anywhere is still refused
     * (AC-17).
     *
     * @throws FinanceRefused validation
     */
    private static function optionalText(mixed $value, int $max, string $field): ?string
    {
        if ($value === null || PostingInput::isBlank($value)) {
            return null;
        }

        return Input::text($value, $max, false, $field);
    }

    /**
     * A reason (AC-26, AC-27, AC-48): missing, null or blank is
     * `reason_required`; over 500 characters, a control character or a value
     * that is not a string is `invalid_reason`.
     *
     * @throws FinanceRefused reason_required, invalid_reason
     */
    private static function reason(mixed $value, string $missing): string
    {
        if ($value === null || PostingInput::isBlank($value)) {
            throw FinanceRefused::because(FinanceRefusal::ReasonRequired, $missing, 'reason');
        }

        try {
            return (string) Input::text($value, Limits::REASON, true, 'reason');
        } catch (FinanceRefused $refused) {
            throw FinanceRefused::because(FinanceRefusal::InvalidReason, $refused->getMessage(), 'reason');
        }
    }
}
