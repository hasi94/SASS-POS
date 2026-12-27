<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\PostBankTransaction;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Finance\AccountRefusal;
use Flexipos\Contracts\Finance\AccountRefused;
use Flexipos\Contracts\Finance\FinancialAccounts;
use Flexipos\Contracts\Finance\PeriodRefusal;
use Flexipos\Contracts\Finance\PostingLine;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Contracts\Finance\PostingRequest;
use Flexipos\Contracts\Finance\PostingService;
use Flexipos\Finance\Cash\BankTransactionRows;
use Flexipos\Finance\Cash\BankTransactionView;
use Flexipos\Finance\Cash\BankTransactionWriter;
use Flexipos\Finance\Cash\FinancialAccountRows;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\DeleteFinancialAccount\DeleteFinancialAccount;
use Flexipos\Finance\Features\DeleteFinancialAccount\DeleteFinancialAccountHandler;
use Flexipos\Finance\Features\GetTransfer\GetTransfer;
use Flexipos\Finance\Features\GetTransfer\GetTransferHandler;
use Flexipos\Finance\Features\ListTransfers\ListTransfers;
use Flexipos\Finance\Features\ListTransfers\ListTransfersHandler;
use Flexipos\Finance\Features\PostBankTransaction\PostBankTransaction;
use Flexipos\Finance\Features\PostBankTransaction\PostBankTransactionHandler;
use Flexipos\Finance\Features\PostTransfer\PostTransfer;
use Flexipos\Finance\Features\PostTransfer\PostTransferHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Finance\Tests\Support\BankTransactionSeed;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceRefusals;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/*
|--------------------------------------------------------------------------
| T-043 plan step C1 - PostBankTransaction (AC-3, AC-4, AC-13 to AC-37 except
| [ENGINE], AC-56, AC-58 to AC-61, and the construction of plan Ruling 7 on the
| stand-in)
|--------------------------------------------------------------------------
|
| The handler owns the transaction: every call is made outside one. The bank
| account holds 100.0000 in the ledger before each test on January 10th and the
| till holds 50.0000; the petty cash box holds nothing. `cashWorld()` is called
| once per test.
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/cash-fixture.php';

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

/** The lowest and highest ULIDs the framework accepts: any generated account id sorts between them. */
const PBT_LOW = '00000000000000000000000001';
const PBT_HIGH = '7ZZZZZZZZZZZZZZZZZZZZZZZZZ';

/** A description of more than 15 characters with a slash and a quote, never to be found anywhere it must not be. */
const PBT_SENTINEL = "SENTINEL-PAYEE/0043'q";

/**
 * @param  array<array-key, mixed>  $body
 */
function pbtPost(?string $actor, array $body): BankTransactionView
{
    return app(PostBankTransactionHandler::class)->handle(new PostBankTransaction($body, $actor));
}

/**
 * The bank account (100.0000, company-wide), the till (50.0000, branch-scoped), an empty petty cash box, the counter
 * ledger accounts of every kind the type table names, and the callers.
 *
 * @return array<string, mixed>
 */
function pbtWorld(): array
{
    $w = cashWorld();
    $branch = strtoupper(AccessSeed::branch());

    CashSeed::entry($w['periods'][1], '2026-01-10', [[$w['bank'], '100.0000', '0.0000'], [$w['equity'], '0.0000', '100.0000']]);
    CashSeed::entry($w['periods'][1], '2026-01-10', [[$w['cash'], '50.0000', '0.0000'], [$w['equity'], '0.0000', '50.0000']]);

    $pettyLedger = FinanceSeed::account('1012', ['subtype' => 'cash']);

    return [
        'w' => $w,
        'branch' => $branch,
        'bank' => CashSeed::financialAccount($w['bank'], ['code' => 'BANK', 'type' => 'bank']),
        'till' => CashSeed::financialAccount($w['cash'], ['code' => 'TILL', 'branch_id' => $branch]),
        'petty' => CashSeed::financialAccount($pettyLedger, ['code' => 'PETTY', 'type' => 'petty_cash']),
        'pettyLedger' => $pettyLedger,
        'capital' => $w['equity'],
        'loan' => FinanceSeed::account('2500', ['type' => 'liability', 'normal_balance' => 'credit', 'subtype' => 'long_term_liability']),
        'income' => FinanceSeed::account('4100', ['type' => 'revenue', 'normal_balance' => 'credit', 'subtype' => 'other_income']),
        'expense' => FinanceSeed::account('6100', ['type' => 'expense', 'normal_balance' => 'debit', 'subtype' => 'operating_expense']),
        'actor' => FinanceSeed::actor('btx', FinancePermissions::CASH_TRANSACT),
        'adjuster' => FinanceSeed::actor('btxadj', FinancePermissions::CASH_TRANSACT, FinancePermissions::CASH_ADJUST),
        'periodAdjuster' => FinanceSeed::actor('btxperiod', FinancePermissions::CASH_TRANSACT, FinancePermissions::PERIODS_POST_ADJUSTMENT),
    ];
}

/**
 * A valid deposit on the bank account, with `$over` merged on top.
 *
 * @param  array<string, mixed>  $x
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function pbtBody(array $x, array $over = []): array
{
    return array_merge([
        'bank_transaction_id' => strtoupper((string) Str::ulid()),
        'financial_account_id' => $x['bank'],
        'type' => 'deposit',
        'amount' => '30',
        'transaction_date' => '2026-03-15',
        'counter_account_id' => $x['capital'],
    ], $over);
}

/**
 * @param  array<array-key, mixed>  $body
 */
function pbtRefusal(?string $actor, array $body): FinanceRefused|PostingRefused|AccountRefused
{
    return cashRefusal(fn () => pbtPost($actor, $body));
}

function pbtBalance(string $financialAccountId): string
{
    return app(FinancialAccounts::class)->balance($financialAccountId);
}

/**
 * @return array<string, mixed>
 */
function pbtEntryOf(string $id): array
{
    return (array) FinanceSeed::connection()->table('journal_entries')->where('source_type', 'bank_transaction')->where('source_id', $id)->first();
}

/**
 * @return list<array<string, mixed>>
 */
function pbtLinesOf(string $entryId): array
{
    return FinanceSeed::connection()->table('journal_lines')->where('entry_id', $entryId)->orderBy('line_no')->get()
        ->map(static fn (object $row): array => (array) $row)->all();
}

/**
 * @return array<string, mixed>
 */
function pbtRow(string $id): array
{
    $row = (array) BankTransactionSeed::row($id);
    $row['amount'] = number_format((float) $row['amount'], 4, '.', '');

    return $row;
}

/**
 * @return list<array<string, mixed>>
 */
function pbtAudit(): array
{
    return FinanceSeed::connection()->table('audit_logs')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
}

