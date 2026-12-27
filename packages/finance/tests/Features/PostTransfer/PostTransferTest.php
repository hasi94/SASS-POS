<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\PostTransfer;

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
use Flexipos\Finance\Cash\BankTransactionWriter;
use Flexipos\Finance\Cash\TransferStatus;
use Flexipos\Finance\Cash\TransferView;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\PostTransfer\PostTransfer;
use Flexipos\Finance\Features\PostTransfer\PostTransferHandler;
use Flexipos\Finance\Journal\LedgerReads;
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
| T-042 plan step E1 - PostTransfer (AC-39 to AC-58 except [ENGINE], AC-69,
| AC-72, and the construction of plan Ruling 9 on the stand-in)
|--------------------------------------------------------------------------
|
| The handler owns the transaction: every call is made outside one. The till
| holds 100.0000 in the ledger before each test, on January 10th, and the bank
| account holds nothing. `cashWorld()` is called once per test.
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
function ptrPost(?string $actor, array $body): TransferView
{
    return app(PostTransferHandler::class)->handle(new PostTransfer($body, $actor));
}

/**
 * The till (100.0000, branch-scoped), a company-wide bank account (nothing), the
 * world they map onto, and an actor who may post transfers and nothing else.
 *
 * @return array{w: array<string, mixed>, till: string, bank: string, branch: string, actor: string, adjuster: string}
 */
function ptrWorld(): array
{
    $w = cashWorld();
    $branch = AccessSeed::branch();

    CashSeed::entry($w['periods'][1], '2026-01-10', [[$w['cash'], '100.0000', '0.0000'], [$w['equity'], '0.0000', '100.0000']]);

    return [
        'w' => $w,
        'till' => CashSeed::financialAccount($w['cash'], ['code' => 'TILL', 'branch_id' => strtoupper($branch)]),
        'bank' => CashSeed::financialAccount($w['bank'], ['code' => 'BANK', 'type' => 'bank']),
        'branch' => strtoupper($branch),
        'actor' => FinanceSeed::actor('xfer', FinancePermissions::CASH_TRANSFER),
        'adjuster' => FinanceSeed::actor('adjuster', FinancePermissions::CASH_TRANSFER, FinancePermissions::PERIODS_POST_ADJUSTMENT),
    ];
}

/**
 * @param  array<string, mixed>  $x
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function ptrBody(array $x, array $over = []): array
{
    return array_merge([
        'transfer_id' => strtoupper((string) Str::ulid()),
        'from_financial_account_id' => $x['till'],
        'to_financial_account_id' => $x['bank'],
        'amount' => '30',
        'transfer_date' => '2026-03-15',
    ], $over);
}

/**
 * The refusal a post ends in, or the test fails.
 *
 * @param  array<array-key, mixed>  $body
 */
function ptrRefusal(?string $actor, array $body): FinanceRefused|PostingRefused|AccountRefused
{
    return cashRefusal(fn () => ptrPost($actor, $body));
}

/**
 * @return list<array<string, mixed>>
 */
function ptrLegs(string $transferId): array
{
    return FinanceSeed::connection()->table('bank_transactions')->where('transfer_id', $transferId)->orderByDesc('type')->get()
        ->map(static fn (object $row): array => (array) $row)->all();
}

function ptrBalance(string $financialAccountId): string
{
    return app(FinancialAccounts::class)->balance($financialAccountId);
}

