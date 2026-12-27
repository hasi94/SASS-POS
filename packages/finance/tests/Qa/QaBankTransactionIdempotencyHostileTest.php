<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\PostTransfer\PostTransfer;
use Flexipos\Finance\Features\PostTransfer\PostTransferHandler;
use Flexipos\Finance\Features\ReverseBankTransaction\ReverseBankTransaction;
use Flexipos\Finance\Features\ReverseBankTransaction\ReverseBankTransactionHandler;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransfer;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransferHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-043 - idempotency, written from the spec (AC-27 to AC-31, AC-34)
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
 * @return array<string, mixed>
 */
function qbiWorld(): array
{
    return qbtWorld() + [
        'reverser' => FinanceSeed::actor('qbi-rev', FinancePermissions::CASH_REVERSE),
        'transferer' => FinanceSeed::actor('qbi-xfer', FinancePermissions::CASH_TRANSFER, FinancePermissions::CASH_REVERSE),
        'otherCounter' => FinanceSeed::account('2600', ['type' => 'liability', 'normal_balance' => 'credit', 'subtype' => 'current_liability']),
        'otherIncome' => FinanceSeed::account('4200', ['type' => 'revenue', 'normal_balance' => 'credit', 'subtype' => 'other_income']),
        'otherExpense' => FinanceSeed::account('6200', ['type' => 'expense', 'normal_balance' => 'debit', 'subtype' => 'other_expense']),
    ];
}

/**
 * @param  array<string, mixed>  $x
 * @param  array<string, mixed>  $body
 * @return array<string, mixed>
 */
function qbiPlainRow(array $x, array $body): array
{
    return (array) FinanceSeed::connection()->table('bank_transactions')->where('id', $body['bank_transaction_id'])->first();
}

// ------------------------------------------------------------------ AC-27, AC-29: replay

it('replays every row to the first answer in every field but replayed, in any spelling of the same payload, after the world changed, and again after a reversal (AC-27, AC-29, AC-34)', function () {
    $x = qbiWorld();
    $connection = FinanceSeed::connection();
    $reverser = $x['reverser'];

    foreach (array_keys(qbtRows()) as $label) {
        $body = qbtRowBody($x, $label, ['amount' => '12.5', 'reference' => 'R-1', 'description' => 'A reason']);
        $first = qbtPost($x['adjuster'], $body);
        $spellings = [
            'same' => [],
            'lower-case id' => ['bank_transaction_id' => strtolower($body['bank_transaction_id'])],
            'amount with zeros' => ['amount' => '12.50'],
            'amount to four places' => ['amount' => '12.5000'],
            'padded reference' => ['reference' => '  R-1 '],
            'padded description' => ['description' => "\u{00A0}A reason "],
            'lower-case counter' => ['counter_account_id' => strtolower($body['counter_account_id'])],
        ];

        // Another employee holding the keys replays the same answer (AC-34).
        $other = $label === 'adjustment in' || $label === 'adjustment out' ? $x['periodAdj'] : $x['periodTx'];
        $state = cashState();

        foreach ($spellings as $name => $change) {
            $again = qbtPost($other, array_merge($body, $change));

            expect($again->toArray())->toBe(array_merge($first->toArray(), ['replayed' => true]), "{$label} / {$name}");
        }

        expect(cashState())->toBe($state);
    }

    // The world changes: the period closes, the account and the counter account go, the balance falls. The replay is still the first answer.
    $body = qbtBody($x, ['amount' => '5', 'reference' => 'R-2']);
    $first = qbtPost($x['transact'], $body);
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][3])->update(['status' => 'closed']);
    $connection->table('financial_accounts')->where('id', $x['bank'])->update(['is_active' => false]);
    $connection->table('accounts')->where('id', $x['capital'])->update(['is_active' => false]);
    $connection->table('accounts')->where('id', $x['w']['bank'])->update(['is_active' => false]);
    $state = cashState();

    expect(qbtPost($x['transact'], $body)->toArray())->toBe(array_merge($first->toArray(), ['replayed' => true]))
        ->and(cashState())->toBe($state);

    // And after it was reversed (reopen the world first): the stored movement answers, cancelled, replayed.
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][3])->update(['status' => 'open']);
    $connection->table('financial_accounts')->where('id', $x['bank'])->update(['is_active' => true]);
    $connection->table('accounts')->where('id', $x['capital'])->update(['is_active' => true]);
    $connection->table('accounts')->where('id', $x['w']['bank'])->update(['is_active' => true]);
    $reversed = app(ReverseBankTransactionHandler::class)->handle(new ReverseBankTransaction(['bank_transaction_id' => $body['bank_transaction_id'], 'reversal_date' => '2026-03-20', 'reason' => 'x'], $reverser));
    $replayed = qbtPost($x['transact'], $body);

    expect($replayed->status)->toBe('cancelled')
        ->and($replayed->replayed)->toBeTrue()
        ->and($replayed->toArray())->toBe(array_merge($reversed->toArray(), ['replayed' => true]));
});