/**
 * A stored movement, written the way the handler writes it, by the real handler: the winner of a race.
 *
 * @param  array<string, mixed>  $x
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function pbtWinner(array $x, array $over = []): array
{
    $body = pbtBody($x, $over);
    pbtPost($x['actor'], $body);

    return $body;
}

// ------------------------------------------------------------------ AC-4, AC-19 to AC-21: what a first post writes

it('posts one entry and one movement for each of the seven types, compared whole, with the sign, the lines and the branch (AC-4, AC-19, AC-20, AC-21)', function (string $type, ?string $direction, string $account, string $counter, string $amount, string $stored) {
    $x = pbtWorld();
    $body = pbtBody($x, [
        'type' => $type,
        'financial_account_id' => $x[$account],
        'counter_account_id' => $x[$counter],
        'amount' => $amount,
        'reference' => ' REF-9 ',
        'description' => $type === 'adjustment' || $type === 'bank_charge' ? 'Bank fee for March' : null,
    ] + ($direction === null ? [] : ['direction' => $direction]));

    $view = pbtPost($type === 'adjustment' ? $x['adjuster'] : $x['actor'], $body);

    expect(FinanceSeed::connection()->transactionLevel())->toBe(0);

    $entry = pbtEntryOf($body['bank_transaction_id']);
    $ledger = strtoupper((string) FinanceSeed::connection()->table('financial_accounts')->where('id', $x[$account])->value('account_id'));
    $counterId = strtoupper($x[$counter]);
    $branch = $account === 'till' ? $x['branch'] : null;
    $magnitude = (float) ltrim($stored, '-');

    expect($entry)->toMatchArray([
        'source_purpose' => $type,
        'entry_date' => '2026-03-15',
        'branch_id' => null,
        'description' => $body['description'],
        'status' => 'posted',
        'number' => 'JE-000001',
    ])->and((bool) $entry['is_auto'])->toBeFalse()
        ->and((float) $entry['total_debit'])->toBe($magnitude)
        ->and((float) $entry['total_credit'])->toBe($magnitude)
        ->and($entry['posted_by'])->toBe($type === 'adjustment' ? $x['adjuster'] : $x['actor']);

    $lines = array_map(static fn (array $line): array => [
        (int) $line['line_no'], strtoupper((string) $line['account_id']), (float) $line['debit'], (float) $line['credit'],
        $line['branch_id'] === null ? null : strtoupper((string) $line['branch_id']),
    ], pbtLinesOf((string) $entry['id']));

    $in = ! str_starts_with($stored, '-');

    expect($lines)->toBe($in
        ? [[1, $ledger, $magnitude, 0.0, $branch], [2, $counterId, 0.0, $magnitude, $branch]]
        : [[1, $counterId, $magnitude, 0.0, $branch], [2, $ledger, 0.0, $magnitude, $branch]]);

    expect(pbtRow($body['bank_transaction_id']))->toBe([
        'id' => $body['bank_transaction_id'], 'financial_account_id' => $x[$account], 'type' => $type, 'transaction_date' => '2026-03-15',
        'amount' => $stored, 'reference' => 'REF-9', 'contra_financial_account_id' => null, 'description' => $body['description'], 'status' => 'pending',
        'journal_entry_id' => $entry['id'], 'transfer_id' => null, 'reversal_entry_id' => null, 'reversal_date' => null, 'reversal_reason' => null,
        'reversed_at' => null, 'reversed_by' => null, 'created_by' => $type === 'adjustment' ? $x['adjuster'] : $x['actor'],
        'created_at' => '2026-11-10 10:00:00.000', 'updated_at' => '2026-11-10 10:00:00.000',
    ]);

    expect($view->toArray())->toBe([
        'bank_transaction_id' => $body['bank_transaction_id'], 'financial_account_id' => $x[$account], 'type' => $type, 'amount' => $stored,
        'transaction_date' => '2026-03-15', 'counter_account_id' => $counterId, 'reference' => 'REF-9', 'description' => $body['description'],
        'status' => 'pending', 'journal_entry_id' => $entry['id'], 'journal_entry_number' => 'JE-000001',
        'created_by' => $type === 'adjustment' ? $x['adjuster'] : $x['actor'], 'created_at' => '2026-11-10 10:00:00.000',
        'reversal_entry_id' => null, 'reversal_entry_number' => null, 'reversal_date' => null, 'reversal_reason' => null, 'reversed_at' => null,
        'reversed_by' => null, 'transfer_id' => null, 'contra_financial_account_id' => null, 'replayed' => false,
    ]);

    foreach (array_keys($view->toArray()) as $key) {
        expect($key)->not->toMatch('/account_no|iban|swift|bank_name|branch_name/');
    }
})->with([
    'deposit' => ['deposit', null, 'bank', 'capital', '12.5', '12.5000'],
    'withdrawal' => ['withdrawal', null, 'bank', 'loan', '20', '-20.0000'],
    'bank_charge' => ['bank_charge', null, 'bank', 'expense', '3.25', '-3.2500'],
    'interest' => ['interest', null, 'bank', 'income', '0.0001', '0.0001'],
    'adjustment in' => ['adjustment', 'in', 'bank', 'income', '7', '7.0000'],
    'adjustment out' => ['adjustment', 'out', 'till', 'expense', '5', '-5.0000'],
    'cash_in' => ['cash_in', null, 'till', 'capital', '10', '10.0000'],
    'cash_out' => ['cash_out', null, 'till', 'loan', '15', '-15.0000'],
]);

it('writes exactly two audit rows, the journal\'s and the transaction\'s, and the transaction\'s carries the exact after and no description (AC-59, AC-60)', function () {
    $x = pbtWorld();
    $body = pbtBody($x, ['type' => 'bank_charge', 'counter_account_id' => $x['expense'], 'amount' => '4', 'reference' => 'FEE-1', 'description' => PBT_SENTINEL]);

    $view = pbtPost($x['actor'], $body);
    $audit = pbtAudit();

    expect(array_column($audit, 'action'))->toBe(['journal_entry_posted', 'bank_transaction_posted'])
        ->and($audit[1])->toMatchArray(['module' => 'finance', 'subject_type' => 'bank_transaction', 'subject_id' => $body['bank_transaction_id'], 'actor_id' => $x['actor']])
        ->and(json_decode((string) $audit[1]['after'], true))->toBe([
            'financial_account_id' => $x['bank'],
            'type' => 'bank_charge',
            'amount' => '-4.0000',
            'transaction_date' => '2026-03-15',
            'counter_account_id' => strtoupper($x['expense']),
            'reference' => 'FEE-1',
            'journal_entry_id' => $view->journalEntryId,
            'journal_entry_number' => 'JE-000001',
        ]);

    foreach ($audit as $row) {
        Assert::assertStringNotContainsString('SENTINEL', implode("\n", array_map(static fn (mixed $value): string => (string) $value, $row)), 'the description reached the audit trail');
    }
});

it('never lets a description reach a log line, a refusal message or a refusal context (AC-60)', function () {
    $x = pbtWorld();
    $lines = [];

    app('events')->listen(MessageLogged::class, static function (MessageLogged $event) use (&$lines): void {
        $lines[] = $event->message.' '.json_encode($event->context);
    });

    pbtPost($x['actor'], pbtBody($x, ['description' => PBT_SENTINEL]));

    $refusals = [
        pbtRefusal($x['actor'], pbtBody($x, ['type' => 'withdrawal', 'amount' => '1000', 'counter_account_id' => $x['loan'], 'description' => PBT_SENTINEL])),
        pbtRefusal($x['actor'], pbtBody($x, ['counter_account_id' => $x['w']['sales'], 'description' => PBT_SENTINEL])),
        pbtRefusal($x['actor'], pbtBody($x, ['transaction_date' => '2030-02-30', 'description' => PBT_SENTINEL])),
        pbtRefusal($x['actor'], pbtBody($x, ['financial_account_id' => strtoupper((string) Str::ulid()), 'description' => PBT_SENTINEL])),
    ];

    foreach ($refusals as $refused) {
        Assert::assertStringNotContainsString('SENTINEL', $refused->getMessage().json_encode($refused instanceof FinanceRefused ? $refused->context : []));
    }

    Assert::assertStringNotContainsString('SENTINEL', implode("\n", $lines));
});

// ------------------------------------------------------------------ AC-3, AC-14 to AC-18: the account rules

it('allows each type on the financial account types the spec names and refuses it elsewhere, with the allowed list in the context (AC-3)', function () {
    $x = pbtWorld();
    $cases = [
        ['deposit', 'till', 'bank'], ['withdrawal', 'petty', 'bank'], ['bank_charge', 'till', 'bank'], ['interest', 'petty', 'bank'],
        ['cash_in', 'bank', 'cash_drawer'], ['cash_out', 'bank', 'cash_drawer'],
    ];

    foreach ($cases as [$type, $account]) {
        $counter = match ($type) {
            'bank_charge' => $x['expense'],
            'interest' => $x['income'],
            default => $x['capital'],
        };

        $refused = FinanceRefusals::expect(FinanceRefusal::TransactionTypeNotAllowed, fn () => pbtPost($x['actor'], pbtBody($x, [
            'type' => $type, 'financial_account_id' => $x[$account], 'counter_account_id' => $counter, 'amount' => '1',
        ])), "{$type} on {$account}");

        expect($refused->field)->toBe('type')
            ->and($refused->context['allowed'])->toBe($account === 'bank'
                ? ['deposit', 'withdrawal', 'bank_charge', 'interest', 'adjustment']
                : ['adjustment', 'cash_in', 'cash_out'])
            ->and($refused->context['financial_account_type'])->toBe($account === 'petty' ? 'petty_cash' : ($account === 'till' ? 'cash_drawer' : 'bank'));
    }

    // And each is accepted on the account type it belongs to: a petty cash box takes cash in and cash out, a bank deposit.
    pbtPost($x['actor'], pbtBody($x, ['type' => 'cash_in', 'financial_account_id' => $x['petty'], 'amount' => '5']));
    pbtPost($x['actor'], pbtBody($x, ['type' => 'cash_out', 'financial_account_id' => $x['petty'], 'amount' => '2', 'counter_account_id' => $x['loan']]));

    expect(pbtBalance($x['petty']))->toBe('3.0000');
});

it('returns each chart refusal for the counter account with the field counter_account_id (AC-14)', function () {
    $x = pbtWorld();
    $inactive = FinanceSeed::account('6101', ['type' => 'expense', 'normal_balance' => 'debit', 'subtype' => 'operating_expense', 'is_active' => false]);
    $deleted = FinanceSeed::account('6102', ['type' => 'expense', 'normal_balance' => 'debit', 'subtype' => 'operating_expense', 'deleted_at' => FinanceSeed::NOW]);
    $header = FinanceSeed::account('6103', ['type' => 'expense', 'normal_balance' => 'debit', 'subtype' => 'operating_expense', 'is_postable' => false]);
    $state = cashState();

    foreach ([
        'unknown' => [strtoupper((string) Str::ulid()), AccountRefusal::AccountNotFound],
        'deleted' => [$deleted, AccountRefusal::AccountNotLive],
        'inactive' => [$inactive, AccountRefusal::AccountInactive],
        'header' => [$header, AccountRefusal::AccountNotPostable],
    ] as $label => [$counter, $reason]) {
        $refused = pbtRefusal($x['actor'], pbtBody($x, ['type' => 'bank_charge', 'counter_account_id' => $counter, 'amount' => '1']));

        expect($refused)->toBeInstanceOf(AccountRefused::class, $label)
            ->and($refused->reason)->toBe($reason, $label)
            ->and($refused->field)->toBe('counter_account_id', $label);
    }

    expect(cashState())->toBe($state);
});

it('refuses a counter account of the wrong kind through the handler, and accepts a right one, for each row of the table (AC-15 to AC-17)', function (string $type, ?string $direction, string $account, string $wrong, string $right) {
    $x = pbtWorld();
    $extra = $direction === null ? [] : ['direction' => $direction, 'description' => 'Reason'];
    $by = $type === 'adjustment' ? $x['adjuster'] : $x['actor'];
    $base = ['type' => $type, 'financial_account_id' => $x[$account], 'amount' => '1'] + $extra;
    $state = cashState();

    $refused = FinanceRefusals::expect(FinanceRefusal::CounterAccountMismatch, fn () => pbtPost($by, pbtBody($x, $base + ['counter_account_id' => $x[$wrong] ?? $x['w'][$wrong]])));

    expect($refused->field)->toBe('counter_account_id')
        ->and(array_keys($refused->context))->toBe(['type', 'subtype', 'control_type', 'allowed'])
        ->and(cashState())->toBe($state);

    $view = pbtPost($by, pbtBody($x, $base + ['counter_account_id' => $x[$right]]));

    expect($view->counterAccountId)->toBe(strtoupper($x[$right]));
})->with([
    'deposit' => ['deposit', null, 'bank', 'expense', 'capital'],
    'withdrawal' => ['withdrawal', null, 'bank', 'income', 'loan'],
    'cash_in' => ['cash_in', null, 'till', 'income', 'capital'],
    'cash_out' => ['cash_out', null, 'till', 'expense', 'loan'],
    'interest' => ['interest', null, 'bank', 'expense', 'income'],
    'bank_charge' => ['bank_charge', null, 'bank', 'income', 'expense'],
    'adjustment in' => ['adjustment', 'in', 'bank', 'expense', 'income'],
    'adjustment out' => ['adjustment', 'out', 'bank', 'income', 'expense'],
]);

it('refuses a cash or bank account, the account\'s own ledger account and a control account as the counter, saying a transfer is the way (AC-16, AC-17)', function () {
    $x = pbtWorld();
    $ar = FinanceSeed::account('1200', ['subtype' => 'receivable', 'control_type' => 'ar']);
    $grni = FinanceSeed::account('2100', ['type' => 'liability', 'normal_balance' => 'credit', 'subtype' => 'current_liability', 'control_type' => 'grni']);
    $state = cashState();

    // The message and the control type the refusal carries, per counter account: an asset says a transfer is the way (AC-17,
    // whether or not it is also a control account), a control account that is not an asset says only its own subledger writes
    // it (AC-16). The three asset cases are asset accounts with no control type; the receivable is an asset control account.
    foreach ([
        'the till\'s ledger account' => [$x['w']['cash'], 'transfer', 'none'],
        'the account\'s own ledger account' => [$x['w']['bank'], 'transfer', 'none'],
        'another cash account' => [$x['pettyLedger'], 'transfer', 'none'],
        'a receivable control' => [$ar, 'transfer', 'ar'],
        'a grni control' => [$grni, 'subledger', 'grni'],
    ] as $label => [$counter, $named, $controlType]) {
        $refused = FinanceRefusals::expect(FinanceRefusal::CounterAccountMismatch, fn () => pbtPost($x['actor'], pbtBody($x, ['counter_account_id' => $counter])), $label);

        expect($refused->field)->toBe('counter_account_id', $label)
            ->and($refused->context['control_type'] ?? null)->toBe($controlType, $label);

        // The wording named, and not the other one: a transfer is never named for a subledger refusal, nor the reverse.
        Assert::assertStringContainsString($named, $refused->getMessage(), $label);
        Assert::assertStringNotContainsString($named === 'transfer' ? 'subledger' : 'transfer', $refused->getMessage(), $label);
    }

    expect(cashState())->toBe($state);
});

it('accepts a counter account that is a system account or already has postings (AC-18)', function () {
    $x = pbtWorld();
    FinanceSeed::connection()->table('accounts')->where('id', $x['capital'])->update(['is_system' => true]);

    // The capital account already has postings (the opening entries) and is a system account here.
    $view = pbtPost($x['actor'], pbtBody($x));

    expect($view->counterAccountId)->toBe(strtoupper($x['capital']));
});

// ------------------------------------------------------------------ AC-22 to AC-26: the world around it

it('passes the posting service, gate and chart refusals through unchanged, keeping their field paths, and writes nothing (AC-22, AC-23)', function () {
    $x = pbtWorld();
    $connection = FinanceSeed::connection();
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][3])->update(['status' => 'closed']);
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][4])->update(['status' => 'soft_closed']);
    $state = cashState();

    foreach ([
        'closed, plain' => ['2026-03-15', PeriodRefusal::PeriodClosed, $x['actor']],
        'closed, with post_adjustment' => ['2026-03-15', PeriodRefusal::PeriodClosed, $x['periodAdjuster']],
        'soft closed, plain' => ['2026-04-15', PeriodRefusal::PeriodSoftClosed, $x['actor']],
        'no period' => ['2027-06-01', PeriodRefusal::NoFiscalPeriod, $x['actor']],
    ] as $label => [$date, $reason, $actor]) {
        $refused = pbtRefusal($actor, pbtBody($x, ['transaction_date' => $date]));

        expect($refused)->toBeInstanceOf(PostingRefused::class, $label)
            ->and($refused->reason)->toBe($reason, $label)
            ->and($refused->field)->toBe('entry_date', $label)
            ->and(cashState())->toBe($state)
            ->and($connection->transactionLevel())->toBe(0);
    }

    // The permission to post an adjustment into a soft-closed period decides it; an adjustment type does not.
    $view = pbtPost($x['periodAdjuster'], pbtBody($x, ['transaction_date' => '2026-04-15']));

    expect($view->transactionDate)->toBe('2026-04-15')->and(cashState()['entries'])->toBe($state['entries'] + 1);

    $adjustmentInClosed = pbtRefusal($x['adjuster'], pbtBody($x, ['type' => 'adjustment', 'direction' => 'in', 'description' => 'x', 'counter_account_id' => $x['income'], 'transaction_date' => '2026-04-16']));

    expect($adjustmentInClosed)->toBeInstanceOf(PostingRefused::class)
        ->and($adjustmentInClosed->reason)->toBe(PeriodRefusal::PeriodSoftClosed);
});

it('returns the chart refusal unchanged when the mapped ledger account was made unusable since (AC-24)', function () {
    $x = pbtWorld();
    FinanceSeed::connection()->table('accounts')->where('id', $x['w']['bank'])->update(['is_active' => false]);
    $state = cashState();

    $refused = pbtRefusal($x['actor'], pbtBody($x));

    expect($refused)->toBeInstanceOf(PostingRefused::class)
        ->and($refused->reason)->toBe(AccountRefusal::AccountInactive)
        ->and(cashState())->toBe($state);
});

it('refuses an unknown, deleted or inactive financial account naming the field (AC-24)', function () {
    $x = pbtWorld();
    $off = CashSeed::financialAccount(FinanceSeed::account('1013', ['subtype' => 'bank']), ['code' => 'OFF', 'type' => 'bank', 'is_active' => false]);
    $gone = CashSeed::financialAccount(FinanceSeed::account('1014', ['subtype' => 'bank']), ['code' => 'GONE', 'type' => 'bank', 'deleted_at' => FinanceSeed::NOW]);
    $state = cashState();

    foreach ([
        'unknown' => [strtoupper((string) Str::ulid()), FinanceRefusal::FinancialAccountNotFound],
        'inactive' => [$off, FinanceRefusal::FinancialAccountInactive],
        'deleted' => [$gone, FinanceRefusal::FinancialAccountNotLive],
    ] as $label => [$account, $reason]) {
        $refused = FinanceRefusals::expect($reason, fn () => pbtPost($x['actor'], pbtBody($x, ['financial_account_id' => $account])), $label);

        expect($refused->field)->toBe('financial_account_id');
    }

    expect(cashState())->toBe($state);
});

it('leaves no entry, no movement, no audit row and the same next number when the movement insert or the audit write fails (AC-22)', function (string $failing) {
    $x = pbtWorld();
    $state = cashState();

    if ($failing === 'movement') {
        app()->bind(BankTransactionWriter::class, fn () => new class(app(TenantConnection::class)) extends BankTransactionWriter
        {
            public function insertTransaction(array $row): void
            {
                throw new RuntimeException('forced failure on the movement insert');
            }
        });
    } else {
        $real = app(AuditTrail::class);

        app()->instance(AuditTrail::class, new class($real) implements AuditTrail
        {
            public function __construct(private readonly AuditTrail $inner) {}

            public function record(string $module, ?string $actorId, string $action, string $subjectType, string $subjectId, ?array $before, ?array $after, ?string $branchId = null): void
            {
                if ($action === 'bank_transaction_posted') {
                    throw new RuntimeException('forced failure on the audit write');
                }

                $this->inner->record($module, $actorId, $action, $subjectType, $subjectId, $before, $after, $branchId);
            }
        });
    }

    expect(fn () => pbtPost($x['actor'], pbtBody($x)))->toThrow(RuntimeException::class)
        ->and(cashState())->toBe($state)
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
})->with(['movement', 'audit']);

it('counts a deposit of 0.1 and one of 0.2 as 0.3000 in the balance, a withdrawal lowers it, and a future date counts at once (AC-25)', function () {
    $x = pbtWorld();

    pbtPost($x['actor'], pbtBody($x, ['financial_account_id' => $x['petty'], 'type' => 'cash_in', 'amount' => '0.1']));
    pbtPost($x['actor'], pbtBody($x, ['financial_account_id' => $x['petty'], 'type' => 'cash_in', 'amount' => '0.2']));

    expect(pbtBalance($x['petty']))->toBe('0.3000');

    pbtPost($x['actor'], pbtBody($x, ['financial_account_id' => $x['petty'], 'type' => 'cash_out', 'amount' => '0.05', 'counter_account_id' => $x['loan']]));
    pbtPost($x['actor'], pbtBody($x, ['financial_account_id' => $x['petty'], 'type' => 'cash_in', 'amount' => '1', 'transaction_date' => '2026-12-30']));

    expect(pbtBalance($x['petty']))->toBe('1.2500');
});

it('makes the account undeletable (has_movements) and shows the transaction to neither transfer read (AC-26)', function () {
    $x = pbtWorld();
    $manager = FinanceSeed::actor('btx-manager', FinancePermissions::CASH_MANAGE, FinancePermissions::CASH_VIEW);
    $body = pbtBody($x, ['financial_account_id' => $x['petty'], 'type' => 'cash_in', 'amount' => '5']);
    pbtPost($x['actor'], $body);

    $refused = FinanceRefusals::expect(FinanceRefusal::HasMovements, fn () => app(DeleteFinancialAccountHandler::class)->handle(new DeleteFinancialAccount($x['petty'], $manager)));
    $notATransfer = FinanceRefusals::expect(FinanceRefusal::TransferNotFound, fn () => app(GetTransferHandler::class)->handle(new GetTransfer($body['bank_transaction_id'], $manager)));
    $listed = app(ListTransfersHandler::class)->handle(new ListTransfers([], null, null, null, $manager));

    expect($refused->reason)->toBe(FinanceRefusal::HasMovements)
        ->and($notATransfer->field)->toBe('transfer_id')
        ->and($listed->rows)->toBe([]);
});

// ------------------------------------------------------------------ AC-27 to AC-31: idempotency

it('replays the same payload after the period closed, the account was deactivated and the balance fell, with the first answer and no write (AC-27)', function () {
    $x = pbtWorld();
    $body = pbtBody($x, ['amount' => '12.5', 'description' => 'x', 'reference' => 'R1']);
    $first = pbtPost($x['actor'], $body);
    $connection = FinanceSeed::connection();

    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][3])->update(['status' => 'closed']);
    $connection->table('financial_accounts')->where('id', $x['bank'])->update(['is_active' => false]);
    CashSeed::entry($x['w']['periods'][1], '2026-01-11', [[$x['w']['bank'], '0.0000', '100.0000'], [$x['w']['equity'], '100.0000', '0.0000']]);
    $state = cashState();

    // "12.5" and "12.5000" are one amount, "x" and " x " one text; another employee with the key may repeat it.
    $again = array_merge($body, ['amount' => '12.5000', 'description' => '  x ', 'reference' => 'R1 ']);

    [$before, $after, $thrown] = cashStatementsAroundTransaction(fn () => pbtPost($x['periodAdjuster'], $again));

    expect($thrown)->toBeNull()
        ->and($after)->toBe([])
        ->and(array_values(array_filter($before, static fn (string $sql): bool => preg_match('/^\s*(insert|update|delete)\b/i', $sql) === 1)))->toBe([])
        ->and(cashState())->toBe($state);

    $replay = pbtPost($x['periodAdjuster'], $again);

    expect($replay->replayed)->toBeTrue()
        ->and(array_merge($replay->toArray(), ['replayed' => false]))->toEqual($first->toArray());
});

it('refuses the same id with any single difference as idempotency_conflict and leaves the stored transaction untouched (AC-28)', function (array $change) {
    $x = pbtWorld();
    $body = pbtBody($x, ['reference' => 'R1', 'description' => 'd']);
    pbtPost($x['actor'], $body);
    $state = cashState();
    $row = pbtRow($body['bank_transaction_id']);

    $change = array_map(static fn (mixed $value): mixed => match ($value) {
        '@petty' => $x['petty'],
        '@income' => $x['income'],
        '@loan' => $x['loan'],
        default => $value,
    }, $change);

    $refused = FinanceRefusals::expect(FinanceRefusal::IdempotencyConflict, fn () => pbtPost($x['adjuster'], array_merge($body, $change)));

    expect($refused->context)->toBe(['bank_transaction_id' => $body['bank_transaction_id']])
        ->and($refused->field)->toBe('bank_transaction_id')
        ->and(cashState())->toBe($state)
        ->and(pbtRow($body['bank_transaction_id']))->toBe($row);
})->with([
    'the account' => [['financial_account_id' => '@petty', 'type' => 'cash_in']],
    'the type' => [['type' => 'interest', 'counter_account_id' => '@income']],
    'the amount' => [['amount' => '30.0001']],
    'the date' => [['transaction_date' => '2026-03-16']],
    'the counter account' => [['counter_account_id' => '@loan']],
    'the reference' => [['reference' => 'R2']],
    'no reference' => [['reference' => null]],
    'the description' => [['description' => 'e']],
    'no description' => [['description' => '   ']],
    'the direction, as an adjustment' => [['type' => 'adjustment', 'direction' => 'in', 'counter_account_id' => '@income', 'description' => 'd']],
]);

it('refuses an adjustment replayed in the other direction as a conflict, and replays it in the same direction (AC-28)', function () {
    $x = pbtWorld();
    $body = pbtBody($x, ['type' => 'adjustment', 'direction' => 'out', 'counter_account_id' => $x['expense'], 'description' => 'Till short', 'amount' => '9']);
    pbtPost($x['adjuster'], $body);

    expect(pbtPost($x['adjuster'], $body)->replayed)->toBeTrue();

    FinanceRefusals::expect(FinanceRefusal::IdempotencyConflict, fn () => pbtPost($x['adjuster'], array_merge($body, ['direction' => 'in', 'counter_account_id' => $x['income']])));
    FinanceRefusals::expect(FinanceRefusal::IdempotencyConflict, fn () => pbtPost($x['adjuster'], array_merge($body, ['direction' => 'in'])));
});

it('replays a transaction that has since been reversed with status cancelled, and moves no money again (AC-29)', function () {
    $x = pbtWorld();
    $body = pbtBody($x);
    pbtPost($x['actor'], $body);

    FinanceSeed::connection()->table('bank_transactions')->where('id', $body['bank_transaction_id'])->update([
        'status' => 'cancelled', 'reversal_date' => '2026-03-20', 'reversal_reason' => 'Mistake',
    ]);
    $state = cashState();

    $replay = pbtPost($x['actor'], $body);

    expect($replay->replayed)->toBeTrue()
        ->and($replay->status)->toBe('cancelled')
        ->and($replay->reversalReason)->toBe('Mistake')
        ->and(cashState())->toBe($state);
});

it('makes two distinct transactions of equal content under different ids (AC-30)', function () {
    $x = pbtWorld();

    $first = pbtPost($x['actor'], pbtBody($x, ['amount' => '10']));
    $second = pbtPost($x['actor'], pbtBody($x, ['amount' => '10']));

    expect($second->replayed)->toBeFalse()
        ->and($second->bankTransactionId)->not->toBe($first->bankTransactionId)
        ->and($second->journalEntryId)->not->toBe($first->journalEntryId)
        ->and(cashState())->toMatchArray(['entries' => 4, 'legs' => 2]);
});

it('refuses an id that is a transfer leg\'s own row id as idempotency_conflict, and lets a transfer id and a transaction id be equal (AC-31)', function () {
    $x = pbtWorld();
    $transferId = strtoupper((string) Str::ulid());

    app(PostTransferHandler::class)->handle(new PostTransfer([
        'transfer_id' => $transferId, 'from_financial_account_id' => $x['till'], 'to_financial_account_id' => $x['bank'], 'amount' => '10', 'transfer_date' => '2026-03-15',
    ], FinanceSeed::actor('btx-xfer', FinancePermissions::CASH_TRANSFER)));

    $legId = (string) FinanceSeed::connection()->table('bank_transactions')->where('transfer_id', $transferId)->where('type', 'transfer_in')->value('id');
    $state = cashState();

    // Any payload, including the leg's own: it is a conflict, never a replay and never a duplicate-key error.
    foreach ([pbtBody($x, ['bank_transaction_id' => $legId]), pbtBody($x, ['bank_transaction_id' => $legId, 'amount' => '10'])] as $body) {
        FinanceRefusals::expect(FinanceRefusal::IdempotencyConflict, fn () => pbtPost($x['actor'], $body));
    }

    expect(cashState())->toBe($state);

    // The transfer id as a bank transaction id: the journal keys differ by purpose, the lookups by column. Both post.
    $view = pbtPost($x['actor'], pbtBody($x, ['bank_transaction_id' => $transferId]));

    expect($view->replayed)->toBeFalse()
        ->and(FinanceSeed::connection()->table('journal_entries')->where('source_id', $transferId)->count())->toBe(2);
});

it('refuses the expense payment type with no Finance statement, and an id equal to an expense movement\'s as idempotency_conflict with no transaction opened (T-046 AC-69)', function () {
    $x = pbtWorld();

    [$statements, $thrown] = cashStatements(fn () => pbtPost($x['actor'], pbtBody($x, ['type' => 'expense_payment'])));

    expect($thrown)->toBeInstanceOf(FinanceRefused::class)
        ->and($thrown instanceof FinanceRefused ? [$thrown->reason, $thrown->field] : null)->toBe([FinanceRefusal::TransactionTypeNotSupported, 'type'])
        ->and(pbtFinanceStatements($statements))->toBe([]);

    $paid = ExpenseSeed::paid($x['w']['periods'][3], $x['bank'], $x['expense'], $x['branch'], $x['actor']);
    $state = cashState();

    foreach ([pbtBody($x, ['bank_transaction_id' => $paid['movement']]), pbtBody($x, ['bank_transaction_id' => $paid['movement'], 'amount' => '25', 'type' => 'withdrawal', 'counter_account_id' => $x['expense']])] as $body) {
        [$before, $after, $thrown] = cashStatementsAroundTransaction(fn () => pbtPost($x['actor'], $body));

        expect($thrown)->toBeInstanceOf(FinanceRefused::class)
            ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::IdempotencyConflict)
            ->and($after)->toBe([])
            ->and($before)->not->toBe([]);
    }

    expect(cashState())->toBe($state);
});

// ------------------------------------------------------------------ AC-32, AC-33: races and corrupt data (stand-in seams)

/**
 * The real rows, except that the first `$blind` calls of `byIdUnlocked` answer "no such movement": the look-ups that were
 * made before a competing commit was visible. The stand-in has no second connection to race with.
 */
