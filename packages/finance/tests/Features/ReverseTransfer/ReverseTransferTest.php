<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\ReverseTransfer;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Finance\AccountRefusal;
use Flexipos\Contracts\Finance\FinancialAccounts;
use Flexipos\Contracts\Finance\PeriodRefusal;
use Flexipos\Contracts\Finance\PostingRefusal;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Contracts\Finance\PostingService;
use Flexipos\Contracts\Finance\ReversalRequest;
use Flexipos\Finance\Cash\BankTransactionRows;
use Flexipos\Finance\Cash\TransferStatus;
use Flexipos\Finance\Cash\TransferView;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\PostTransfer\PostTransfer;
use Flexipos\Finance\Features\PostTransfer\PostTransferHandler;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransfer;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransferHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Finance\Tests\Support\CashPostingSpy;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceRefusals;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-042 plan step E2 - ReverseTransfer (AC-59 to AC-66 except [ENGINE],
| AC-72, plan Ruling 8)
|--------------------------------------------------------------------------
|
| A transfer of 30.0000 from the till (100.0000) to the bank account (nothing)
| is posted by the real PostTransfer handler first, on March 15th, so each test
| reverses what the register really wrote. `cashWorld()` is called once per test.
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

/**
 * @param  array<array-key, mixed>  $body
 */
function rtrReverse(?string $actor, array $body): TransferView
{
    return app(ReverseTransferHandler::class)->handle(new ReverseTransfer($body, $actor));
}

/**
 * The till, the bank account, a posted transfer, and an actor who may reverse and nothing else.
 *
 * @return array{w: array<string, mixed>, till: string, bank: string, id: string, view: TransferView, actor: string, adjuster: string}
 */
function rtrWorld(): array
{
    $w = cashWorld();

    CashSeed::entry($w['periods'][1], '2026-01-10', [[$w['cash'], '100.0000', '0.0000'], [$w['equity'], '0.0000', '100.0000']]);

    $till = CashSeed::financialAccount($w['cash'], ['code' => 'TILL']);
    $bank = CashSeed::financialAccount($w['bank'], ['code' => 'BANK', 'type' => 'bank']);
    $poster = FinanceSeed::actor('poster', FinancePermissions::CASH_TRANSFER);
    $id = strtoupper((string) Str::ulid());

    $view = app(PostTransferHandler::class)->handle(new PostTransfer([
        'transfer_id' => $id, 'from_financial_account_id' => $till, 'to_financial_account_id' => $bank,
        'amount' => '30', 'transfer_date' => '2026-03-15', 'reference' => 'R-1', 'description' => 'Bank it',
    ], $poster));

    return [
        'w' => $w, 'till' => $till, 'bank' => $bank, 'id' => $id, 'view' => $view,
        'actor' => FinanceSeed::actor('reverser', FinancePermissions::CASH_REVERSE),
        'adjuster' => FinanceSeed::actor('adjuster', FinancePermissions::CASH_REVERSE, FinancePermissions::PERIODS_POST_ADJUSTMENT),
    ];
}

/**
 * @param  array<string, mixed>  $x
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function rtrBody(array $x, array $over = []): array
{
    return array_merge(['transfer_id' => $x['id'], 'reversal_date' => '2026-03-20', 'reason' => 'Posted to the wrong account'], $over);
}

/**
 * @return list<array<string, mixed>>
 */
function rtrLegs(string $transferId): array
{
    return FinanceSeed::connection()->table('bank_transactions')->where('transfer_id', $transferId)->orderByDesc('type')->get()
        ->map(static fn (object $row): array => (array) $row)->all();
}

function rtrBalance(string $financialAccountId): string
{
    return app(FinancialAccounts::class)->balance($financialAccountId);
}

