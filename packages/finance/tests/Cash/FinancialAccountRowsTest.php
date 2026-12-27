<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Cash;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Cash\FinancialAccountRows;
use Flexipos\Finance\Cash\FinancialAccountWriter;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Every read and write of `financial_accounts` (T-042 plan step C2;
| Rulings 9, 10 and 13; AC-24, AC-29, AC-31)
|--------------------------------------------------------------------------
|
| A method's name states its lock mode, so the locked-read rule is checkable
| by a scan (F1). What is proved here is what each method reads, in what
| order, and the lock clause it compiles to: the stand-in compiles every lock
| to nothing, so the clause is read from MySQL's grammar under `pretend`.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/cash-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    financeEnterTenant();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function farRows(): FinancialAccountRows
{
    return app(FinancialAccountRows::class);
}

function farWriter(): FinancialAccountWriter
{
    return app(FinancialAccountWriter::class);
}

/**
 * One column of a row as a string, or null for no row or a null column.
 */
function farField(?object $row, string $field): ?string
{
    return $row === null || ! isset($row->{$field}) ? null : (string) $row->{$field};
}

/**
 * Three financial accounts on three ledger accounts: a live till, a bank
 * account on another branch and an inactive petty cash box, plus a soft-deleted one.
 *
 * @return array{ledger: list<string>, branch: string, till: string, bank: string, petty: string, gone: string}
 */
function farWorld(): array
{
    $ledger = [
        FinanceSeed::account('1010', ['subtype' => 'cash']),
        FinanceSeed::account('1020', ['subtype' => 'bank']),
        FinanceSeed::account('1011', ['subtype' => 'cash']),
        FinanceSeed::account('1012', ['subtype' => 'cash']),
    ];
    $branch = AccessSeed::branch();

    return [
        'ledger' => $ledger,
        'branch' => $branch,
        'till' => CashSeed::financialAccount($ledger[0], ['code' => 'A-TILL', 'name' => 'Front till']),
        'bank' => CashSeed::financialAccount($ledger[1], ['code' => 'B-BANK', 'name' => 'Main bank', 'type' => 'bank', 'branch_id' => $branch]),
        'petty' => CashSeed::financialAccount($ledger[2], ['code' => 'C-PETTY', 'name' => 'Petty 100%', 'type' => 'petty_cash', 'is_active' => false]),
        'gone' => CashSeed::financialAccount($ledger[3], ['code' => 'D-GONE', 'name' => 'Old till', 'deleted_at' => FinanceSeed::NOW]),
    ];
}

it('reads a row of any liveness by id, and null for an unknown id', function () {
    $w = farWorld();

    $unknown = farRows()->byIdUnlocked(strtoupper((string) Str::ulid()));

    expect(farField(farRows()->byIdUnlocked($w['till']), 'code'))->toBe('A-TILL');
    expect(farField(farRows()->byIdUnlocked($w['petty']), 'code'))->toBe('C-PETTY');
    expect(farField(farRows()->byIdUnlocked($w['gone']), 'deleted_at'))->toBe(FinanceSeed::NOW);
    expect($unknown)->toBeNull();
});

it('maps financial account ids to their ledger account ids in one statement, and leaves an unknown id out', function () {
    $w = farWorld();
    $unknown = strtoupper((string) Str::ulid());

    [$statements] = cashStatements(fn () => farRows()->ledgerAccountsUnlocked([$w['bank'], $w['till'], $unknown]));

    expect($statements)->toHaveCount(1)
        ->and(farRows()->ledgerAccountsUnlocked([$w['bank'], $w['till'], $unknown]))->toBe([
            $w['bank'] => $w['ledger'][1],
            $w['till'] => $w['ledger'][0],
        ])
        ->and(farRows()->ledgerAccountsUnlocked([]))->toBe([]);
});

it('finds a holder of a code live or soft-deleted, and a live holder of a ledger account only', function () {
    $w = farWorld();

    $absent = farRows()->byCodeSharedLock('NOPE');
    // A soft-deleted holder does not hold the ledger account (AC-10).
    $deletedHolder = farRows()->liveHolderOfLedgerSharedLock($w['ledger'][3]);
    // An account is not its own competitor when it asks.
    $self = farRows()->liveHolderOfLedgerSharedLock($w['ledger'][0], $w['till']);

    expect(farField(farRows()->byCodeSharedLock('D-GONE'), 'id'))->toBe($w['gone']);
    expect(farField(farRows()->byCodeSharedLock('A-TILL'), 'id'))->toBe($w['till']);
    expect(farField(farRows()->liveHolderOfLedgerSharedLock($w['ledger'][0]), 'id'))->toBe($w['till']);
    expect($absent)->toBeNull();
    expect($deletedHolder)->toBeNull();
    expect($self)->toBeNull();
});