final class PbtBlindRows extends BankTransactionRows
{
    public int $lookups = 0;

    public function __construct(TenantConnection $tenant, private readonly int $blind)
    {
        parent::__construct($tenant);
    }

    public function byIdUnlocked(string $id): ?object
    {
        $this->lookups++;

        return $this->lookups <= $this->blind ? null : parent::byIdUnlocked($id);
    }
}

function pbtBlind(int $calls): PbtBlindRows
{
    $rows = new PbtBlindRows(app(TenantConnection::class), $calls);
    app()->singleton(BankTransactionRows::class, fn () => $rows);

    return $rows;
}

it('answers a same-id race lost for the whole balance from the second look, never as insufficient_balance (AC-32)', function (bool $samePayload) {
    $x = pbtWorld();
    $body = pbtBody($x, ['type' => 'withdrawal', 'amount' => '100', 'counter_account_id' => $x['loan']]);
    pbtPost($x['actor'], $body);

    expect(pbtBalance($x['bank']))->toBe('0.0000');

    // The first look-up (before the transaction) did not see the winner; the second look, after the account lock, does.
    $rows = pbtBlind(1);
    $state = cashState();

    if ($samePayload) {
        $view = pbtPost($x['actor'], $body);

        expect($view->replayed)->toBeTrue()->and($view->amount)->toBe('-100.0000')->and($rows->lookups)->toBe(2);
    } else {
        FinanceRefusals::expect(FinanceRefusal::IdempotencyConflict, fn () => pbtPost($x['actor'], array_merge($body, ['amount' => '99'])));
    }

    expect(cashState())->toBe($state);
})->with(['the same payload' => [true], 'a different payload' => [false]]);

