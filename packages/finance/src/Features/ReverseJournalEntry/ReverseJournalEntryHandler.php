<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ReverseJournalEntry;

use Flexipos\Contracts\Finance\JournalSourceType;
use Flexipos\Contracts\Finance\PostedEntry;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Contracts\Finance\PostingService;
use Flexipos\Contracts\Finance\ReversalRequest;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Journal\JournalRows;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\TenantConnection;
use LogicException;

/**
 * Reverse a posted journal entry by hand (T-033 Ruling 12, AC-70, AC-73).
 *
 * Needs `finance.journal.reverse`, checked first, before any read of the
 * entry and before a transaction opens. A document module reversing its own
 * entry calls `PostingService::reverse` directly and needs no key (D-10, AC-58);
 * only this human path does. The refusal for a missing key is a
 * {@see FinanceRefused}; every other refusal is the service's
 * {@see PostingRefused}, unchanged. The actor is the authenticated employee.
 *
 * **An entry a bank document owns is refused** (T-042 plan Q-1, step E4; T-043
 * AC-49, D-13): when the entry's `source_type` is `bank_transaction`, whatever
 * its purpose (`transfer` or any of the seven single-account types), reversing it
 * here would reverse the ledger while the movement stayed `pending` and its
 * document still read as posted, wrong for good. It is refused
 * `reversal_owned_by_source`, before any transaction opens; a transfer is reversed
 * through `ReverseTransfer` and a bank transaction through `ReverseBankTransaction`,
 * which flip the movements with the entry. An entry whose `source_type` is
 * `expense_payment` is refused the same way (T-046 AC-70): the expense payment
 * owns it, and `ReverseExpensePayment` flips the payment, the movement and the
 * expense with the entry. The message is neutral for every
 * purpose and source; the code, the field and the context are the contract.
 * The look-up is a plain read of an immutable column, made after the permission
 * check so a caller without the key learns nothing about whose entry this is. An
 * id that names no entry, or is not an id, falls through to the service
 * unchanged. `opening` entries stay reversible here (T-042 AC-23).
 *
 * Opens its own transaction, with one retry for an engine deadlock
 * (`attempts: 2`).
 */
final class ReverseJournalEntryHandler
{
    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly PostingService $service,
        private readonly JournalRows $entries,
    ) {}

    /**
     * @throws FinanceRefused not_permitted
     * @throws PostingRefused
     */
    public function handle(ReverseJournalEntry $command): PostedEntry
    {
        $this->authorize->require($command->actorId, FinancePermissions::JOURNAL_REVERSE);

        $actorId = $command->actorId ?? throw new LogicException('Authorization passed for a null actor.');

        $this->refuseTransferEntry($command->entryId);

        $request = new ReversalRequest($command->entryId, $command->entryDate, $command->reason, $actorId);

        return $this->tenant->get()->transaction(fn (): PostedEntry => $this->service->reverse($request), 2);
    }

    /**
     * @throws FinanceRefused reversal_owned_by_source
     */
    private function refuseTransferEntry(mixed $entryId): void
    {
        if (! is_string($entryId) || preg_match('/\A[0-9A-Za-z]{26}\z/', $entryId) !== 1) {
            return;
        }

        $entry = $this->entries->entryByIdUnlocked(strtoupper($entryId));

        if ($entry === null || ($entry->source_type !== JournalSourceType::BankTransaction->value && $entry->source_type !== JournalSourceType::ExpensePayment->value)) {
            return;
        }

        throw FinanceRefused::because(
            FinanceRefusal::ReversalOwnedBySource,
            'The entry belongs to a document, which is reversed only through that document\'s own operation.',
            'entry_id',
            ['source_type' => (string) $entry->source_type, 'source_id' => (string) $entry->source_id],
        );
    }
}
