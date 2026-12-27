<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Journal\PostingInput;
use Flexipos\Finance\Support\Input;
use Flexipos\Finance\Support\Limits;
use LogicException;

/**
 * The pure checks of a bank transaction and of its reversal, in request order
 * (T-043 plan Rulings 5 and 6; AC-2, AC-5 to AC-13, AC-39).
 *
 * Nothing here touches a database, so a refusal from this class has issued no
 * statement. **Order is the contract** (AC-13, D-21, D-29): unknown keys, then
 * `bank_transaction_id`, `financial_account_id` and `type` ({@see self::head()}),
 * and only then, after the handler has checked the adjust key when the type is an
 * adjustment, `direction`, `amount` (its shape, then its zero check, one step),
 * `transaction_date`, `counter_account_id`, `reference` and `description`
 * ({@see self::rest()}). A body with two wrong fields is refused on the earlier
 * one. Splitting the work in two is what lets the adjust key stand between them.
 */
final class BankTransactionInput
{
    /** The keys a post accepts (AC-12). */
    private const POST_KEYS = [
        'bank_transaction_id', 'financial_account_id', 'type', 'direction', 'amount', 'transaction_date',
        'counter_account_id', 'reference', 'description',
    ];

    /** The keys a reversal accepts (AC-39). */
    private const REVERSE_KEYS = ['bank_transaction_id', 'reversal_date', 'reason'];

    private function __construct() {}

    /**
     * Unknown keys, the transaction id, the financial account and the type.
     *
     * @param  array<array-key, mixed>  $body
     *
     * @throws FinanceRefused
     */
    public static function head(array $body): BankTransactionHead
    {
        BodyKeys::only($body, self::POST_KEYS);

        $id = self::id($body['bank_transaction_id'] ?? null);
        $accountId = Input::id($body['financial_account_id'] ?? null, 'financial_account_id');
        $type = self::type($body['type'] ?? null);

        return new BankTransactionHead($id, $accountId, $type);
    }

    /**
     * Everything after the type, in order. The body's keys were checked by
     * {@see self::head()}.
     *
     * @param  array<array-key, mixed>  $body
     *
     * @throws FinanceRefused
     */
    public static function rest(BankTransactionHead $head, array $body): BankTransactionDraft
    {
        $direction = self::direction($head->type, $body);

        $amount = Money::parse($body['amount'] ?? null, 'amount');

        if (! $amount->isPositive()) {
            throw FinanceRefused::because(FinanceRefusal::AmountNotPositive, 'The amount must be greater than zero.', 'amount');
        }

        $date = Input::date($body['transaction_date'] ?? null, 'transaction_date');
        $counterId = Input::id($body['counter_account_id'] ?? null, 'counter_account_id');
        $reference = self::optionalText($body['reference'] ?? null, Limits::REFERENCE, 'reference');
        $description = self::optionalText($body['description'] ?? null, Limits::DESCRIPTION, 'description');

        if ($head->type === BankTransactionType::Adjustment && $description === null) {
            throw FinanceRefused::validation('description', 'An adjustment needs a description that states its reason.');
        }

        return new BankTransactionDraft(
            $head->bankTransactionId,
            $head->financialAccountId,
            $head->type,
            $direction,
            $amount,
            $date,
            $counterId,
            $reference,
            $description,
        );
    }

    /**
     * @param  array<array-key, mixed>  $body
     *
     * @throws FinanceRefused
     */
    public static function forReverse(array $body): BankTransactionReversalDraft
    {
        BodyKeys::only($body, self::REVERSE_KEYS);

        $id = self::id($body['bank_transaction_id'] ?? null);
        $date = Input::date($body['reversal_date'] ?? null, 'reversal_date');
        $reason = self::reason($body['reason'] ?? null);

        return new BankTransactionReversalDraft($id, $date, $reason);
    }

    /**
     * A bank transaction id, folded to upper case (AC-7). Also what a read
     * slice asks of the id it is given.
     *
     * @throws FinanceRefused invalid_bank_transaction_id
     */
    public static function id(mixed $value): string
    {
        try {
            return Input::id($value, 'bank_transaction_id');
        } catch (FinanceRefused) {
            throw FinanceRefused::because(
                FinanceRefusal::InvalidBankTransactionId,
                'The bank_transaction_id is not a 26-character ULID.',
                'bank_transaction_id',
            );
        }
    }

    /**
     * The type, exactly (AC-2): never trimmed, never case-folded. The two
     * transfer types are documented but written only by the transfer slices.
     *
     * @throws FinanceRefused invalid_transaction_type, transaction_type_not_supported
     */
    public static function type(mixed $value): BankTransactionType
    {
        $type = is_string($value) ? BankTransactionType::tryFrom($value) : null;

        if ($type === null) {
            throw FinanceRefused::because(
                FinanceRefusal::InvalidTransactionType,
                'The type is not one of the accepted transaction types.',
                'type',
            );
        }

        if (! $type->isPostable()) {
            throw FinanceRefused::because(
                FinanceRefusal::TransactionTypeNotSupported,
                'This movement type is written only by its own document\'s operation.',
                'type',
            );
        }

        return $type;
    }

    /**
     * An adjustment names its direction, exactly `in` or `out` (AC-5); every
     * other type has its own, and a `direction` key on one is refused, never
     * ignored (a present key counts even when it is null).
     *
     * @param  array<array-key, mixed>  $body
     *
     * @throws FinanceRefused invalid_direction, validation
     */
    private static function direction(BankTransactionType $type, array $body): MovementDirection
    {
        if ($type === BankTransactionType::Adjustment) {
            $value = $body['direction'] ?? null;
            $direction = is_string($value) ? MovementDirection::tryFrom($value) : null;

            if ($direction === null) {
                throw FinanceRefused::because(
                    FinanceRefusal::InvalidDirection,
                    'The direction of an adjustment must be exactly "in" or "out".',
                    'direction',
                );
            }

            return $direction;
        }

        if (array_key_exists('direction', $body)) {
            throw FinanceRefused::validation('direction', 'The direction is set by the type; only an adjustment takes one.');
        }

        return $type->direction() ?? throw new LogicException("[{$type->value}] has no fixed direction.");
    }

    /**
     * Null, or trimmed text of 1 to `$max` characters. A value made only of
     * whitespace is null; a control character anywhere is still refused
     * (AC-11).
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
     * A reason (AC-39): missing, null or blank is `reason_required`; over 500
     * characters, a control character or a value that is not a string is
     * `invalid_reason`.
     *
     * @throws FinanceRefused reason_required, invalid_reason
     */
    private static function reason(mixed $value): string
    {
        if ($value === null || PostingInput::isBlank($value)) {
            throw FinanceRefused::because(FinanceRefusal::ReasonRequired, 'A reversal needs a reason.', 'reason');
        }

        try {
            return (string) Input::text($value, Limits::REASON, true, 'reason');
        } catch (FinanceRefused $refused) {
            throw FinanceRefused::because(FinanceRefusal::InvalidReason, $refused->getMessage(), 'reason');
        }
    }
}