it('posts one entry and two legs, compared whole, and answers with the transfer (AC-45, AC-46, AC-72)', function () {
    $x = ptrWorld();
    $body = ptrBody($x, ['amount' => '30.5', 'reference' => ' INV-9 ', 'description' => 'Bank the takings']);

    $view = ptrPost($x['actor'], $body);

    expect(FinanceSeed::connection()->transactionLevel())->toBe(0);

    $entry = (array) FinanceSeed::connection()->table('journal_entries')->where('source_type', 'bank_transaction')->first();

    expect($entry)->toMatchArray([
        'source_id' => $body['transfer_id'],
        'source_purpose' => 'transfer',
        'entry_date' => '2026-03-15',
        'branch_id' => null,
        'description' => 'Bank the takings',
        'status' => 'posted',
        'posted_by' => $x['actor'],
        'created_by' => $x['actor'],
        'number' => 'JE-000001',
    ])->and((bool) $entry['is_auto'])->toBeFalse()
        ->and((float) $entry['total_debit'])->toBe(30.5)
        ->and((float) $entry['total_credit'])->toBe(30.5);

    $lines = FinanceSeed::connection()->table('journal_lines')->where('entry_id', $entry['id'])->orderBy('line_no')->get()
        ->map(static fn (object $row): array => (array) $row)->all();

    // Line 1 debits the destination's ledger account, line 2 credits the source's, each with its own account's branch.
    expect($lines)->toHaveCount(2)
        ->and([strtoupper((string) $lines[0]['account_id']), (float) $lines[0]['debit'], (float) $lines[0]['credit'], $lines[0]['branch_id']])
        ->toBe([strtoupper($x['w']['bank']), 30.5, 0.0, null])
        ->and([strtoupper((string) $lines[1]['account_id']), (float) $lines[1]['debit'], (float) $lines[1]['credit'], $lines[1]['branch_id'] === null ? null : strtoupper((string) $lines[1]['branch_id'])])
        ->toBe([strtoupper($x['w']['cash']), 0.0, 30.5, $x['branch']]);

    $legs = ptrLegs($body['transfer_id']);
    $normalised = array_map(static function (array $leg): array {
        $leg['amount'] = number_format((float) $leg['amount'], 4, '.', '');

        return $leg;
    }, $legs);

    $common = [
        'transaction_date' => '2026-03-15', 'reference' => 'INV-9', 'description' => 'Bank the takings', 'status' => 'pending',
        'journal_entry_id' => $entry['id'], 'transfer_id' => $body['transfer_id'], 'reversal_entry_id' => null, 'reversal_date' => null,
        'reversal_reason' => null, 'reversed_at' => null, 'reversed_by' => null, 'created_by' => $x['actor'],
        'created_at' => '2026-11-10 10:00:00.000', 'updated_at' => '2026-11-10 10:00:00.000',
    ];

    expect($normalised)->toEqual([
        array_merge(['id' => $view->outMovementId, 'financial_account_id' => $x['till'], 'type' => 'transfer_out', 'amount' => '-30.5000', 'contra_financial_account_id' => $x['bank']], $common),
        array_merge(['id' => $view->inMovementId, 'financial_account_id' => $x['bank'], 'type' => 'transfer_in', 'amount' => '30.5000', 'contra_financial_account_id' => $x['till']], $common),
    ]);

    expect($view)->toEqual(new TransferView(
        $body['transfer_id'], '2026-03-15', $x['till'], $x['bank'], '30.5000', '-30.5000', '30.5000', 'INV-9', 'Bank the takings',
        TransferStatus::Posted, $entry['id'], 'JE-000001', $view->outMovementId, $view->inMovementId,
        null, null, null, null, null, null, false,
    ))->and(ptrBalance($x['till']))->toBe('69.5000')
        ->and(ptrBalance($x['bank']))->toBe('30.5000');

    // Two audit rows in all: the service's own, and the transfer's (AC-72).
    $audit = FinanceSeed::connection()->table('audit_logs')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();

    expect(array_column($audit, 'action'))->toBe(['journal_entry_posted', 'transfer_posted'])
        ->and($audit[1])->toMatchArray(['module' => 'finance', 'subject_type' => 'transfer', 'subject_id' => $body['transfer_id'], 'actor_id' => $x['actor']])
        ->and(json_decode((string) $audit[1]['after'], true))->toBe([
            'from_financial_account_id' => $x['till'],
            'to_financial_account_id' => $x['bank'],
            'amount' => '30.5000',
            'transfer_date' => '2026-03-15',
            'reference' => 'INV-9',
            'journal_entry_id' => $entry['id'],
            'journal_entry_number' => 'JE-000001',
        ]);
});

