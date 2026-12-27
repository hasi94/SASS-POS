<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Contracts\Finance\PostingRequest;
use Flexipos\Contracts\Finance\PostingService;
use Flexipos\Contracts\Finance\ReversalRequest;
use Flexipos\Finance\Cash\BankTransactionView;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\GetBankTransaction\GetBankTransaction;
use Flexipos\Finance\Features\GetBankTransaction\GetBankTransactionHandler;
use Flexipos\Finance\Features\ListBankTransactions\ListBankTransactions;
use Flexipos\Finance\Features\ListBankTransactions\ListBankTransactionsHandler;
use Flexipos\Finance\Features\PostTransfer\PostTransfer;
use Flexipos\Finance\Features\PostTransfer\PostTransferHandler;
use Flexipos\Finance\Features\ReverseBankTransaction\ReverseBankTransaction;
use Flexipos\Finance\Features\ReverseBankTransaction\ReverseBankTransactionHandler;
use Flexipos\Finance\Features\ReverseJournalEntry\ReverseJournalEntry;
use Flexipos\Finance\Features\ReverseJournalEntry\ReverseJournalEntryHandler;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransfer;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransferHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\BankTransactionSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/*
|--------------------------------------------------------------------------
| QA T-043 - ReverseBankTransaction, the journal guard and corrupt data, written
| from the spec (AC-39 to AC-50, AC-20, AC-33)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/qa-bank-transaction-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    financeEnterTenant();
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 10:00:00.000'));
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * @param  array<array-key, mixed>  $body
 */
function qbrReverse(?string $actor, array $body): BankTransactionView
{
    return app(ReverseBankTransactionHandler::class)->handle(new ReverseBankTransaction($body, $actor));
}

/**
 * @param  array<string, mixed>  $x
 * @param  array<string, mixed>  $body
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function qbrRequest(array $x, array $body, array $over = []): array
{
    return array_merge(['bank_transaction_id' => $body['bank_transaction_id'], 'reversal_date' => '2026-03-20', 'reason' => 'Entered twice'], $over);
}

/**
 * The world with the reversing callers added.
 *
 * @return array<string, mixed>
 */
function qbrWorld(): array
{
    return qbtWorld() + [
        'reverser' => FinanceSeed::actor('qbr-rev', FinancePermissions::CASH_REVERSE),
        'periodRev' => FinanceSeed::actor('qbr-prev', FinancePermissions::CASH_REVERSE, FinancePermissions::PERIODS_POST_ADJUSTMENT),
        'transferer' => FinanceSeed::actor('qbr-xfer', FinancePermissions::CASH_TRANSFER, FinancePermissions::CASH_REVERSE),
    ];
}

/**
 * Replace the lines of an entry with exactly `$lines`, a list of `[line_no, account id, debit, credit]`: corrupt data on purpose.
 *
 * @param  list<array{0: int, 1: string, 2: string, 3: string}>  $lines
 */
function qbrReshape(string $entryId, array $lines): void
{
    $connection = FinanceSeed::connection();
    $connection->table('journal_lines')->where('entry_id', $entryId)->delete();

    foreach ($lines as [$number, $account, $debit, $credit]) {
        $connection->table('journal_lines')->insert([
            'id' => strtoupper((string) Str::ulid()), 'entry_id' => $entryId, 'line_no' => $number, 'account_id' => $account,
            'debit' => $debit, 'credit' => $credit, 'created_at' => FinanceSeed::NOW,
        ]);
    }
}

// ------------------------------------------------------------------ AC-40: every row, both balances