it('with no winner under the id, a post that would overdraw is still refused for the balance (AC-32)', function () {
    $x = pbtWorld();
    pbtBlind(1);

    $refused = FinanceRefusals::expect(FinanceRefusal::InsufficientBalance, fn () => pbtPost($x['actor'], pbtBody($x, ['type' => 'withdrawal', 'amount' => '100.0001', 'counter_account_id' => $x['loan']])));

    expect($refused->context)->toBe(['balance' => '100.0000', 'amount' => '100.0001']);
});

it('answers a race lost to a winner before the account, the type rule or the counter account is judged (AC-32, AC-13)', function () {
    $x = pbtWorld();
    $body = pbtBody($x);
    pbtPost($x['actor'], $body);

    // The world changes after the winner: the financial account is switched off and the counter account deactivated.
    FinanceSeed::connection()->table('financial_accounts')->where('id', $x['bank'])->update(['is_active' => false]);
    FinanceSeed::connection()->table('accounts')->where('id', $x['capital'])->update(['is_active' => false]);
    pbtBlind(1);

    // Judged first, either would refuse; the stored movement answers before them both.
    $view = pbtPost($x['actor'], $body);

    expect($view->replayed)->toBeTrue()
        ->and(FinanceRefusals::capture(fn () => pbtPost($x['actor'], pbtBody($x)))->reason)->toBe(FinanceRefusal::FinancialAccountInactive);
});

