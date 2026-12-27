<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Journal\PostingInput;
use Flexipos\Finance\Support\Input;
use Flexipos\Finance\Support\Limits;

/**
 * The pure checks of a transfer and of a transfer reversal, in request order
 * (T-042 plan Rulings 7 and 8 step 3; AC-39 to AC-44, AC-61).
 *
 * Nothing here touches a database, so a refusal from this class has issued
 * no statement. **Order is the contract** (D-21): unknown keys first, then
 * `transfer_id`, the two accounts, the amount, the date, `reference` and
 * `description`; only when every one of those is well formed does the amount
 * have to be positive (`amount_not_positive`), and only then must the two
 * accounts differ (`same_account`). A body with two wrong fields is refused
 * on the earlier one.
 */
final class TransferInput
{
    /** The keys a transfer accepts (AC-44). */
    private const POST_KEYS = [
        'transfer_id', 'from_financial_account_id', 'to_financial_account_id', 'amount', 'transfer_date', 'reference',
        'description',
    ];

    /** The keys a reversal accepts (AC-61). */
    private const REVERSE_KEYS = ['transfer_id', 'reversal_date', 'reason'];

    private function __construct() {}

    /**
     * @param  array<array-key, mixed>  $body
     *
     * @throws FinanceRefused
     */
    public static function forPost(array $body): TransferDraft
    {
        BodyKeys::only($body, self::POST_KEYS);

        $transferId = self::id($body['transfer_id'] ?? null);
        $from = Input::id($body['from_financial_account_id'] ?? null, 'from_financial_account_id');
        $to = Input::id($body['to_financial_account_id'] ?? null, 'to_financial_account_id');
        $amount = Money::parse($body['amount'] ?? null, 'amount');
        $date = Input::date($body['transfer_date'] ?? null, 'transfer_date');
        $reference = self::optionalText($body['reference'] ?? null, Limits::REFERENCE, 'reference');
        $description = self::optionalText($body['description'] ?? null, Limits::DESCRIPTION, 'description');

        if (! $amount->isPositive()) {
            throw FinanceRefused::because(FinanceRefusal::AmountNotPositive, 'The amount must be greater than zero.', 'amount');
        }

        if ($from === $to) {
            throw FinanceRefused::because(
                FinanceRefusal::SameAccount,
                'The source and the destination are the same financial account.',
                'to_financial_account_id',
            );
        }

        return new TransferDraft($transferId, $from, $to, $amount, $date, $reference, $description);
    }

    /**
     * @param  array<array-key, mixed>  $body
     *
     * @throws FinanceRefused
     */
    public static function forReverse(array $body): ReversalDraft
    {
        BodyKeys::only($body, self::REVERSE_KEYS);

        $transferId = self::id($body['transfer_id'] ?? null);
        $date = Input::date($body['reversal_date'] ?? null, 'reversal_date');
        $reason = self::reason($body['reason'] ?? null);

        return new ReversalDraft($transferId, $date, $reason);
    }

    /**
     * A transfer id, folded to upper case (AC-39). Also what a read slice
     * asks of the id it is given.
     *
     * @throws FinanceRefused invalid_transfer_id
     */
    public static function id(mixed $value): string
    {
        try {
            return Input::id($value, 'transfer_id');
        } catch (FinanceRefused) {
            throw FinanceRefused::because(FinanceRefusal::InvalidTransferId, 'The transfer_id is not a 26-character ULID.', 'transfer_id');
        }
    }

    /**
     * Null, or trimmed text of 1 to `$max` characters. A value made only of
     * whitespace is null; a control character anywhere is still refused
     * (AC-43).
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
     * A reason (AC-61): missing, null or blank is `reason_required`; over
     * 500 characters, a control character or a value that is not a string is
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