it('reverses each of the eight rows back to the exact balances, with the reversal entry mirroring the original, and replays it (AC-40, AC-41)', function () {
    $x = qbrWorld();
    $connection = FinanceSeed::connection();
    $sum = static function (string $accountId) use ($connection): string {
        $debit = (float) $connection->table('journal_lines')->whereRaw('upper(account_id) = ?', [strtoupper($accountId)])->sum('debit');
        $credit = (float) $connection->table('journal_lines')->whereRaw('upper(account_id) = ?', [strtoupper($accountId)])->sum('credit');

        return number_format($debit - $credit, 4, '.', '');
    };

    foreach (qbtRows() as $label => [, , $account]) {
        $body = qbtRowBody($x, $label, ['amount' => '12.3456']);
        $ledger = (string) $connection->table('financial_accounts')->where('id', $x[$account])->value('account_id');
        $counter = $body['counter_account_id'];
        $before = [qbtBalance($x[$account]), $sum($ledger), $sum($counter)];
        $posted = qbtPost($x['adjuster'], $body);

        $view = qbrReverse($x['reverser'], qbrRequest($x, $body));

        expect([qbtBalance($x[$account]), $sum($ledger), $sum($counter)])->toBe($before, $label)
            ->and($view->status)->toBe('cancelled')
            ->and($view->replayed)->toBeFalse()
            ->and($view->amount)->toBe($posted->amount)
            ->and($view->journalEntryId)->toBe($posted->journalEntryId)
            ->and($view->counterAccountId)->toBe($posted->counterAccountId)
            ->and($view->reversalDate)->toBe('2026-03-20')
            ->and($view->reversalReason)->toBe('Entered twice')
            ->and($view->reversedBy)->toBe($x['reverser']);

        $reversal = (array) $connection->table('journal_entries')->where('reversal_of_id', $posted->journalEntryId)->first();
        $lines = static fn (string $entry): array => $connection->table('journal_lines')->where('entry_id', $entry)->orderBy('line_no')->get()
            ->map(static fn (object $line): array => [strtoupper((string) $line->account_id), number_format((float) $line->debit, 4, '.', ''), number_format((float) $line->credit, 4, '.', '')])->all();

        // The reversal entry has the original's accounts with debit and credit swapped, and is a different entry.
        expect($reversal['id'])->not->toBe($posted->journalEntryId)
            ->and(array_map(static fn (array $line): array => [$line[0], $line[2], $line[1]], $lines($posted->journalEntryId)))->toBe($lines((string) $reversal['id']), $label);

        // Replay: the same date and reason change nothing and answer the same entry; another date or reason is refused.
        $state = cashState();
        $again = qbrReverse($x['reverser'], qbrRequest($x, $body));

        expect($again->replayed)->toBeTrue()
            ->and($again->reversalEntryId)->toBe($view->reversalEntryId)
            ->and(cashState())->toBe($state);

        foreach ([['reason' => 'Another reason'], ['reversal_date' => '2026-03-21'], ['reason' => ' Entered twice ']] as $index => $change) {
            [$outcome] = qbtTry(fn () => qbrReverse($x['reverser'], qbrRequest($x, $body, $change)));

            expect($outcome)->toBe($index === 2 ? 'ok' : 'already_reversed@bank_transaction_id', "{$label} #{$index}");
        }

        expect(cashState())->toBe($state);
    }
});

it('refuses the reversal of money in once the account no longer holds it, to the last unit, and lets money out always return (AC-45)', function () {
    $x = qbrWorld();
    $deposit = qbtBody($x, ['amount' => '30']);
    qbtPost($x['transact'], $deposit);
    // 130.0000 in the account; spend it down to 29.9999.
    qbtPost($x['transact'], qbtBody($x, ['type' => 'withdrawal', 'amount' => '100.0001', 'counter_account_id' => $x['loan']]));

    expect(qbtBalance($x['bank']))->toBe('29.9999');

    $state = cashState();
    [$outcome, $thrown] = qbtTry(fn () => qbrReverse($x['reverser'], qbrRequest($x, $deposit)));

    expect($outcome)->toBe('insufficient_balance@bank_transaction_id');
    Assert::assertInstanceOf(FinanceRefused::class, $thrown);
    expect($thrown->context)->toBe(['balance' => '29.9999', 'amount' => '30.0000', 'financial_account_id' => $x['bank']])
        ->and(cashState())->toBe($state);

    // Exactly the amount: allowed.
    qbtPost($x['transact'], qbtBody($x, ['type' => 'interest', 'amount' => '0.0001', 'counter_account_id' => $x['income']]));

    expect(qbtBalance($x['bank']))->toBe('30.0000')
        ->and(qbrReverse($x['reverser'], qbrRequest($x, $deposit))->status)->toBe('cancelled')
        ->and(qbtBalance($x['bank']))->toBe('0.0000');

    // Money out comes back with no check, whatever the flag: empty account, no overdraft allowed.
    $withdrawal = qbtBody($x, ['type' => 'bank_charge', 'financial_account_id' => $x['bank2'], 'amount' => '40', 'counter_account_id' => $x['expense']]);
    qbtPost($x['transact'], $withdrawal);

    expect(qbtBalance($x['bank2']))->toBe('0.0000')
        ->and(qbrReverse($x['reverser'], qbrRequest($x, $withdrawal))->status)->toBe('cancelled')
        ->and(qbtBalance($x['bank2']))->toBe('40.0000');
});