it('lets the posting service answer a race both looks missed, and judges that answer against the winner\'s row (AC-32)', function (bool $samePayload) {
    $x = pbtWorld();
    $body = pbtBody($x, ['amount' => '30']);
    pbtPost($x['actor'], $body);
    pbtBlind(2);
    $state = cashState();

    if ($samePayload) {
        $view = pbtPost($x['actor'], $body);

        expect($view->replayed)->toBeTrue()->and($view->amount)->toBe('30.0000');
    } else {
        FinanceRefusals::expect(FinanceRefusal::IdempotencyConflict, fn () => pbtPost($x['actor'], array_merge($body, ['amount' => '31'])));
    }

    expect(cashState())->toBe($state);
})->with(['the same payload' => [true], 'a different payload' => [false]]);

it('answers a winner of another type on another account from the primary key: one entry, the number unchanged, no database error (AC-32)', function () {
    $x = pbtWorld();
    $body = pbtBody($x, ['amount' => '30']);
    pbtPost($x['actor'], $body);
    pbtBlind(2);
    $state = cashState();

    // Same id, a cash in on the till: the journal key (id, cash_in) is free, so its entry posts and its insert collides.
    $loser = array_merge($body, ['type' => 'cash_in', 'financial_account_id' => $x['till']]);

    $refused = FinanceRefusals::expect(FinanceRefusal::IdempotencyConflict, fn () => pbtPost($x['actor'], $loser));

    expect($refused->context)->toBe(['bank_transaction_id' => $body['bank_transaction_id']])
        ->and(cashState())->toBe($state)
        ->and(FinanceSeed::connection()->table('journal_entries')->where('source_id', $body['bank_transaction_id'])->count())->toBe(1)
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
});