it('compiles each locking read to the lock clause its name states, and a plain read to none', function () {
    $w = farWorld();

    $locked = [
        'anyForUpdate' => [cashCompiled(fn () => farRows()->anyForUpdate($w['till'])), ' for update'],
        'anySharedLock' => [cashCompiled(fn () => farRows()->anySharedLock($w['till'])), ' lock in share mode'],
        'byCodeSharedLock' => [cashCompiled(fn () => farRows()->byCodeSharedLock('A-TILL')), ' lock in share mode'],
        'liveHolderOfLedgerSharedLock' => [cashCompiled(fn () => farRows()->liveHolderOfLedgerSharedLock($w['ledger'][0])), ' lock in share mode'],
    ];

    foreach ($locked as $name => [$statements, $clause]) {
        expect($statements)->toHaveCount(1, $name)
            ->and($statements[0])->toEndWith($clause)
            ->and($statements[0])->toContain('`financial_accounts`');
    }

    foreach ([
        cashCompiled(fn () => farRows()->byIdUnlocked($w['till'])),
        cashCompiled(fn () => farRows()->ledgerAccountsUnlocked([$w['till']])),
        cashCompiled(fn () => farRows()->pageUnlocked([], 10, null, null)),
    ] as $plain) {
        expect($plain)->toHaveCount(1)
            ->and($plain[0])->not->toContain('for update')
            ->and($plain[0])->not->toContain('lock in share mode');
    }
});

it('locks a row of any liveness, so a lock holder reads a soft-deleted row too', function () {
    $w = farWorld();

    $unknown = farRows()->anyForUpdate(strtoupper((string) Str::ulid()));

    expect(farField(farRows()->anyForUpdate($w['gone']), 'id'))->toBe($w['gone']);
    expect(farField(farRows()->anySharedLock($w['gone']), 'id'))->toBe($w['gone']);
    expect($unknown)->toBeNull();
});

it('pages by code then id, keyset, and leaves a soft-deleted account out of every page', function () {
    $w = farWorld();

    $first = farRows()->pageUnlocked([], 2, null, null);

    expect(array_map(fn (object $r): string => (string) $r->code, $first))->toBe(['A-TILL', 'B-BANK']);

    $second = farRows()->pageUnlocked([], 2, 'B-BANK', $w['bank']);

    // C-PETTY is the last live one; D-GONE is deleted and never appears.
    expect(array_map(fn (object $r): string => (string) $r->code, $second))->toBe(['C-PETTY'])
        ->and(farRows()->pageUnlocked([], 2, 'C-PETTY', $w['petty']))->toBe([]);
});

it('breaks a code tie on id', function () {
    $ledger = [FinanceSeed::account('1010', ['subtype' => 'cash']), FinanceSeed::account('1011', ['subtype' => 'cash'])];
    // The code is unique, so a tie is only possible across the cursor: the id decides within an equal code.
    $a = CashSeed::financialAccount($ledger[0], ['code' => 'SAME']);

    expect(farRows()->pageUnlocked([], 10, 'SAME', $a))->toBe([])
        ->and(array_map(fn (object $r): string => (string) $r->id, farRows()->pageUnlocked([], 10, 'SAME', '00000000000000000000000000')))->toBe([$a]);
});

it('filters a page by type, branch, active flag and a code-or-name search, each exactly', function () {
    $w = farWorld();

    $codes = static fn (array $filters): array => array_map(fn (object $r): string => (string) $r->code, farRows()->pageUnlocked($filters, 50, null, null));

    expect($codes(['type' => 'bank']))->toBe(['B-BANK'])
        ->and($codes(['type' => 'petty_cash']))->toBe(['C-PETTY'])
        ->and($codes(['branch_id' => $w['branch']]))->toBe(['B-BANK'])
        ->and($codes(['is_active' => false]))->toBe(['C-PETTY'])
        ->and($codes(['is_active' => true]))->toBe(['A-TILL', 'B-BANK'])
        ->and($codes(['q' => 'bank']))->toBe(['B-BANK'])
        ->and($codes(['q' => 'front']))->toBe(['A-TILL'])
        ->and($codes(['q' => 'c-pe']))->toBe(['C-PETTY'])
        ->and($codes(['type' => 'bank', 'is_active' => false]))->toBe([]);
});