// ------------------------------------------------------------------ AC-39, AC-42: input, transfer legs, the state order

it('refuses a malformed reversal in the spec\'s order and writes nothing, whatever else is wrong (AC-39)', function () {
    $x = qbrWorld();
    $state = cashState();
    $everything = ['bank_transaction_id' => 'bad', 'reversal_date' => '2026-02-30', 'reason' => '   '];
    $actual = [];
    $expected = [];

    $cases = [
        'unknown key' => [$everything + ['bogus' => 1, 'transfer_id' => 'x'], 'unknown_field@bogus'],
        'id' => [$everything, 'invalid_bank_transaction_id@bank_transaction_id'],
        'date' => [['bank_transaction_id' => strtoupper((string) Str::ulid())] + $everything, 'invalid_date@reversal_date'],
        'reason blank' => [['bank_transaction_id' => strtoupper((string) Str::ulid()), 'reversal_date' => '2026-03-20', 'reason' => '   '], 'reason_required@reason'],
        'reason null' => [['bank_transaction_id' => strtoupper((string) Str::ulid()), 'reversal_date' => '2026-03-20', 'reason' => null], 'reason_required@reason'],
        'reason absent' => [['bank_transaction_id' => strtoupper((string) Str::ulid()), 'reversal_date' => '2026-03-20'], 'reason_required@reason'],
        'reason too long' => [['bank_transaction_id' => strtoupper((string) Str::ulid()), 'reversal_date' => '2026-03-20', 'reason' => str_repeat('r', 501)], 'invalid_reason@reason'],
        'reason with a control character' => [['bank_transaction_id' => strtoupper((string) Str::ulid()), 'reversal_date' => '2026-03-20', 'reason' => "a\x07b"], 'invalid_reason@reason'],
        'date absent' => [['bank_transaction_id' => strtoupper((string) Str::ulid()), 'reason' => 'x'], 'invalid_date@reversal_date'],
        'date with a time' => [['bank_transaction_id' => strtoupper((string) Str::ulid()), 'reversal_date' => '2026-03-20 10:00:00', 'reason' => 'x'], 'invalid_date@reversal_date'],
        'unknown id' => [['bank_transaction_id' => strtoupper((string) Str::ulid()), 'reversal_date' => '2026-03-20', 'reason' => 'x'], 'bank_transaction_not_found@bank_transaction_id'],
    ];

    foreach ($cases as $label => [$body, $outcome]) {
        [$actual[$label]] = qbtTry(fn () => qbrReverse($x['reverser'], $body));
        $expected[$label] = $outcome;
    }

    // A caller without the key is refused before any of it is read.
    foreach (['a view-only caller' => FinanceSeed::actor('qbr-view', FinancePermissions::CASH_VIEW), 'a poster' => $x['adjuster'], 'nobody' => null] as $label => $caller) {
        [$actual[$label]] = qbtTry(fn () => qbrReverse($caller, $everything + ['bogus' => 1]));
        $expected[$label] = 'not_permitted@-';
    }

    expect($actual)->toBe($expected)->and(cashState())->toBe($state);

    // 500 characters (multi-byte) is the limit and is accepted, trimmed.
    $body = qbtBody($x);
    qbtPost($x['transact'], $body);
    $view = qbrReverse($x['reverser'], qbrRequest($x, $body, ['reason' => '  '.str_repeat('é', 500).'  ']));

    expect($view->reversalReason)->toBe(str_repeat('é', 500));
});