/**
 * The real rows, except that the first `$blind` calls of `ledgerAccountsUnlocked` answer "no such account": the peek that was
 * made before the financial account was created, as a creation committed between the peek and the lock would leave it.
 */
final class PbtMissedPeekRows extends FinancialAccountRows
{
    public int $peeks = 0;

    public function __construct(TenantConnection $tenant, private readonly int $blind)
    {
        parent::__construct($tenant);
    }

    public function ledgerAccountsUnlocked(array $ids): array
    {
        $this->peeks++;

        return $this->peeks <= $this->blind ? [] : parent::ledgerAccountsUnlocked($ids);
    }
}

it('retries once with a fresh peek when the peek missed a financial account that the locked read finds, and posts (S-2)', function () {
    $x = pbtWorld();
    $rows = new PbtMissedPeekRows(app(TenantConnection::class), 1);
    app()->singleton(FinancialAccountRows::class, fn () => $rows);

    $view = pbtPost($x['actor'], pbtBody($x, ['amount' => '30']));

    expect($view->replayed)->toBeFalse()
        ->and($rows->peeks)->toBe(2)
        ->and(pbtBalance($x['bank']))->toBe('130.0000')
        ->and(FinanceSeed::connection()->table('bank_transactions')->where('id', $view->bankTransactionId)->count())->toBe(1)
        ->and(FinanceSeed::connection()->table('journal_entries')->where('source_id', $view->bankTransactionId)->count())->toBe(1)
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
});