it('reaches the other leg, the transfer and the entry from either leg (AC-46)', function () {
    $x = ptrWorld();
    $view = ptrPost($x['actor'], ptrBody($x));
    $connection = FinanceSeed::connection();

    foreach ([$view->outMovementId, $view->inMovementId] as $legId) {
        $leg = (array) $connection->table('bank_transactions')->where('id', $legId)->first();
        $other = (array) $connection->table('bank_transactions')->where('transfer_id', $leg['transfer_id'])->where('id', '<>', $legId)->first();
        $entry = (array) $connection->table('journal_entries')->where('id', $leg['journal_entry_id'])->first();

        expect($other['contra_financial_account_id'])->toBe($leg['financial_account_id'])
            ->and($leg['contra_financial_account_id'])->toBe($other['financial_account_id'])
            ->and($entry['source_id'])->toBe($leg['transfer_id'])
            ->and($other['journal_entry_id'])->toBe($leg['journal_entry_id']);
    }
});

it('leaves nothing written when the posting service, the gate or the chart refuses, and passes every code through unchanged (AC-47, AC-48)', function () {
    $x = ptrWorld();
    $connection = FinanceSeed::connection();
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][3])->update(['status' => 'closed']);
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][4])->update(['status' => 'soft_closed']);
    $state = cashState();

    foreach ([
        ['2026-03-15', PeriodRefusal::PeriodClosed, $x['actor']],
        ['2026-03-15', PeriodRefusal::PeriodClosed, $x['adjuster']],
        ['2026-04-15', PeriodRefusal::PeriodSoftClosed, $x['actor']],
        ['2027-06-01', PeriodRefusal::NoFiscalPeriod, $x['actor']],
    ] as [$date, $reason, $actor]) {
        $refused = ptrRefusal($actor, ptrBody($x, ['transfer_date' => $date]));

        expect($refused)->toBeInstanceOf(PostingRefused::class)
            ->and($refused->reason)->toBe($reason)
            ->and($refused->field)->toBe('entry_date')
            ->and(cashState())->toBe($state)
            ->and($connection->transactionLevel())->toBe(0);
    }

    // The permission to post an adjustment decides a soft-closed period, and only that (AC-48).
    $view = ptrPost($x['adjuster'], ptrBody($x, ['transfer_date' => '2026-04-15']));

    expect($view->transferDate)->toBe('2026-04-15')->and(cashState()['entries'])->toBe($state['entries'] + 1);
});

it('names the source before the destination, and names the field (AC-49)', function () {
    $x = ptrWorld();
    $off = CashSeed::financialAccount(FinanceSeed::account('1012', ['subtype' => 'cash']), ['code' => 'OFF', 'is_active' => false]);
    $gone = CashSeed::financialAccount(FinanceSeed::account('1013', ['subtype' => 'cash']), ['code' => 'GONE', 'deleted_at' => FinanceSeed::NOW]);
    $unknown = strtoupper((string) Str::ulid());

    $cases = [
        'both inactive, the source is named' => [$off, CashSeed::financialAccount(FinanceSeed::account('1014', ['subtype' => 'cash']), ['code' => 'OFF2', 'is_active' => false]), FinanceRefusal::FinancialAccountInactive, 'from_financial_account_id'],
        'only the destination inactive' => [$x['till'], $off, FinanceRefusal::FinancialAccountInactive, 'to_financial_account_id'],
        'unknown source' => [$unknown, $x['bank'], FinanceRefusal::FinancialAccountNotFound, 'from_financial_account_id'],
        'deleted destination' => [$x['till'], $gone, FinanceRefusal::FinancialAccountNotLive, 'to_financial_account_id'],
        'unknown source and deleted destination' => [$unknown, $gone, FinanceRefusal::FinancialAccountNotFound, 'from_financial_account_id'],
    ];

    $state = cashState();

    foreach ($cases as $label => [$from, $to, $reason, $field]) {
        $refused = FinanceRefusals::expect($reason, fn () => ptrPost($x['actor'], ptrBody($x, ['from_financial_account_id' => $from, 'to_financial_account_id' => $to])), $label);

        expect($refused->field)->toBe($field);
    }

    expect(cashState())->toBe($state);
});