it('reverses the entry, cancels both legs, adds none, restores the balances and writes one audit row (AC-59, AC-72)', function () {
    $x = rtrWorld();
    $before = rtrLegs($x['id']);
    $connection = FinanceSeed::connection();

    $view = rtrReverse($x['actor'], rtrBody($x));

    expect($connection->transactionLevel())->toBe(0);

    $after = rtrLegs($x['id']);
    $reversal = (array) $connection->table('journal_entries')->where('reversal_of_id', $x['view']->journalEntryId)->first();

    expect($after)->toHaveCount(2)
        ->and(cashState()['legs'])->toBe(2)
        ->and($reversal['entry_date'])->toBe('2026-03-20')
        ->and($reversal['description'])->toBe('Posted to the wrong account')
        ->and((array) $connection->table('journal_entries')->where('id', $x['view']->journalEntryId)->first())->toMatchArray(['status' => 'reversed', 'reversed_by_id' => $reversal['id']]);

    // Every column of both legs is what it was, except the status and the reversal record.
    foreach ([0, 1] as $i) {
        expect(array_merge($before[$i], [
            'status' => 'cancelled', 'reversal_entry_id' => $reversal['id'], 'reversal_date' => '2026-03-20',
            'reversal_reason' => 'Posted to the wrong account', 'reversed_at' => '2026-11-10 10:00:00.000', 'reversed_by' => $x['actor'],
            'updated_at' => '2026-11-10 10:00:00.000',
        ]))->toEqual($after[$i]);
    }

    // The reversal swaps the sides of the original entry.
    $lines = $connection->table('journal_lines')->where('entry_id', $reversal['id'])->orderBy('line_no')->get()->map(static fn (object $r): array => (array) $r)->all();

    $sides = [];

    foreach ($lines as $line) {
        $sides[strtoupper((string) $line['account_id'])] = [(float) $line['debit'], (float) $line['credit']];
    }

    expect($sides)->toEqual([strtoupper($x['w']['cash']) => [30.0, 0.0], strtoupper($x['w']['bank']) => [0.0, 30.0]])
        ->and($lines)->toHaveCount(2)
        ->and(rtrBalance($x['till']))->toBe('100.0000')
        ->and(rtrBalance($x['bank']))->toBe('0.0000');

    expect($view->status)->toBe(TransferStatus::Reversed)
        ->and($view->replayed)->toBeFalse()
        ->and($view->reversalEntryId)->toBe($reversal['id'])
        ->and($view->reversalEntryNumber)->toBe($reversal['number'])
        ->and($view->journalEntryNumber)->toBe($x['view']->journalEntryNumber)
        ->and($view->reversalDate)->toBe('2026-03-20')
        ->and($view->reversalReason)->toBe('Posted to the wrong account')
        ->and($view->reversedAt)->toBe('2026-11-10 10:00:00.000')
        ->and($view->reversedBy)->toBe($x['actor'])
        ->and($view->amount)->toBe('30.0000')
        ->and($view->outAmount)->toBe('-30.0000');

    $audit = $connection->table('audit_logs')->orderBy('id')->get()->map(static fn (object $r): array => (array) $r)->all();

    expect(array_column($audit, 'action'))->toBe(['journal_entry_posted', 'transfer_posted', 'journal_entry_reversed', 'transfer_reversed'])
        ->and($audit[3])->toMatchArray(['module' => 'finance', 'subject_type' => 'transfer', 'subject_id' => $x['id'], 'actor_id' => $x['actor']])
        ->and(json_decode((string) $audit[3]['after'], true))->toBe([
            'from_financial_account_id' => $x['till'],
            'to_financial_account_id' => $x['bank'],
            'amount' => '30.0000',
            'transfer_date' => '2026-03-15',
            'reference' => 'R-1',
            'journal_entry_id' => $x['view']->journalEntryId,
            'reversal_date' => '2026-03-20',
            'reason' => 'Posted to the wrong account',
            'reversal_entry_id' => $reversal['id'],
            'reversal_entry_number' => $reversal['number'],
        ]);
});