it('answers a transfer leg, cancelled or not, with reversal_owned_by_source and the transfer id, ahead of every replay, and keeps the transfer reversible (AC-42, AC-39)', function () {
    $x = qbrWorld();
    $transfer = ['transfer_id' => strtoupper((string) Str::ulid()), 'from_financial_account_id' => $x['bank'], 'to_financial_account_id' => $x['bank2'], 'amount' => '10', 'transfer_date' => '2026-03-15'];
    app(PostTransferHandler::class)->handle(new PostTransfer($transfer, $x['transferer']));
    $legs = FinanceSeed::connection()->table('bank_transactions')->where('transfer_id', $transfer['transfer_id'])->pluck('id')->all();
    $state = cashState();

    expect($legs)->toHaveCount(2);

    foreach ($legs as $leg) {
        [$outcome, $thrown] = qbtTry(fn () => qbrReverse($x['reverser'], ['bank_transaction_id' => strtolower((string) $leg), 'reversal_date' => '2026-03-20', 'reason' => 'x']));

        expect($outcome)->toBe('reversal_owned_by_source@bank_transaction_id');
        Assert::assertInstanceOf(FinanceRefused::class, $thrown);
        expect($thrown->context)->toBe(['transfer_id' => $transfer['transfer_id']]);
    }

    expect(cashState())->toBe($state);

    // Reversed through its own operation, the legs are cancelled with the same date and reason as the request below,
    // and the answer is still owned-by-source, never a replay and never already_reversed.
    app(ReverseTransferHandler::class)->handle(new ReverseTransfer(['transfer_id' => $transfer['transfer_id'], 'reversal_date' => '2026-03-20', 'reason' => 'x'], $x['transferer']));

    foreach ($legs as $leg) {
        expect(FinanceSeed::connection()->table('bank_transactions')->where('id', $leg)->value('status'))->toBe('cancelled')
            ->and(qbtTry(fn () => qbrReverse($x['reverser'], ['bank_transaction_id' => $leg, 'reversal_date' => '2026-03-20', 'reason' => 'x']))[0])->toBe('reversal_owned_by_source@bank_transaction_id');
    }
});

it('judges the state of a reversal in the spec\'s order: account, reconciled, balance, period, then it reverses (AC-39, D-33)', function () {
    $x = qbrWorld();
    $connection = FinanceSeed::connection();
    $deposit = qbtBody($x, ['amount' => '30']);
    qbtPost($x['transact'], $deposit);
    qbtPost($x['transact'], qbtBody($x, ['type' => 'withdrawal', 'amount' => '100.0001', 'counter_account_id' => $x['loan']]));
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][5])->update(['status' => 'closed']);
    $closed = qbrRequest($x, $deposit, ['reversal_date' => '2026-05-10']);
    $id = $deposit['bank_transaction_id'];
    $state = cashState();

    // Every stage has every later stage wrong too.
    $connection->table('financial_accounts')->where('id', $x['bank'])->update(['is_active' => false]);
    $connection->table('bank_transactions')->where('id', $id)->update(['status' => 'reconciled']);

    $actual = [];
    [$actual['inactive account']] = qbtTry(fn () => qbrReverse($x['reverser'], $closed));

    $connection->table('financial_accounts')->where('id', $x['bank'])->update(['is_active' => true]);
    [$actual['reconciled']] = qbtTry(fn () => qbrReverse($x['reverser'], $closed));

    $connection->table('bank_transactions')->where('id', $id)->update(['status' => 'cleared']);
    [$actual['balance']] = qbtTry(fn () => qbrReverse($x['reverser'], $closed));

    $connection->table('financial_accounts')->where('id', $x['bank'])->update(['allow_negative' => true]);
    [$actual['period']] = qbtTry(fn () => qbrReverse($x['reverser'], $closed));

    expect($actual)->toBe([
        'inactive account' => 'financial_account_inactive@bank_transaction_id',
        'reconciled' => 'transaction_reconciled@bank_transaction_id',
        'balance' => 'insufficient_balance@bank_transaction_id',
        'period' => 'period_closed@entry_date',
    ])->and(cashState())->toBe($state)
        ->and($connection->table('bank_transactions')->where('id', $id)->value('status'))->toBe('cleared');

    // A cleared movement is reversible; the movement ends cancelled with the record.
    $view = qbrReverse($x['reverser'], qbrRequest($x, $deposit));

    expect($view->status)->toBe('cancelled')
        ->and($connection->table('bank_transactions')->where('id', $id)->value('status'))->toBe('cancelled');
});