it('writes nothing and begins no transaction on a replay, and asks for the keys before it looks the id up (AC-27, AC-34)', function () {
    $x = qbiWorld();
    $adjustment = qbtRowBody($x, 'adjustment in');
    $deposit = qbtBody($x);
    qbtPost($x['adjuster'], $adjustment);
    qbtPost($x['transact'], $deposit);
    $began = 0;
    FinanceSeed::connection()->getEventDispatcher()?->listen(TransactionBeginning::class, static function () use (&$began): void {
        $began++;
    });
    $state = cashState();

    [$statements] = cashStatements(function () use ($x, $adjustment, $deposit): void {
        qbtPost($x['adjuster'], $adjustment);
        qbtPost($x['transact'], $deposit);
    });

    expect($began)->toBe(0)
        ->and(array_values(array_filter($statements, static fn (string $sql): bool => preg_match('/^\s*(insert|update|delete)\b/i', $sql) === 1)))->toBe([])
        ->and(cashState())->toBe($state);

    // A caller without the adjust key (or without the transact key) is refused, not answered with the stored row.
    $viewOnly = FinanceSeed::actor('qbi-view', FinancePermissions::CASH_VIEW);

    expect(qbtTry(fn () => qbtPost($x['transact'], $adjustment))[0])->toBe('not_permitted@-')
        ->and(qbtTry(fn () => qbtPost($viewOnly, $deposit))[0])->toBe('not_permitted@-')
        ->and(qbtTry(fn () => qbtPost($viewOnly, $adjustment))[0])->toBe('not_permitted@-');
});

// ------------------------------------------------------------------ AC-28: any single difference is a conflict

it('refuses the same id with any one field different, for every row, and leaves the stored row byte for byte (AC-28)', function () {
    $x = qbiWorld();
    $actual = [];
    $expected = [];

    foreach (qbtRows() as $label => [$type, $direction, $account, $set]) {
        $body = qbtRowBody($x, $label, ['amount' => '12.5', 'reference' => 'R-1', 'description' => 'A reason']);
        qbtPost($x['adjuster'], $body);
        $stored = qbiPlainRow($x, $body);
        $state = cashState();

        $otherAccount = $account === 'bank' ? 'bank2' : 'petty';
        $otherCounter = match ($set) {
            'owner' => $x['otherCounter'],
            'income' => $x['otherIncome'],
            default => $x['otherExpense'],
        };
        $otherType = match ($type) {
            'deposit' => 'interest',
            'withdrawal' => 'bank_charge',
            'cash_in' => 'adjustment',
            'cash_out' => 'adjustment',
            'interest' => 'deposit',
            'bank_charge' => 'withdrawal',
            default => 'adjustment',
        };

        $changes = [
            'account' => ['financial_account_id' => $x[$otherAccount]],
            'amount up' => ['amount' => '12.5001'],
            'amount down' => ['amount' => '12.4999'],
            'date' => ['transaction_date' => '2026-03-16'],
            'counter account' => ['counter_account_id' => $otherCounter],
            'reference changed' => ['reference' => 'R-2'],
            'reference case' => ['reference' => 'r-1'],
            'reference removed' => ['reference' => null],
            'description changed' => ['description' => 'Another reason'],
            'description case' => ['description' => 'a reason'],
        ];

        if ($type !== 'adjustment') {
            $changes['type'] = ['type' => $otherType] + ($otherType === 'adjustment' ? ['direction' => $direction ?? ($type === 'cash_in' ? 'in' : 'out')] : []);
        } else {
            $changes['direction'] = ['direction' => $direction === 'in' ? 'out' : 'in'];
            $changes['type'] = ['type' => $account === 'bank' ? 'deposit' : 'cash_in', 'direction' => null];
        }

        foreach ($changes as $name => $change) {
            $payload = array_merge($body, $change);

            if (array_key_exists('direction', $payload) && $payload['direction'] === null) {
                unset($payload['direction']);
            }

            [$actual["{$label} / {$name}"], $thrown] = qbtTry(fn () => qbtPost($x['adjuster'], $payload));
            $expected["{$label} / {$name}"] = 'idempotency_conflict@bank_transaction_id';

            if ($thrown instanceof FinanceRefused) {
                Assert::assertSame(['bank_transaction_id' => $body['bank_transaction_id']], $thrown->context, "{$label} / {$name}");
            }
        }

        Assert::assertSame($stored, qbiPlainRow($x, $body), "{$label}: the stored row changed");
        Assert::assertSame($state, cashState(), "{$label}: a conflict wrote something");
    }

    expect($actual)->toBe($expected);
});