it('retries only once: a peek that misses twice ends in a RuntimeException, not a logic error, and leaves nothing written (S-2)', function () {
    $x = pbtWorld();
    $rows = new PbtMissedPeekRows(app(TenantConnection::class), 99);
    app()->singleton(FinancialAccountRows::class, fn () => $rows);
    $state = cashState();

    $thrown = null;

    try {
        pbtPost($x['actor'], pbtBody($x, ['amount' => '30']));
    } catch (Throwable $caught) {
        $thrown = $caught;
    }

    expect($thrown)->toBeInstanceOf(RuntimeException::class)
        ->and($thrown)->not->toBeInstanceOf(LogicException::class)
        ->and($rows->peeks)->toBe(2)
        ->and(cashState())->toBe($state)
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
});

it('throws a RuntimeException, never a refusal, when an entry exists under the key and no movement carries the id, for both answers of the service (AC-33)', function (string $amount) {
    $x = pbtWorld();
    $body = pbtBody($x, ['amount' => '30']);

    // A competing entry under (bank_transaction, id, deposit), posted by the real service, with no movement row.
    FinanceSeed::connection()->transaction(fn () => app(PostingService::class)->post(new PostingRequest(
        'bank_transaction', $body['bank_transaction_id'], 'deposit', '2026-03-15', null, null,
        [new PostingLine($x['w']['bank'], $amount, '0', null, []), new PostingLine($x['capital'], '0', $amount, null, [])],
        $x['actor'],
    )));
    $state = cashState();

    expect(fn () => pbtPost($x['actor'], $body))->toThrow(RuntimeException::class, 'no movement carries the id')
        ->and(cashState())->toBe($state)
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
})->with(['the same payload (the service replays)' => ['30.0000'], 'a different payload (the service conflicts)' => ['31.0000']]);

// ------------------------------------------------------------------ AC-34: replay by another employee

it('replays for another employee holding the key, and refuses a caller without it before any look-up (AC-34)', function () {
    $x = pbtWorld();
    $body = pbtBody($x);
    pbtPost($x['actor'], $body);
    $other = FinanceSeed::actor('btx-other', FinancePermissions::CASH_TRANSACT);

    expect(pbtPost($other, $body)->replayed)->toBeTrue();

    $adjustment = pbtBody($x, ['type' => 'adjustment', 'direction' => 'in', 'counter_account_id' => $x['income'], 'description' => 'Count']);
    pbtPost($x['adjuster'], $adjustment);

    expect(pbtPost($x['adjuster'], $adjustment)->replayed)->toBeTrue();

    foreach ([[$x['actor'], 'finance.cash.adjust'], [FinanceSeed::nobody(), 'finance.cash.adjust']] as [$actor]) {
        $refused = pbtRefusal($actor, $adjustment);

        expect($refused)->toBeInstanceOf(FinanceRefused::class)->and($refused->reason)->toBe(FinanceRefusal::NotPermitted);
    }
});

// ------------------------------------------------------------------ AC-35: the overdraft rule

it('lets an amount equal to the balance through and refuses 0.0001 more, carrying both figures (AC-35)', function (string $type, string $counter) {
    $x = pbtWorld();
    $by = $x['actor'];
    $base = ['type' => $type, 'counter_account_id' => $x[$counter]] + ($type === 'adjustment' ? ['direction' => 'out', 'description' => 'Write-off'] : []);
    $by = $type === 'adjustment' ? $x['adjuster'] : $by;
    $state = cashState();

    $refused = FinanceRefusals::expect(FinanceRefusal::InsufficientBalance, fn () => pbtPost($by, pbtBody($x, $base + ['amount' => '100.0001'])));

    expect($refused->context)->toBe(['balance' => '100.0000', 'amount' => '100.0001'])
        ->and($refused->field)->toBe('amount')
        ->and(cashState())->toBe($state);

    pbtPost($by, pbtBody($x, $base + ['amount' => '100']));

    expect(pbtBalance($x['bank']))->toBe('0.0000');
})->with([
    'withdrawal' => ['withdrawal', 'loan'],
    'bank_charge, like any other money out' => ['bank_charge', 'expense'],
    'adjustment out' => ['adjustment', 'expense'],
]);

it('lets an account with allow_negative go below zero, and never reads the balance for money in (AC-35)', function () {
    $x = pbtWorld();
    FinanceSeed::connection()->table('financial_accounts')->where('id', $x['bank'])->update(['allow_negative' => true]);

    pbtPost($x['actor'], pbtBody($x, ['type' => 'withdrawal', 'amount' => '150', 'counter_account_id' => $x['loan']]));

    expect(pbtBalance($x['bank']))->toBe('-50.0000');

    $reads = static fn (array $sql): int => count(array_filter(
        $sql,
        static fn (string $statement): bool => preg_match('/^\s*select\b.*\bfrom\s+"journal_lines"/is', $statement) === 1,
    ));

    FinanceSeed::connection()->table('financial_accounts')->where('id', $x['bank'])->update(['allow_negative' => false]);

    [, $moneyIn] = cashStatementsAroundTransaction(fn () => pbtPost($x['actor'], pbtBody($x, ['amount' => '5'])));
    [, $moneyOut] = cashStatementsAroundTransaction(fn () => pbtPost($x['actor'], pbtBody($x, ['type' => 'withdrawal', 'amount' => '1', 'counter_account_id' => $x['loan']])));

    expect($reads($moneyIn))->toBe(0)->and($reads($moneyOut))->toBe(1);
});

// ------------------------------------------------------------------ AC-56, AC-58, AC-61: permission first

/**
 * The statements `$work` sent that name a Finance table (everything but the permission reads).
 *
 * @param  list<string>  $statements
 * @return list<string>
 */
function pbtFinanceStatements(array $statements): array
{
    return array_values(array_filter($statements, static fn (string $sql): bool => preg_match('/\b(financial_accounts|bank_transactions|journal_entries|journal_lines|accounts|fiscal_years|fiscal_periods|number_sequences)\b/i', $sql) === 1));
}

it('refuses a caller without finance.cash.transact before the body is read, whatever the body (AC-56)', function () {
    $x = pbtWorld();
    $viewer = FinanceSeed::actor('btx-viewer', FinancePermissions::CASH_VIEW, FinancePermissions::CASH_MANAGE, FinancePermissions::CASH_REVERSE, FinancePermissions::CASH_ADJUST, FinancePermissions::JOURNAL_POST_MANUAL);
    $state = cashState();
    $nobody = FinanceSeed::nobody();

    foreach ([
        'unknown keys' => ['id' => 'x', 'status' => 'y'],
        'a bad id' => ['bank_transaction_id' => 'nope', 'type' => 'deposit'],
        'a float amount' => pbtBody($x, ['amount' => 12.5]),
        'an unknown type' => pbtBody($x, ['type' => 'cheque']),
        'an adjustment without a direction' => pbtBody($x, ['type' => 'adjustment']),
        'nothing' => [],
    ] as $label => $body) {
        foreach ([$viewer, $nobody, null, 'not-a-ulid'] as $actor) {
            [$statements, $thrown] = cashStatements(fn () => pbtPost($actor, $body));

            expect($thrown)->toBeInstanceOf(FinanceRefused::class, $label)
                ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted, $label)
                ->and($thrown instanceof FinanceRefused ? $thrown->context : null)->toBe(['permission' => FinancePermissions::CASH_TRANSACT])
                ->and(pbtFinanceStatements($statements))->toBe([], $label);
        }
    }

    // A soft-deleted holder of the key is no one.
    $ghost = FinanceSeed::actor('btx-ghost', FinancePermissions::CASH_TRANSACT);
    FinanceSeed::connection()->table('employees')->where('id', $ghost)->update(['deleted_at' => FinanceSeed::NOW]);

    expect(pbtRefusal($ghost, pbtBody($x)))->toBeInstanceOf(FinanceRefused::class)
        ->and(cashState())->toBe($state);
});