it('refuses a reversal dated before the original, accepts the same day, and a soft-closed period only with the period key (AC-43)', function () {
    $x = qbrWorld();
    $connection = FinanceSeed::connection();
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][4])->update(['status' => 'soft_closed']);
    $body = qbtBody($x);
    qbtPost($x['transact'], $body);
    $state = cashState();

    expect(qbtTry(fn () => qbrReverse($x['reverser'], qbrRequest($x, $body, ['reversal_date' => '2026-03-14'])))[0])->toBe('reversal_before_original@entry_date')
        ->and(qbtTry(fn () => qbrReverse($x['reverser'], qbrRequest($x, $body, ['reversal_date' => '2026-04-10'])))[0])->toBe('period_soft_closed@entry_date')
        ->and(cashState())->toBe($state)
        ->and($connection->table('bank_transactions')->where('id', $body['bank_transaction_id'])->value('status'))->toBe('pending')
        ->and(qbrReverse($x['periodRev'], qbrRequest($x, $body, ['reversal_date' => '2026-04-10']))->reversalDate)->toBe('2026-04-10');

    $same = qbtBody($x);
    qbtPost($x['transact'], $same);

    expect(qbrReverse($x['reverser'], qbrRequest($x, $same, ['reversal_date' => '2026-03-15']))->status)->toBe('cancelled');
});

it('replays a finished reversal after its period closed and its account was deactivated, and never revives the id (AC-29, AC-41)', function () {
    $x = qbrWorld();
    $connection = FinanceSeed::connection();
    $body = qbtBody($x, ['amount' => '5']);
    qbtPost($x['transact'], $body);
    $first = qbrReverse($x['reverser'], qbrRequest($x, $body));

    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][3])->update(['status' => 'closed']);
    $connection->table('financial_accounts')->where('id', $x['bank'])->update(['is_active' => false]);
    $state = cashState();

    $replay = qbrReverse($x['reverser'], qbrRequest($x, $body));

    expect($replay->replayed)->toBeTrue()
        ->and($replay->reversalEntryId)->toBe($first->reversalEntryId)
        ->and(cashState())->toBe($state);

    // The post of the same id answers the cancelled movement, even with the account off and the period closed.
    $post = qbtPost($x['transact'], $body);

    expect($post->status)->toBe('cancelled')->and($post->replayed)->toBeTrue()->and(cashState())->toBe($state);

    // A new id books it again once the world is open.
    $connection->table('financial_accounts')->where('id', $x['bank'])->update(['is_active' => true]);
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][3])->update(['status' => 'open']);

    expect(qbtPost($x['transact'], qbtBody($x, ['amount' => '5']))->status)->toBe('pending');
});

// ------------------------------------------------------------------ AC-49, AC-50: the journal reversal guard

it('refuses the manual journal reversal for every entry a real bank document wrote, still reverses manual, opening and sale entries, and leaves the document\'s own reversal working (AC-49, AC-50)', function () {
    $x = qbrWorld();
    $connection = FinanceSeed::connection();
    $journalReverser = FinanceSeed::actor('qbr-jrev', FinancePermissions::JOURNAL_REVERSE);
    $guard = static fn (string $entryId): array => qbtTry(fn () => app(ReverseJournalEntryHandler::class)->handle(new ReverseJournalEntry($entryId, '2026-03-20', 'mistake', $journalReverser)));
    $entries = [];

    foreach (qbtRows() as $label => $row) {
        $body = qbtRowBody($x, $label);
        $entries[$label] = [qbtPost($x['adjuster'], $body)->journalEntryId, $body['bank_transaction_id']];
    }

    $transfer = ['transfer_id' => strtoupper((string) Str::ulid()), 'from_financial_account_id' => $x['bank'], 'to_financial_account_id' => $x['bank2'], 'amount' => '1', 'transfer_date' => '2026-03-15'];
    app(PostTransferHandler::class)->handle(new PostTransfer($transfer, $x['transferer']));
    $entries['transfer'] = [(string) $connection->table('journal_entries')->where('source_id', $transfer['transfer_id'])->value('id'), $transfer['transfer_id']];

    $state = cashState();

    foreach ($entries as $label => [$entryId, $sourceId]) {
        foreach ([$entryId, strtolower($entryId)] as $spelling) {
            [$outcome, $thrown] = $guard($spelling);

            expect($outcome)->toBe('reversal_owned_by_source@entry_id', $label);
            Assert::assertInstanceOf(FinanceRefused::class, $thrown);
            expect($thrown->context)->toBe(['source_type' => 'bank_transaction', 'source_id' => strtoupper($sourceId)], $label);

            if ($label !== 'transfer') {
                expect(strtolower($thrown->getMessage()))->not->toContain('transfer');
            }
        }
    }

    expect(cashState())->toBe($state);

    foreach ($entries as [$entryId]) {
        expect($connection->table('journal_entries')->where('id', $entryId)->value('status'))->toBe('posted');
    }

    // Other sources stay reversible through the journal path.
    foreach (['manual', 'opening', 'sale'] as $source) {
        $posted = $connection->transaction(fn () => app(PostingService::class)->post(PostingRequest::fromArray([
            'source_type' => $source, 'source_id' => $source === 'manual' ? null : strtoupper((string) Str::ulid()), 'source_purpose' => $source === 'manual' ? null : 'deposit',
            'entry_date' => '2026-03-15', 'description' => 'QA',
            'lines' => [['account_id' => $x['capital'], 'debit' => '1', 'credit' => '0'], ['account_id' => $x['income'], 'debit' => '0', 'credit' => '1']],
        ], $x['adjuster'])));

        expect($guard($posted->id)[0])->toBe('ok', $source)
            ->and($connection->table('journal_entries')->where('id', $posted->id)->value('status'))->toBe('reversed');
    }

    // The documents' own reversal still works for what the guard refused.
    foreach (array_slice($entries, 0, 8, true) as $label => [, $id]) {
        expect(qbrReverse($x['reverser'], ['bank_transaction_id' => $id, 'reversal_date' => '2026-03-20', 'reason' => 'x'])->status)->toBe('cancelled', $label);
    }
});