it('refuses an unknown transfer, replays the identical request and refuses any other as already_reversed, never as a conflict (AC-60)', function () {
    $x = rtrWorld();

    FinanceRefusals::expect(FinanceRefusal::TransferNotFound, fn () => rtrReverse($x['actor'], rtrBody($x, ['transfer_id' => strtoupper((string) Str::ulid())])));

    $first = rtrReverse($x['actor'], rtrBody($x));
    $state = cashState();

    // The identical request, by another employee, much later, replays: no BEGIN, no write.
    [$before, $after, $thrown] = cashStatementsAroundTransaction(fn () => rtrReverse($x['adjuster'], rtrBody($x, ['reason' => '  Posted to the wrong account '])));

    expect($thrown)->toBeNull()
        ->and($after)->toBe([])
        ->and(array_values(array_filter($before, static fn (string $sql): bool => preg_match('/^\s*(insert|update|delete)\b/i', $sql) === 1)))->toBe([])
        ->and(cashState())->toBe($state);

    $replay = rtrReverse($x['adjuster'], rtrBody($x));

    expect($replay->replayed)->toBeTrue()
        ->and(array_merge((array) $replay, ['replayed' => false]))->toEqual((array) $first);

    foreach ([['reversal_date' => '2026-03-21'], ['reason' => 'Another reason']] as $over) {
        $refused = FinanceRefusals::expect(FinanceRefusal::AlreadyReversed, fn () => rtrReverse($x['actor'], rtrBody($x, $over)));

        expect($refused->context)->toBe(['transfer_id' => $x['id']]);
    }

    expect(cashState())->toBe($state);
});

it('refuses a missing, blank, over-long or malformed reason, and a date before the transfer, and keeps the transfer posted (AC-61)', function () {
    $x = rtrWorld();
    $state = cashState();

    foreach ([[null, FinanceRefusal::ReasonRequired], ['   ', FinanceRefusal::ReasonRequired], [str_repeat('x', 501), FinanceRefusal::InvalidReason], ["bad\x07reason", FinanceRefusal::InvalidReason], [5, FinanceRefusal::InvalidReason]] as [$reason, $code]) {
        FinanceRefusals::expect($code, fn () => rtrReverse($x['actor'], rtrBody($x, ['reason' => $reason])));
    }

    $absent = rtrBody($x);
    unset($absent['reason']);

    FinanceRefusals::expect(FinanceRefusal::ReasonRequired, fn () => rtrReverse($x['actor'], $absent));
    FinanceRefusals::expect(FinanceRefusal::InvalidDate, fn () => rtrReverse($x['actor'], rtrBody($x, ['reversal_date' => '2026-02-30'])));
    FinanceRefusals::expect(FinanceRefusal::InvalidTransferId, fn () => rtrReverse($x['actor'], rtrBody($x, ['transfer_id' => 'nope'])));
    FinanceRefusals::expect(FinanceRefusal::UnknownField, fn () => rtrReverse($x['actor'], rtrBody($x, ['amount' => '1'])));

    $early = cashRefusal(fn () => rtrReverse($x['actor'], rtrBody($x, ['reversal_date' => '2026-03-14'])));

    expect($early)->toBeInstanceOf(PostingRefused::class)
        ->and($early->reason)->toBe(PostingRefusal::ReversalBeforeOriginal)
        ->and(cashState())->toBe($state)
        ->and(array_column(rtrLegs($x['id']), 'status'))->toBe(['pending', 'pending']);

    // The trimmed reason is stored on the legs and the entry.
    rtrReverse($x['actor'], rtrBody($x, ['reason' => '  Wrong till ']));

    $entry = (array) FinanceSeed::connection()->table('journal_entries')->where('reversal_of_id', $x['view']->journalEntryId)->first();

    expect(array_unique(array_column(rtrLegs($x['id']), 'reversal_reason')))->toBe(['Wrong till'])
        ->and($entry['description'])->toBe('Wrong till');
});