it('asks for finance.cash.adjust as soon as the type is an adjustment, before the direction or any Finance read (AC-56)', function () {
    $x = pbtWorld();
    $adjustOnly = FinanceSeed::actor('btx-adjust-only', FinancePermissions::CASH_ADJUST);

    // transact alone: an adjustment with a malformed direction, amount and date is not_permitted for the adjust key, with no Finance statement.
    [$statements, $thrown] = cashStatements(fn () => pbtPost($x['actor'], pbtBody($x, ['type' => 'adjustment', 'direction' => 'sideways', 'amount' => 1.5, 'transaction_date' => 'x'])));

    expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted)
        ->and($thrown instanceof FinanceRefused ? $thrown->context : null)->toBe(['permission' => FinancePermissions::CASH_ADJUST])
        ->and(pbtFinanceStatements($statements))->toBe([]);

    // adjust alone is not enough: transact is checked first.
    $alone = pbtRefusal($adjustOnly, pbtBody($x, ['type' => 'adjustment', 'direction' => 'in', 'description' => 'x', 'counter_account_id' => $x['income']]));

    expect($alone)->toBeInstanceOf(FinanceRefused::class)
        ->and($alone instanceof FinanceRefused ? $alone->context : null)->toBe(['permission' => FinancePermissions::CASH_TRANSACT]);

    // Both keys: the same malformed adjustment is refused for its direction, so the key came first and the body second.
    $both = pbtRefusal($x['adjuster'], pbtBody($x, ['type' => 'adjustment', 'direction' => 'sideways', 'description' => 'x']));

    expect($both instanceof FinanceRefused ? $both->reason : null)->toBe(FinanceRefusal::InvalidDirection);

    // Every other type needs only transact.
    expect(pbtPost($x['actor'], pbtBody($x))->replayed)->toBeFalse();
});

it('refuses a malformed body from a caller who holds the key without a single Finance statement (AC-13)', function () {
    $x = pbtWorld();

    foreach ([
        ['id' => 'x'], pbtBody($x, ['bank_transaction_id' => 'nope']), pbtBody($x, ['financial_account_id' => 'nope']), pbtBody($x, ['type' => 'transfer_in']),
        pbtBody($x, ['amount' => '1.00001']), pbtBody($x, ['amount' => '0']), pbtBody($x, ['transaction_date' => '2026-02-30']), pbtBody($x, ['counter_account_id' => 'x']),
        pbtBody($x, ['type' => 'adjustment', 'direction' => 'in']), pbtBody($x, ['direction' => 'in']),
    ] as $body) {
        [$statements, $thrown] = cashStatements(fn () => pbtPost($x['adjuster'], $body));

        expect($thrown)->toBeInstanceOf(FinanceRefused::class)
            ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->not->toBe(FinanceRefusal::NotPermitted)
            ->and(pbtFinanceStatements($statements))->toBe([]);
    }
});

it('writes no audit row for a refusal, a replay or a rolled-back post (AC-61)', function () {
    $x = pbtWorld();
    $body = pbtBody($x);
    pbtPost($x['actor'], $body);
    $audit = count(pbtAudit());

    pbtPost($x['actor'], $body);
    pbtRefusal($x['actor'], pbtBody($x, ['amount' => '0']));
    pbtRefusal($x['actor'], pbtBody($x, ['counter_account_id' => $x['w']['sales']]));
    pbtRefusal($x['actor'], pbtBody($x, ['type' => 'withdrawal', 'amount' => '1000', 'counter_account_id' => $x['loan']]));
    pbtRefusal($x['actor'], array_merge($body, ['amount' => '31']));

    expect(count(pbtAudit()))->toBe($audit);
});

// ------------------------------------------------------------------ plan Ruling 7: the construction on the stand-in

/**
 * Each statement after the BEGIN that reads one of the four tables of the lock order, as `[table, first binding]`.
 *
 * @param  list<string>  $after
 * @param  list<list<mixed>>  $bindings
 * @return list<array{0: string, 1: mixed}>
 */
function pbtLockKinds(array $after, array $bindings): array
{
    $kinds = [];

    foreach ($after as $index => $sql) {
        foreach (['accounts', 'financial_accounts', 'bank_transactions', 'journal_lines'] as $table) {
            if (preg_match('/^\s*select\b.*\bfrom\s+"'.$table.'"/is', $sql) === 1) {
                $kinds[] = [$table, $bindings[$index][0] ?? null];

                break;
            }
        }
    }

    return $kinds;
}

it('looks the movement up and peeks the financial account before the transaction, then locks the accounts ascending, the financial account, reads the movement, then the balance (plan Ruling 7, both id orders)', function (string $counterId, bool $moneyOut) {
    $x = pbtWorld();
    $counter = FinanceSeed::account('3100', ['id' => $counterId, 'type' => 'equity', 'normal_balance' => 'credit', 'subtype' => 'capital']);
    $ledger = strtoupper($x['w']['bank']);

    [$before, $after, $thrown, $bindings] = cashStatementsAroundTransaction(fn () => pbtPost($x['actor'], pbtBody($x, [
        'type' => $moneyOut ? 'withdrawal' : 'deposit', 'amount' => '1', 'counter_account_id' => $counter,
    ])));

    expect($thrown)->toBeNull()
        ->and(cashStatementsOn($before, 'bank_transactions'))->toHaveCount(1)
        ->and(cashStatementsOn($before, 'financial_accounts'))->toHaveCount(1)
        ->and(cashStatementsOn($before, 'journal_lines'))->toBe([])
        ->and(cashStatementsOn($before, 'accounts'))->toBe([])
        ->and($after[0])->toMatch('/\bfrom\s+"accounts"/i');

    $kinds = pbtLockKinds($after, $bindings);
    $head = array_column(array_slice($kinds, 0, $moneyOut ? 6 : 5), 0);

    // L1 the two accounts, L2 the financial account, the plain look-up, the counter account's chart read, then the balance.
    expect($head)->toBe($moneyOut
        ? ['accounts', 'accounts', 'financial_accounts', 'bank_transactions', 'accounts', 'journal_lines']
        : ['accounts', 'accounts', 'financial_accounts', 'bank_transactions', 'accounts']);

    $first = strtoupper((string) $kinds[0][1]);
    $second = strtoupper((string) $kinds[1][1]);

    expect($first < $second)->toBeTrue('the two accounts are locked in ascending id order')
        ->and([$first, $second])->toEqualCanonicalizing([strtoupper($counter), $ledger])
        ->and(strtoupper($counterId) < $ledger)->toBe($counterId === PBT_LOW);
})->with([
    'counter below the ledger account, money in' => [PBT_LOW, false],
    'counter above the ledger account, money in' => [PBT_HIGH, false],
    'counter below the ledger account, money out' => [PBT_LOW, true],
    'counter above the ledger account, money out' => [PBT_HIGH, true],
]);