it('catches a movement up when its entry was reversed through the posting contract, and never twice (AC-47)', function () {
    $x = qbrWorld();
    $connection = FinanceSeed::connection();
    $body = qbtBody($x, ['amount' => '30']);
    $posted = qbtPost($x['transact'], $body);
    qbtPost($x['transact'], qbtBody($x, ['type' => 'withdrawal', 'amount' => '120', 'counter_account_id' => $x['loan']]));

    // The contract reverses the deposit's entry directly: the balance falls by 30 to -20.0000 relative to the withdrawal.
    $connection->transaction(fn () => app(PostingService::class)->reverse(new ReversalRequest($posted->journalEntryId, '2026-03-20', 'Entered twice', $x['reverser'])));
    $balance = qbtBalance($x['bank']);
    $entries = $connection->table('journal_entries')->count();

    // Another reason is the posting service's refusal, unchanged.
    expect(explode('@', qbtTry(fn () => qbrReverse($x['reverser'], qbrRequest($x, $body, ['reason' => 'Another'])))[0])[0])->toBe('already_reversed')
        ->and($connection->table('bank_transactions')->where('id', $body['bank_transaction_id'])->value('status'))->toBe('pending');

    // The same date and reason: the movement catches up, no second entry, no balance check on an account that may not go negative.
    $view = qbrReverse($x['reverser'], qbrRequest($x, $body));

    expect($view->status)->toBe('cancelled')
        ->and($connection->table('journal_entries')->count())->toBe($entries)
        ->and(qbtBalance($x['bank']))->toBe($balance)
        ->and($connection->table('audit_logs')->where('action', 'bank_transaction_reversed')->count())->toBe(1)
        ->and(qbrReverse($x['reverser'], qbrRequest($x, $body))->replayed)->toBeTrue()
        ->and($connection->table('audit_logs')->where('action', 'bank_transaction_reversed')->count())->toBe(1);
});

// ------------------------------------------------------------------ AC-20, AC-33: corrupt data is an error, never a refusal