it('returns the chart refusal unchanged when a mapped ledger account was made unusable since (AC-49)', function () {
    $x = ptrWorld();
    FinanceSeed::connection()->table('accounts')->where('id', $x['w']['bank'])->update(['is_active' => false]);
    $state = cashState();

    $refused = ptrRefusal($x['actor'], ptrBody($x));

    expect($refused)->toBeInstanceOf(PostingRefused::class)
        ->and($refused->reason)->toBe(AccountRefusal::AccountInactive)
        ->and(cashState())->toBe($state);
});

it('leaves no entry, no leg, no audit row and the same next number when the leg insert or the audit write fails (AC-47)', function (string $failing) {
    $x = ptrWorld();
    $state = cashState();

    if ($failing === 'legs') {
        app()->bind(BankTransactionWriter::class, fn () => new class(app(TenantConnection::class)) extends BankTransactionWriter
        {
            public function insertLegs(array $rows): void
            {
                throw new RuntimeException('forced failure on the leg insert');
            }
        });
    } else {
        $real = app(AuditTrail::class);

        app()->instance(AuditTrail::class, new class($real) implements AuditTrail
        {
            public function __construct(private readonly AuditTrail $inner) {}

            public function record(string $module, ?string $actorId, string $action, string $subjectType, string $subjectId, ?array $before, ?array $after, ?string $branchId = null): void
            {
                if ($action === 'transfer_posted') {
                    throw new RuntimeException('forced failure on the audit write');
                }

                $this->inner->record($module, $actorId, $action, $subjectType, $subjectId, $before, $after, $branchId);
            }
        });
    }

    expect(fn () => ptrPost($x['actor'], ptrBody($x)))->toThrow(RuntimeException::class)
        ->and(cashState())->toBe($state)
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
})->with(['legs', 'audit']);

it('makes two distinct transfers of equal content under different ids (AC-50)', function () {
    $x = ptrWorld();

    $first = ptrPost($x['actor'], ptrBody($x, ['amount' => '10']));
    $second = ptrPost($x['actor'], ptrBody($x, ['amount' => '10']));

    expect($second->replayed)->toBeFalse()
        ->and($second->transferId)->not->toBe($first->transferId)
        ->and($second->journalEntryId)->not->toBe($first->journalEntryId)
        ->and(cashState())->toMatchArray(['entries' => 3, 'legs' => 4]);
});

it('replays the same payload after the period closed, an account was deactivated and the balance fell, with the first answer and no write (AC-51)', function () {
    $x = ptrWorld();
    $body = ptrBody($x, ['amount' => '12.5', 'description' => 'x', 'reference' => 'R1']);
    $first = ptrPost($x['actor'], $body);
    $connection = FinanceSeed::connection();

    // The world changes under it: the period closes, both accounts are switched off, and the till is emptied.
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][3])->update(['status' => 'closed']);
    $connection->table('financial_accounts')->whereIn('id', [$x['till'], $x['bank']])->update(['is_active' => false]);
    CashSeed::entry($x['w']['periods'][1], '2026-01-11', [[$x['w']['cash'], '0.0000', '87.5000'], [$x['w']['equity'], '87.5000', '0.0000']]);
    $state = cashState();

    // "12.5" and "12.5000" are one amount, "x" and " x " one text, and the request is not byte for byte the first.
    $again = array_merge($body, ['amount' => '12.5000', 'description' => '  x ', 'reference' => 'R1 ']);

    [$before, $after, $thrown] = cashStatementsAroundTransaction(fn () => ptrPost($x['adjuster'], $again));

    expect($thrown)->toBeNull()
        ->and($after)->toBe([])
        ->and(array_values(array_filter($before, static fn (string $sql): bool => preg_match('/^\s*(insert|update|delete)\b/i', $sql) === 1)))->toBe([])
        ->and(cashState())->toBe($state);

    $replay = ptrPost($x['adjuster'], $again);

    expect($replay->replayed)->toBeTrue()
        ->and(array_merge((array) $replay, ['replayed' => false]))->toEqual((array) $first);
});