it('returns a refusal of the reversal date unchanged and leaves the transfer posted (AC-62)', function () {
    $x = rtrWorld();
    $connection = FinanceSeed::connection();
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][4])->update(['status' => 'closed']);
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][5])->update(['status' => 'soft_closed']);
    $state = cashState();

    foreach ([
        ['2026-04-10', PeriodRefusal::PeriodClosed, $x['actor']],
        ['2026-04-10', PeriodRefusal::PeriodClosed, $x['adjuster']],
        ['2026-05-10', PeriodRefusal::PeriodSoftClosed, $x['actor']],
        ['2027-06-01', PeriodRefusal::NoFiscalPeriod, $x['actor']],
    ] as [$date, $reason, $actor]) {
        $refused = cashRefusal(fn () => rtrReverse($actor, rtrBody($x, ['reversal_date' => $date])));

        expect($refused)->toBeInstanceOf(PostingRefused::class)
            ->and($refused->reason)->toBe($reason)
            ->and(cashState())->toBe($state)
            ->and(array_column(rtrLegs($x['id']), 'status'))->toBe(['pending', 'pending']);
    }

    expect(rtrReverse($x['adjuster'], rtrBody($x, ['reversal_date' => '2026-05-10']))->status)->toBe(TransferStatus::Reversed);
});

it('names the source before the destination when an account is not usable, and passes a ledger refusal through unchanged (AC-63)', function () {
    $x = rtrWorld();
    $connection = FinanceSeed::connection();
    $state = cashState();

    $connection->table('financial_accounts')->whereIn('id', [$x['till'], $x['bank']])->update(['is_active' => false]);

    expect(FinanceRefusals::expect(FinanceRefusal::FinancialAccountInactive, fn () => rtrReverse($x['actor'], rtrBody($x)))->context)->toBe(['financial_account_id' => $x['till']]);

    $connection->table('financial_accounts')->where('id', $x['till'])->update(['is_active' => true]);

    expect(FinanceRefusals::expect(FinanceRefusal::FinancialAccountInactive, fn () => rtrReverse($x['actor'], rtrBody($x)))->context)->toBe(['financial_account_id' => $x['bank']]);

    $connection->table('financial_accounts')->where('id', $x['bank'])->update(['is_active' => true, 'deleted_at' => FinanceSeed::NOW]);

    FinanceRefusals::expect(FinanceRefusal::FinancialAccountNotLive, fn () => rtrReverse($x['actor'], rtrBody($x)));

    $connection->table('financial_accounts')->where('id', $x['bank'])->update(['deleted_at' => null]);
    $connection->table('accounts')->where('id', $x['w']['bank'])->update(['is_active' => false]);

    $refused = cashRefusal(fn () => rtrReverse($x['actor'], rtrBody($x)));

    expect($refused)->toBeInstanceOf(PostingRefused::class)
        ->and($refused->reason)->toBe(AccountRefusal::AccountInactive)
        ->and(cashState())->toBe($state);
});

it('refuses a reversal that would take money the destination no longer has, unless it may go negative (AC-64)', function () {
    $x = rtrWorld();
    // The bank account spends 20.0000 of the 30.0000 it received.
    CashSeed::entry($x['w']['periods'][3], '2026-03-16', [[$x['w']['sales'], '20.0000', '0.0000'], [$x['w']['bank'], '0.0000', '20.0000']]);
    $state = cashState();

    $refused = FinanceRefusals::expect(FinanceRefusal::InsufficientBalance, fn () => rtrReverse($x['actor'], rtrBody($x)));

    expect($refused->context)->toBe(['balance' => '10.0000', 'amount' => '30.0000'])
        ->and(cashState())->toBe($state);

    FinanceSeed::connection()->table('financial_accounts')->where('id', $x['bank'])->update(['allow_negative' => true]);

    expect(rtrReverse($x['actor'], rtrBody($x))->status)->toBe(TransferStatus::Reversed)
        ->and(rtrBalance($x['bank']))->toBe('-20.0000');
});