it('treats % and _ in a search term as themselves, not as wildcards', function () {
    farWorld();

    $codes = static fn (string $q): array => array_map(fn (object $r): string => (string) $r->code, farRows()->pageUnlocked(['q' => $q], 50, null, null));

    // "Petty 100%" is the only name holding a percent sign; a bare percent must not match everything.
    expect($codes('%'))->toBe(['C-PETTY'])
        ->and($codes('100%'))->toBe(['C-PETTY'])
        ->and($codes('_'))->toBe([])
        ->and($codes('A_TILL'))->toBe([]);
});

// ------------------------------------------------------------- the writer

it('inserts a row and refuses a second live holder of a ledger account or a repeated code as a unique violation', function () {
    $ledger = FinanceSeed::account('1010', ['subtype' => 'cash']);
    $other = FinanceSeed::account('1011', ['subtype' => 'cash']);
    $id = strtoupper((string) Str::ulid());
    $row = [
        'id' => $id, 'code' => 'TILL-1', 'name' => 'Till', 'type' => 'cash_drawer', 'account_id' => $ledger,
        'branch_id' => null, 'bank_name' => null, 'branch_name' => null, 'account_no' => null, 'iban' => null,
        'swift' => null, 'is_active' => true, 'allow_negative' => false, 'notes' => null, 'created_by' => null,
        'created_at' => FinanceSeed::NOW, 'updated_at' => FinanceSeed::NOW,
    ];

    farWriter()->insert($row);

    expect(CashSeed::financialAccountRow($id)['code'] ?? null)->toBe('TILL-1');

    expect(fn () => farWriter()->insert(array_merge($row, ['id' => strtoupper((string) Str::ulid()), 'code' => 'TILL-1', 'account_id' => $other])))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => farWriter()->insert(array_merge($row, ['id' => strtoupper((string) Str::ulid()), 'code' => 'TILL-2'])))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('updates only the columns its allow-list names, and stamps updated_at', function () {
    $w = farWorld();

    farWriter()->update($w['till'], ['name' => 'Renamed', 'notes' => 'n', 'allow_negative' => true, 'iban' => 'LK1', 'is_active' => false], '2026-12-01 10:00:00.000');

    $row = CashSeed::financialAccountRow($w['till']);

    expect($row['name'] ?? null)->toBe('Renamed')
        ->and($row['notes'] ?? null)->toBe('n')
        ->and((int) ($row['allow_negative'] ?? 0))->toBe(1)
        ->and($row['iban'] ?? null)->toBe('LK1')
        ->and((int) ($row['is_active'] ?? 1))->toBe(0)
        ->and($row['updated_at'] ?? null)->toBe('2026-12-01 10:00:00.000')
        // Nothing else moved.
        ->and($row['code'] ?? null)->toBe('A-TILL')
        ->and($row['account_id'] ?? null)->toBe($w['ledger'][0])
        ->and($row['created_at'] ?? null)->toBe(FinanceSeed::NOW);
});

it('throws LogicException, and writes nothing, for any key outside the allow-list', function (string $key) {
    $w = farWorld();
    $before = CashSeed::financialAccountRow($w['till']);

    expect(fn () => farWriter()->update($w['till'], ['name' => 'Renamed', $key => 'x'], '2026-12-01 10:00:00.000'))
        ->toThrow(LogicException::class)
        ->and(CashSeed::financialAccountRow($w['till']))->toBe($before);
})->with([
    'code' => ['code'],
    'type' => ['type'],
    'account_id' => ['account_id'],
    'branch_id' => ['branch_id'],
    'live_account_key' => ['live_account_key'],
    'id' => ['id'],
    'created_by' => ['created_by'],
    'created_at' => ['created_at'],
    'updated_at' => ['updated_at'],
    'deleted_at' => ['deleted_at'],
]);

it('soft-deletes by setting deleted_at and updated_at only, and frees the ledger account', function () {
    $w = farWorld();

    farWriter()->softDelete($w['till'], '2026-12-02 11:00:00.000');

    $row = CashSeed::financialAccountRow($w['till']);

    expect($row['deleted_at'] ?? null)->toBe('2026-12-02 11:00:00.000')
        ->and($row['updated_at'] ?? null)->toBe('2026-12-02 11:00:00.000')
        ->and(FinanceSeed::connection()->table('financial_accounts')->where('id', $w['till'])->value('live_account_key'))->toBeNull()
        ->and($row['name'] ?? null)->toBe('Front till')
        ->and($row['code'] ?? null)->toBe('A-TILL');

    // The code stays reserved and the ledger account is free for a successor.
    CashSeed::financialAccount($w['ledger'][0], ['code' => 'NEXT']);

    $fresh = FinanceSeed::account('1099', ['subtype' => 'cash']);

    expect(fn () => CashSeed::financialAccount($fresh, ['code' => 'A-TILL']))->toThrow(QueryException::class);
});