it('refuses the same id with any single difference as idempotency_conflict and leaves the stored transfer untouched (AC-52)', function (array $change) {
    $x = ptrWorld();
    $third = CashSeed::financialAccount(FinanceSeed::account('1012', ['subtype' => 'cash']), ['code' => 'THIRD']);
    $body = ptrBody($x, ['reference' => 'R1', 'description' => 'd']);
    ptrPost($x['actor'], $body);
    $state = cashState();
    $legs = ptrLegs($body['transfer_id']);

    $different = array_map(static fn (mixed $value): mixed => $value === 'THIRD' ? $third : $value, $change);

    $refused = FinanceRefusals::expect(FinanceRefusal::IdempotencyConflict, fn () => ptrPost($x['actor'], array_merge($body, $different)));

    expect($refused->context)->toBe(['transfer_id' => $body['transfer_id']])
        ->and(cashState())->toBe($state)
        ->and(ptrLegs($body['transfer_id']))->toBe($legs);
})->with([
    'the source' => [['from_financial_account_id' => 'THIRD']],
    'the destination' => [['to_financial_account_id' => 'THIRD']],
    'the amount' => [['amount' => '30.0001']],
    'the date' => [['transfer_date' => '2026-03-16']],
    'the reference' => [['reference' => 'R2']],
    'no reference' => [['reference' => null]],
    'the description' => [['description' => 'e']],
    'no description' => [['description' => '   ']],
]);

it('replays a transfer that has since been reversed with status reversed, and moves no money again (AC-53)', function () {
    $x = ptrWorld();
    $body = ptrBody($x);
    ptrPost($x['actor'], $body);

    FinanceSeed::connection()->table('bank_transactions')->where('transfer_id', $body['transfer_id'])->update([
        'status' => 'cancelled', 'reversal_date' => '2026-03-20', 'reversal_reason' => 'Mistake',
    ]);
    $state = cashState();

    $replay = ptrPost($x['actor'], $body);

    expect($replay->replayed)->toBeTrue()
        ->and($replay->status->value)->toBe('reversed')
        ->and($replay->reversalReason)->toBe('Mistake')
        ->and(cashState())->toBe($state);
});

it('maps a race lost to a competing post to a replay or an idempotency_conflict, never a key error (AC-54)', function (string $winnerAmount, bool $replayed) {
    $x = ptrWorld();
    $body = ptrBody($x);
    $real = app(PostingService::class);

    // Just before the service looks at the key, a competing transfer under the same id commits its entry and its legs.
    app()->instance(PostingService::class, new CashPostingSpy($real, function (PostingRequest $request) use ($real, $x, $body, $winnerAmount): void {
        $winner = new PostingRequest(
            $request->sourceType, $request->sourceId, $request->sourcePurpose, $request->entryDate, $request->description, null,
            [new PostingLine($x['w']['bank'], $winnerAmount, '0', null, []), new PostingLine($x['w']['cash'], '0', $winnerAmount, null, ['branch_id' => $x['branch']])],
            $request->actorId,
        );
        $posted = $real->post($winner);

        CashSeed::leg($x['till'], ['type' => 'transfer_out', 'amount' => '-'.$winnerAmount, 'contra_financial_account_id' => $x['bank'], 'transfer_id' => $body['transfer_id'], 'journal_entry_id' => $posted->id, 'transaction_date' => '2026-03-15']);
        CashSeed::leg($x['bank'], ['type' => 'transfer_in', 'amount' => $winnerAmount, 'contra_financial_account_id' => $x['till'], 'transfer_id' => $body['transfer_id'], 'journal_entry_id' => $posted->id, 'transaction_date' => '2026-03-15']);
    }));

    if ($replayed) {
        $view = ptrPost($x['actor'], $body);

        expect($view->replayed)->toBeTrue()
            ->and($view->amount)->toBe('30.0000')
            ->and(cashState())->toMatchArray(['entries' => 2, 'legs' => 2])
            ->and(FinanceSeed::connection()->table('journal_entries')->where('source_type', 'bank_transaction')->count())->toBe(1);

        return;
    }

    // The loser is refused and rolled back; on the stand-in the winner shared its transaction, so it goes too.
    FinanceRefusals::expect(FinanceRefusal::IdempotencyConflict, fn () => ptrPost($x['actor'], $body));

    expect(cashState())->toMatchArray(['entries' => 1, 'legs' => 0]);
})->with([
    'the same payload' => ['30.0000', true],
    'a different payload' => ['31.0000', false],
]);