it('treats an entry that is not a debit then a credit on two different accounts, numbered 1 and 2, as corrupt data on every read of it (AC-20)', function () {
    $x = qbrWorld();
    $connection = FinanceSeed::connection();
    $ledger = (string) $connection->table('financial_accounts')->where('id', $x['bank'])->value('account_id');
    $counter = $x['capital'];

    $shapes = [
        'one line' => [[1, $ledger, '5.0000', '0.0000']],
        'three lines' => [[1, $ledger, '5.0000', '0.0000'], [2, $counter, '0.0000', '3.0000'], [3, $counter, '0.0000', '2.0000']],
        'numbered 1 and 3' => [[1, $ledger, '5.0000', '0.0000'], [3, $counter, '0.0000', '5.0000']],
        'numbered 2 and 3' => [[2, $ledger, '5.0000', '0.0000'], [3, $counter, '0.0000', '5.0000']],
        'credit then debit' => [[1, $counter, '0.0000', '5.0000'], [2, $ledger, '5.0000', '0.0000']],
        'two debits' => [[1, $ledger, '5.0000', '0.0000'], [2, $counter, '5.0000', '0.0000']],
        'two credits' => [[1, $ledger, '0.0000', '5.0000'], [2, $counter, '0.0000', '5.0000']],
        'one account twice' => [[1, $ledger, '5.0000', '0.0000'], [2, $ledger, '0.0000', '5.0000']],
        'a both-sided line' => [[1, $ledger, '5.0000', '5.0000'], [2, $counter, '0.0000', '5.0000']],
        'a both-sided second line' => [[1, $ledger, '5.0000', '0.0000'], [2, $counter, '5.0000', '5.0000']],
        'a zero second line' => [[1, $ledger, '5.0000', '0.0000'], [2, $counter, '0.0000', '0.0000']],
        'a zero first line' => [[1, $ledger, '0.0000', '0.0000'], [2, $counter, '0.0000', '5.0000']],
        'a zero line' => [[1, $ledger, '0.0000', '0.0000'], [2, $counter, '0.0000', '0.0000']],
        'no lines' => [],
    ];

    $i = 0;

    foreach ($shapes as $label => $lines) {
        $i++;
        $movement = BankTransactionSeed::movement($x['w']['periods'][3], $x['bank'], $counter, 'deposit', '5.0000');
        qbrReshape($movement['entry'], $lines);
        $state = cashState();

        $reads = [
            'get' => fn () => app(GetBankTransactionHandler::class)->handle(new GetBankTransaction($movement['id'], FinanceSeed::actor('qbr-v'.$i, FinancePermissions::CASH_VIEW))),
            'reverse' => fn () => qbrReverse($x['reverser'], ['bank_transaction_id' => $movement['id'], 'reversal_date' => '2026-03-20', 'reason' => 'x']),
            'replay' => fn () => qbtPost($x['transact'], qbtBody($x, ['bank_transaction_id' => $movement['id'], 'amount' => '5'])),
        ];

        foreach ($reads as $name => $read) {
            $thrown = null;

            try {
                $read();
            } catch (Throwable $caught) {
                $thrown = $caught;
            }

            Assert::assertInstanceOf(RuntimeException::class, $thrown, "{$label} / {$name} must raise an error");
            Assert::assertNotInstanceOf(FinanceRefused::class, $thrown, "{$label} / {$name} must not be a refusal");
            Assert::assertNotInstanceOf(PostingRefused::class, $thrown, "{$label} / {$name} must not be a refusal");
        }

        expect(cashState())->toBe($state, $label)
            ->and($connection->table('bank_transactions')->where('id', $movement['id'])->value('status'))->toBe('pending');

        // A page never reads lines: the list still shows the row.
        $page = app(ListBankTransactionsHandler::class)->handle(new ListBankTransactions($x['bank'], ['type' => 'deposit'], 200, null, null, FinanceSeed::actor('qbr-l'.$i, FinancePermissions::CASH_VIEW)));

        expect(array_map(static fn ($row): string => $row->bankTransactionId, $page->rows))->toContain($movement['id']);
    }
});

it('raises an error, not a replay or a conflict, for an entry under the key with no movement, for both answers of the posting service (AC-33)', function () {
    $x = qbrWorld();
    $connection = FinanceSeed::connection();
    $id = strtoupper((string) Str::ulid());
    $connection->transaction(fn () => app(PostingService::class)->post(PostingRequest::fromArray([
        'source_type' => 'bank_transaction', 'source_id' => $id, 'source_purpose' => 'deposit', 'entry_date' => '2026-03-15',
        'lines' => [['account_id' => $x['w']['bank'], 'debit' => '5', 'credit' => '0'], ['account_id' => $x['capital'], 'debit' => '0', 'credit' => '5']],
    ], $x['transact'])));
    $state = cashState();

    foreach (['5', '6'] as $amount) {
        $thrown = null;

        try {
            qbtPost($x['transact'], qbtBody($x, ['bank_transaction_id' => $id, 'amount' => $amount]));
        } catch (Throwable $caught) {
            $thrown = $caught;
        }

        Assert::assertInstanceOf(RuntimeException::class, $thrown, "amount {$amount}");
        Assert::assertNotInstanceOf(FinanceRefused::class, $thrown);
        Assert::assertNotInstanceOf(PostingRefused::class, $thrown);
    }

    expect(cashState())->toBe($state)
        ->and($connection->table('bank_transactions')->count())->toBe(0)
        ->and($connection->transactionLevel())->toBe(0);
});