it('treats a blank reference or description as no reference or description, so it replays a row that has none and conflicts with one that has one (AC-11, AC-27, AC-28)', function () {
    $x = qbiWorld();
    $plain = qbtBody($x);
    $full = qbtBody($x, ['reference' => 'R', 'description' => 'D']);
    qbtPost($x['transact'], $plain);
    qbtPost($x['transact'], $full);

    foreach (['', '   ', "\u{00A0}"] as $blank) {
        expect(qbtPost($x['transact'], array_merge($plain, ['reference' => $blank, 'description' => $blank]))->replayed)->toBeTrue()
            ->and(qbtTry(fn () => qbtPost($x['transact'], array_merge($full, ['reference' => $blank])))[0])->toBe('idempotency_conflict@bank_transaction_id')
            ->and(qbtTry(fn () => qbtPost($x['transact'], array_merge($full, ['description' => $blank])))[0])->toBe('idempotency_conflict@bank_transaction_id');
    }
});

it('makes two distinct transactions and two entries of equal content under different ids (AC-30)', function () {
    $x = qbiWorld();
    $a = qbtPost($x['transact'], qbtBody($x, ['reference' => 'R', 'description' => 'D']));
    $b = qbtPost($x['transact'], qbtBody($x, ['reference' => 'R', 'description' => 'D']));

    expect($a->bankTransactionId)->not->toBe($b->bankTransactionId)
        ->and($a->journalEntryId)->not->toBe($b->journalEntryId)
        ->and($b->replayed)->toBeFalse()
        ->and(FinanceSeed::connection()->table('bank_transactions')->count())->toBe(2);
});

// ------------------------------------------------------------------ AC-31: id spaces

it('answers an id equal to a transfer leg\'s row id, pending or cancelled, either leg, as idempotency_conflict, and lets a transfer id and a transaction id be equal in either order (AC-31)', function () {
    $x = qbiWorld();
    $connection = FinanceSeed::connection();
    $transfer = ['transfer_id' => strtoupper((string) Str::ulid()), 'from_financial_account_id' => $x['bank'], 'to_financial_account_id' => $x['bank2'], 'amount' => '3', 'transfer_date' => '2026-03-15'];
    app(PostTransferHandler::class)->handle(new PostTransfer($transfer, $x['transferer']));
    $legs = $connection->table('bank_transactions')->where('transfer_id', $transfer['transfer_id'])->pluck('id')->map(static fn ($id): string => (string) $id)->all();
    $state = cashState();

    foreach (['pending', 'cancelled'] as $stage) {
        foreach ($legs as $leg) {
            foreach ([$leg, strtolower($leg)] as $spelling) {
                [$outcome, $thrown] = qbtTry(fn () => qbtPost($x['transact'], qbtBody($x, ['bank_transaction_id' => $spelling])));

                expect($outcome)->toBe('idempotency_conflict@bank_transaction_id', "{$stage} {$leg}");
                Assert::assertNotInstanceOf(QueryException::class, $thrown);
            }
        }

        expect(cashState())->toBe($state);

        if ($stage === 'pending') {
            app(ReverseTransferHandler::class)->handle(new ReverseTransfer(['transfer_id' => $transfer['transfer_id'], 'reversal_date' => '2026-03-20', 'reason' => 'x'], $x['transferer']));
            $state = cashState();
        }
    }

    // A bank transaction whose id equals the transfer's own id posts, and so does the reverse order.
    $viaTransfer = qbtPost($x['transact'], qbtBody($x, ['bank_transaction_id' => $transfer['transfer_id']]));

    expect($viaTransfer->replayed)->toBeFalse()->and($viaTransfer->bankTransactionId)->toBe($transfer['transfer_id']);

    $first = qbtBody($x);
    qbtPost($x['transact'], $first);
    app(PostTransferHandler::class)->handle(new PostTransfer(['transfer_id' => $first['bank_transaction_id']] + $transfer, $x['transferer']));

    expect($connection->table('bank_transactions')->where('transfer_id', $first['bank_transaction_id'])->count())->toBe(2)
        ->and($connection->table('bank_transactions')->where('id', $first['bank_transaction_id'])->count())->toBe(1);

    // Both reverse through their own operation, each leaving the other alone.
    app(ReverseBankTransactionHandler::class)->handle(new ReverseBankTransaction(['bank_transaction_id' => $first['bank_transaction_id'], 'reversal_date' => '2026-03-20', 'reason' => 'x'], $x['reverser']));

    expect($connection->table('bank_transactions')->where('transfer_id', $first['bank_transaction_id'])->pluck('status')->all())->toBe(['pending', 'pending'])
        ->and($connection->table('bank_transactions')->where('id', $first['bank_transaction_id'])->value('status'))->toBe('cancelled');

    app(ReverseTransferHandler::class)->handle(new ReverseTransfer(['transfer_id' => $first['bank_transaction_id'], 'reversal_date' => '2026-03-20', 'reason' => 'x'], $x['transferer']));

    expect($connection->table('bank_transactions')->where('transfer_id', $first['bank_transaction_id'])->pluck('status')->all())->toBe(['cancelled', 'cancelled']);
});