it('answers a race lost for the whole balance from the winner\'s legs, never as insufficient_balance (AC-54)', function (?string $winnerReference, bool $replayed) {
    $x = ptrWorld();
    $body = ptrBody($x, ['amount' => '100']);
    $real = app(PostingService::class);
    $connection = FinanceSeed::connection();

    // The loser blocks on the account lock, then its balance read sees the winner's committed transfer: the first call to
    // the balance read commits the winner's entry and both legs, under the same id, for the whole balance.
    app()->singleton(LedgerReads::class, fn () => new class(app(TenantConnection::class), $real, $x, $body, $winnerReference) extends LedgerReads
    {
        private bool $committed = false;

        /**
         * @param  array<string, mixed>  $x
         * @param  array<string, mixed>  $body
         */
        public function __construct(TenantConnection $tenant, private readonly PostingService $real, private readonly array $x, private readonly array $body, private readonly ?string $reference)
        {
            parent::__construct($tenant);
        }

        public function balanceUnlocked(string $accountId, ?string $asOf = null): string
        {
            if (! $this->committed) {
                $this->committed = true;

                $posted = $this->real->post(new PostingRequest(
                    'bank_transaction', (string) $this->body['transfer_id'], 'transfer', '2026-03-15', null, null,
                    [new PostingLine($this->x['w']['bank'], '100.0000', '0', null, []), new PostingLine($this->x['w']['cash'], '0', '100.0000', null, ['branch_id' => $this->x['branch']])],
                    $this->x['actor'],
                ));

                CashSeed::leg($this->x['till'], ['type' => 'transfer_out', 'amount' => '-100.0000', 'contra_financial_account_id' => $this->x['bank'], 'transfer_id' => $this->body['transfer_id'], 'journal_entry_id' => $posted->id, 'transaction_date' => '2026-03-15', 'reference' => $this->reference]);
                CashSeed::leg($this->x['bank'], ['type' => 'transfer_in', 'amount' => '100.0000', 'contra_financial_account_id' => $this->x['till'], 'transfer_id' => $this->body['transfer_id'], 'journal_entry_id' => $posted->id, 'transaction_date' => '2026-03-15', 'reference' => $this->reference]);
            }

            return parent::balanceUnlocked($accountId, $asOf);
        }
    });

    if ($replayed) {
        $view = ptrPost($x['actor'], $body);

        expect($view->replayed)->toBeTrue()
            ->and($view->amount)->toBe('100.0000')
            ->and(cashState())->toMatchArray(['entries' => 2, 'legs' => 2])
            ->and($connection->table('journal_entries')->where('source_type', 'bank_transaction')->count())->toBe(1)
            ->and(ptrBalance($x['till']))->toBe('0.0000');

        return;
    }

    // The loser is refused and rolled back; on the stand-in the winner shared its transaction, so it goes too.
    FinanceRefusals::expect(FinanceRefusal::IdempotencyConflict, fn () => ptrPost($x['actor'], $body));

    expect(cashState())->toMatchArray(['entries' => 1, 'legs' => 0]);
})->with([
    'the same payload' => [null, true],
    'a different payload' => ['OTHER', false],
]);