it('refuses a transfer with a reconciled leg and writes nothing (AC-65)', function () {
    $x = rtrWorld();
    FinanceSeed::connection()->table('bank_transactions')->where('transfer_id', $x['id'])->where('type', 'transfer_in')->update(['status' => 'reconciled']);
    $state = cashState();
    $legs = rtrLegs($x['id']);

    $refused = FinanceRefusals::expect(FinanceRefusal::TransferReconciled, fn () => rtrReverse($x['actor'], rtrBody($x)));

    expect($refused->context)->toBe(['transfer_id' => $x['id']])
        ->and(cashState())->toBe($state)
        ->and(rtrLegs($x['id']))->toBe($legs);
});

it('answers a reversal that lost the race with a replay of the winner, or already_reversed (AC-66)', function (string $winnerReason, bool $replayed) {
    $x = rtrWorld();
    $connection = FinanceSeed::connection();

    // Between the outside look-up and the row locks a competing reversal commits: both legs are cancelled.
    app()->bind(BankTransactionRows::class, fn () => new class(app(TenantConnection::class), $x['id'], $winnerReason) extends BankTransactionRows
    {
        public function __construct(TenantConnection $tenant, private readonly string $transferId, private readonly string $reason)
        {
            parent::__construct($tenant);
        }

        public function legsOfTransferUnlocked(string $transferId): array
        {
            $legs = parent::legsOfTransferUnlocked($transferId);

            $this->flip();

            return $legs;
        }

        private bool $flipped = false;

        private function flip(): void
        {
            if ($this->flipped) {
                return;
            }

            $this->flipped = true;

            FinanceSeed::connection()->table('bank_transactions')->where('transfer_id', $this->transferId)->update([
                'status' => 'cancelled', 'reversal_date' => '2026-03-20', 'reversal_reason' => $this->reason,
            ]);
        }
    });

    $state = cashState();

    if ($replayed) {
        $view = rtrReverse($x['actor'], rtrBody($x));

        expect($view->replayed)->toBeTrue()->and($view->status)->toBe(TransferStatus::Reversed);
    } else {
        FinanceRefusals::expect(FinanceRefusal::AlreadyReversed, fn () => rtrReverse($x['actor'], rtrBody($x)));
    }

    expect(cashState())->toBe($state)
        ->and($connection->table('journal_entries')->whereNotNull('reversal_of_id')->count())->toBe(0);
})->with([
    'the same reason' => ['Posted to the wrong account', true],
    'another reason' => ['Another reason', false],
]);

it('asserts that its compare-and-set changed exactly two rows, and rolls back when the legs moved after the lock (AC-66)', function () {
    $x = rtrWorld();
    $real = app(PostingService::class);

    // The legs are flipped to cancelled after the handler read them locked but before it flips them itself.
    app()->instance(PostingService::class, new CashPostingSpy($real, null, function (ReversalRequest $request) use ($x): void {
        FinanceSeed::connection()->table('bank_transactions')->where('transfer_id', $x['id'])->update(['status' => 'cancelled']);
    }));

    $state = cashState();

    expect(fn () => rtrReverse($x['actor'], rtrBody($x)))->toThrow(RuntimeException::class, 'changed 0 movements instead of 2');

    // The flip, the service's reversal and the audit rows all happened inside the handler's transaction, so all went.
    expect(cashState())->toBe($state)
        ->and(array_column(rtrLegs($x['id']), 'status'))->toBe(['pending', 'pending'])
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
});