it('throws a RuntimeException, not the service\'s refusal, when an entry exists under the key and the transfer has no legs (plan Ruling 7 step 8)', function (string $winnerAmount) {
    $x = ptrWorld();
    $body = ptrBody($x);
    $real = app(PostingService::class);

    // A competing entry under the transfer id, with no legs: the same payload gives `replayed`, another `idempotency_conflict`.
    app()->instance(PostingService::class, new CashPostingSpy($real, function (PostingRequest $request) use ($real, $x, $winnerAmount): void {
        $real->post(new PostingRequest(
            $request->sourceType, $request->sourceId, $request->sourcePurpose, $request->entryDate, $request->description, null,
            [new PostingLine($x['w']['bank'], $winnerAmount, '0', null, []), new PostingLine($x['w']['cash'], '0', $winnerAmount, null, ['branch_id' => $x['branch']])],
            $request->actorId,
        ));
    }));

    expect(fn () => ptrPost($x['actor'], $body))->toThrow(RuntimeException::class, 'no movements')
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
})->with([
    'the same payload' => ['30.0000'],
    'a different payload' => ['31.0000'],
]);

it('replays for another employee and refuses a caller without finance.cash.transfer before any look-up (AC-55)', function () {
    $x = ptrWorld();
    $body = ptrBody($x);
    ptrPost($x['actor'], $body);
    $other = FinanceSeed::actor('other', FinancePermissions::CASH_TRANSFER);
    $viewer = FinanceSeed::actor('viewer', FinancePermissions::CASH_VIEW, FinancePermissions::CASH_MANAGE, FinancePermissions::CASH_REVERSE, FinancePermissions::JOURNAL_POST_MANUAL);

    expect(ptrPost($other, $body)->replayed)->toBeTrue();

    foreach ([$viewer, FinanceSeed::nobody(), null] as $actor) {
        [$statements, $thrown] = cashStatements(fn () => ptrPost($actor, ['id' => 'x']));

        expect($thrown)->toBeInstanceOf(FinanceRefused::class)
            ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted)
            ->and($thrown instanceof FinanceRefused ? $thrown->context : null)->toBe(['permission' => FinancePermissions::CASH_TRANSFER])
            ->and(cashStatementsOn($statements, 'bank_transactions'))->toBe([])
            ->and(cashStatementsOn($statements, 'financial_accounts'))->toBe([]);
    }
});

it('lets an amount equal to the balance through and refuses one cent more, carrying both figures (AC-56)', function () {
    $x = ptrWorld();
    $state = cashState();

    $refused = FinanceRefusals::expect(FinanceRefusal::InsufficientBalance, fn () => ptrPost($x['actor'], ptrBody($x, ['amount' => '100.0001'])));

    expect($refused->context)->toBe(['balance' => '100.0000', 'amount' => '100.0001'])
        ->and($refused->field)->toBe('amount')
        ->and(cashState())->toBe($state);

    ptrPost($x['actor'], ptrBody($x, ['amount' => '100']));

    expect(ptrBalance($x['till']))->toBe('0.0000')
        ->and(ptrBalance($x['bank']))->toBe('100.0000');
});

it('lets a source with allow_negative go below zero, and never asks the destination about its own flag (AC-56)', function () {
    $x = ptrWorld();
    FinanceSeed::connection()->table('financial_accounts')->where('id', $x['till'])->update(['allow_negative' => true]);

    ptrPost($x['actor'], ptrBody($x, ['amount' => '150']));

    expect(ptrBalance($x['till']))->toBe('-50.0000')
        ->and(ptrBalance($x['bank']))->toBe('150.0000')
        ->and(FinanceSeed::connection()->table('financial_accounts')->where('id', $x['bank'])->value('allow_negative'))->toBe(0);
});

it('funds a petty cash box by transfer, tops it up, and refuses an overdraw (AC-69)', function () {
    $x = ptrWorld();
    $petty = CashSeed::financialAccount(FinanceSeed::account('1012', ['subtype' => 'cash']), ['code' => 'PETTY', 'type' => 'petty_cash']);

    ptrPost($x['actor'], ptrBody($x, ['to_financial_account_id' => $petty, 'amount' => '40']));
    ptrPost($x['actor'], ptrBody($x, ['to_financial_account_id' => $petty, 'amount' => '10']));

    expect(ptrBalance($petty))->toBe('50.0000');

    $refused = FinanceRefusals::expect(FinanceRefusal::InsufficientBalance, fn () => ptrPost($x['actor'], ptrBody($x, ['from_financial_account_id' => $petty, 'to_financial_account_id' => $x['till'], 'amount' => '60'])));

    expect($refused->context)->toBe(['balance' => '50.0000', 'amount' => '60.0000'])
        ->and(ptrBalance($petty))->toBe('50.0000');
});

it('refuses a body with unknown keys, a bad id and a bad amount before any lookup (AC-39 to AC-44)', function () {
    $x = ptrWorld();

    foreach ([
        [['status' => 'x', 'fee' => '1'], FinanceRefusal::UnknownField],
        [['transfer_id' => 'nope'], FinanceRefusal::InvalidTransferId],
        [['amount' => 30], FinanceRefusal::InvalidAmount],
        [['amount' => '0'], FinanceRefusal::AmountNotPositive],
        [['to_financial_account_id' => $x['till']], FinanceRefusal::SameAccount],
        [['transfer_date' => '2026-02-30'], FinanceRefusal::InvalidDate],
    ] as [$over, $reason]) {
        [$statements, $thrown] = cashStatements(fn () => ptrPost($x['actor'], ptrBody($x, $over)));

        expect($thrown)->toBeInstanceOf(FinanceRefused::class)
            ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe($reason)
            ->and(cashStatementsOn($statements, 'bank_transactions'))->toBe([])
            ->and(cashStatementsOn($statements, 'journal_entries'))->toBe([]);
    }
});

it('looks the transfer up and peeks the accounts before the transaction, then locks the ledger accounts, the financial accounts and reads the balance, in that order (plan Ruling 9)', function (bool $reverse) {
    $x = ptrWorld();
    $from = $reverse ? $x['bank'] : $x['till'];
    $to = $reverse ? $x['till'] : $x['bank'];
    CashSeed::entry($x['w']['periods'][1], '2026-01-12', [[$x['w']['bank'], '5.0000', '0.0000'], [$x['w']['equity'], '0.0000', '5.0000']]);

    [$before, $after, $thrown, $bindings] = cashStatementsAroundTransaction(
        fn () => ptrPost($x['actor'], ptrBody($x, ['from_financial_account_id' => $from, 'to_financial_account_id' => $to, 'amount' => '1'])),
    );

    expect($thrown)->toBeNull()
        ->and(cashStatementsOn($before, 'bank_transactions'))->toHaveCount(1)
        ->and(cashStatementsOn($before, 'financial_accounts'))->toHaveCount(1)
        ->and(cashStatementsOn($before, 'journal_lines'))->toBe([])
        ->and(cashStatementsOn($before, 'accounts'))->toBe([]);

    // Each statement inside the transaction, as the table it first reads, with the bound ids.
    $kinds = [];

    foreach ($after as $index => $sql) {
        $kind = match (true) {
            preg_match('/\bfrom\s+"accounts"/i', $sql) === 1 => 'accounts',
            preg_match('/\bfrom\s+"financial_accounts"/i', $sql) === 1 => 'financial_accounts',
            preg_match('/\bfrom\s+"journal_lines"/i', $sql) === 1 => 'journal_lines',
            default => null,
        };

        if ($kind !== null) {
            $kinds[] = ['kind' => $kind, 'id' => $bindings[$index][0] ?? null];
        }
    }

    $head = array_slice($kinds, 0, 5);

    expect(array_column($head, 'kind'))->toBe(['accounts', 'accounts', 'financial_accounts', 'financial_accounts', 'journal_lines'])
        ->and($head[0]['id'] < $head[1]['id'])->toBeTrue('the ledger accounts are locked in ascending id order')
        ->and($head[2]['id'] < $head[3]['id'])->toBeTrue('the financial accounts are locked in ascending id order')
        ->and($after[0])->toMatch('/\bfrom\s+"accounts"/i');
})->with([[false], [true]]);