it('catches the legs up when the entry was already reversed with the same date and reason through the journal path, even into a destination that may not go negative (plan Ruling 8 step 9, Q-1, D-9)', function () {
    $x = rtrWorld();
    $connection = FinanceSeed::connection();

    // The journal path has already taken the 30.0000 back out of the bank account, which may not go negative: its balance
    // is now below the amount. The catch-up moves no money, so the destination's overdraft rule (AC-64) is not applied.
    $reversal = $connection->transaction(fn () => app(PostingService::class)->reverse(new ReversalRequest($x['view']->journalEntryId, '2026-03-20', 'Posted to the wrong account', $x['actor'])));

    expect(array_column(rtrLegs($x['id']), 'status'))->toBe(['pending', 'pending'])
        ->and((bool) $connection->table('financial_accounts')->where('id', $x['bank'])->value('allow_negative'))->toBeFalse()
        ->and(rtrBalance($x['bank']))->toBe('0.0000');

    $view = rtrReverse($x['actor'], rtrBody($x));

    expect($view->status)->toBe(TransferStatus::Reversed)
        ->and($view->replayed)->toBeFalse()
        ->and($view->reversalEntryId)->toBe($reversal->id)
        ->and(rtrBalance($x['bank']))->toBe('0.0000')
        ->and(array_column(rtrLegs($x['id']), 'status'))->toBe(['cancelled', 'cancelled'])
        ->and($connection->table('journal_entries')->whereNotNull('reversal_of_id')->count())->toBe(1)
        ->and($connection->table('audit_logs')->where('action', 'transfer_reversed')->count())->toBe(1);
});

it('needs finance.cash.reverse, and no other key grants it (AC-70)', function () {
    $x = rtrWorld();
    $others = FinanceSeed::actor('others', FinancePermissions::CASH_TRANSFER, FinancePermissions::CASH_MANAGE, FinancePermissions::CASH_VIEW, FinancePermissions::JOURNAL_REVERSE);

    foreach ([$others, FinanceSeed::nobody(), null] as $actor) {
        [$statements, $thrown] = cashStatements(fn () => rtrReverse($actor, ['bogus' => 1]));

        expect($thrown)->toBeInstanceOf(FinanceRefused::class)
            ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted)
            ->and($thrown instanceof FinanceRefused ? $thrown->context : null)->toBe(['permission' => FinancePermissions::CASH_REVERSE])
            ->and(cashStatementsOn($statements, 'bank_transactions'))->toBe([])
            ->and(cashStatementsOn($statements, 'financial_accounts'))->toBe([]);
    }

    expect(array_column(rtrLegs($x['id']), 'status'))->toBe(['pending', 'pending']);
});

it('locks the ledger accounts, then the financial accounts, then the legs, and reads the destination balance after them (plan Ruling 9)', function () {
    $x = rtrWorld();

    [$before, $after, $thrown, $bindings] = cashStatementsAroundTransaction(fn () => rtrReverse($x['actor'], rtrBody($x)));

    expect($thrown)->toBeNull()
        ->and(cashStatementsOn($before, 'bank_transactions'))->toHaveCount(1)
        ->and(cashStatementsOn($before, 'financial_accounts'))->toHaveCount(1)
        ->and(cashStatementsOn($before, 'journal_lines'))->toBe([]);

    $kinds = [];

    foreach ($after as $index => $sql) {
        foreach (['accounts', 'financial_accounts', 'bank_transactions', 'journal_lines'] as $table) {
            if (preg_match('/\bfrom\s+"'.$table.'"/i', $sql) === 1) {
                $kinds[] = ['kind' => $table, 'id' => $bindings[$index][0] ?? null];

                break;
            }
        }
    }

    $head = array_slice($kinds, 0, 6);

    expect(array_column($head, 'kind'))->toBe(['accounts', 'accounts', 'financial_accounts', 'financial_accounts', 'bank_transactions', 'journal_lines'])
        ->and($head[0]['id'] < $head[1]['id'])->toBeTrue()
        ->and($head[2]['id'] < $head[3]['id'])->toBeTrue();
});
