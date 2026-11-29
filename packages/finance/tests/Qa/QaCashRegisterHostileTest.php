<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Finance\AccountRefusal;
use Flexipos\Contracts\Finance\AccountRefused;
use Flexipos\Contracts\Finance\FinancialAccounts;
use Flexipos\Contracts\Finance\PeriodRefusal;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Finance\Cash\FinancialAccountView;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\CreateFinancialAccount\CreateFinancialAccount;
use Flexipos\Finance\Features\CreateFinancialAccount\CreateFinancialAccountHandler;
use Flexipos\Finance\Features\DeactivateFinancialAccount\DeactivateFinancialAccount;
use Flexipos\Finance\Features\DeactivateFinancialAccount\DeactivateFinancialAccountHandler;
use Flexipos\Finance\Features\DeleteFinancialAccount\DeleteFinancialAccount;
use Flexipos\Finance\Features\DeleteFinancialAccount\DeleteFinancialAccountHandler;
use Flexipos\Finance\Features\GetFinancialAccount\GetFinancialAccount;
use Flexipos\Finance\Features\GetFinancialAccount\GetFinancialAccountHandler;
use Flexipos\Finance\Features\ListFinancialAccounts\ListFinancialAccounts;
use Flexipos\Finance\Features\ListFinancialAccounts\ListFinancialAccountsHandler;
use Flexipos\Finance\Features\PostTransfer\PostTransfer;
use Flexipos\Finance\Features\PostTransfer\PostTransferHandler;
use Flexipos\Finance\Features\ReactivateFinancialAccount\ReactivateFinancialAccount;
use Flexipos\Finance\Features\ReactivateFinancialAccount\ReactivateFinancialAccountHandler;
use Flexipos\Finance\Features\ReverseJournalEntry\ReverseJournalEntry;
use Flexipos\Finance\Features\ReverseJournalEntry\ReverseJournalEntryHandler;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransfer;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransferHandler;
use Flexipos\Finance\Features\UpdateFinancialAccount\UpdateFinancialAccount;
use Flexipos\Finance\Features\UpdateFinancialAccount\UpdateFinancialAccountHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Tests\TestCase;
use Throwable;

/*
|--------------------------------------------------------------------------
| QA T-042 - hostile register: ledger-account rules, opening balance,
| lifecycle, bank-detail secrecy and masking, the journal-reversal guard
|--------------------------------------------------------------------------
|
| Black-box probes over the seven register slices written by QA, independent
| of the developers' tests. Every refusal asserts that nothing was written.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/cash-fixture.php';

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
 * @return array{w: array<string, mixed>, manager: string, poster: string, viewer: string, mover: string, reverser: string, journalReverser: string}
 */
function qcrWorld(): array
{
    $w = cashWorld();

    return [
        'w' => $w,
        'manager' => FinanceSeed::actor('qcr-mgr', FinancePermissions::CASH_MANAGE, FinancePermissions::CASH_VIEW),
        'poster' => FinanceSeed::actor('qcr-post', FinancePermissions::CASH_MANAGE, FinancePermissions::JOURNAL_POST_MANUAL, FinancePermissions::CASH_VIEW),
        'viewer' => FinanceSeed::actor('qcr-view', FinancePermissions::CASH_VIEW),
        'mover' => FinanceSeed::actor('qcr-move', FinancePermissions::CASH_TRANSFER),
        'reverser' => FinanceSeed::actor('qcr-rev', FinancePermissions::CASH_REVERSE),
        'journalReverser' => FinanceSeed::actor('qcr-jrev', FinancePermissions::JOURNAL_REVERSE),
    ];
}

/**
 * @param  array<string, mixed>  $x
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function qcrBody(array $x, array $over = []): array
{
    $body = array_merge([
        'code' => 'TILL-'.strtoupper(substr((string) Str::ulid(), -6)),
        'name' => 'A till',
        'type' => 'cash_drawer',
        'account_id' => $x['w']['cash'],
    ], $over);

    return array_filter($body, static fn (mixed $value): bool => $value !== '__absent__');
}

/**
 * @param  array<array-key, mixed>  $body
 */
function qcrCreate(?string $actor, array $body): FinancialAccountView
{
    return app(CreateFinancialAccountHandler::class)->handle(new CreateFinancialAccount($body, $actor));
}

function qcrBalance(string $id): string
{
    return app(FinancialAccounts::class)->balance($id);
}

// ------------------------------------------------------------------ AC-9, AC-19, AC-10

it('refuses a ledger account of the wrong type, subtype, kind or state, with the right code and field, and writes nothing (AC-9, AC-19)', function () {
    $x = qcrWorld();
    $w = $x['w'];
    $state = cashState();

    $inventory = FinanceSeed::account('1100', ['subtype' => 'inventory']);
    $noSubtype = FinanceSeed::account('1101');
    $receivable = FinanceSeed::account('1102', ['subtype' => 'receivable']);
    $liabilityCash = FinanceSeed::account('2100', ['type' => 'liability', 'normal_balance' => 'credit', 'subtype' => 'cash']);
    $header = FinanceSeed::header('1103', ['subtype' => 'cash']);
    $inactive = FinanceSeed::account('1104', ['subtype' => 'cash', 'is_active' => false]);
    $deleted = FinanceSeed::account('1105', ['subtype' => 'cash', 'deleted_at' => FinanceSeed::NOW]);
    $unknown = strtoupper((string) Str::ulid());

    foreach ([
        'cash drawer on a bank account' => ['cash_drawer', $w['bank'], FinanceRefusal::LedgerAccountMismatch],
        'petty cash on a bank account' => ['petty_cash', $w['bank'], FinanceRefusal::LedgerAccountMismatch],
        'bank on a cash account' => ['bank', $w['cash'], FinanceRefusal::LedgerAccountMismatch],
        'cash drawer on revenue' => ['cash_drawer', $w['sales'], FinanceRefusal::LedgerAccountMismatch],
        'bank on equity' => ['bank', $w['equity'], FinanceRefusal::LedgerAccountMismatch],
        'cash drawer on inventory' => ['cash_drawer', $inventory, FinanceRefusal::LedgerAccountMismatch],
        'bank on an asset with no subtype' => ['bank', $noSubtype, FinanceRefusal::LedgerAccountMismatch],
        'petty cash on a receivable' => ['petty_cash', $receivable, FinanceRefusal::LedgerAccountMismatch],
        'cash drawer on a liability with the cash subtype' => ['cash_drawer', $liabilityCash, FinanceRefusal::LedgerAccountMismatch],
    ] as $label => [$type, $account, $reason]) {
        $refused = cashRefusal(fn () => qcrCreate($x['manager'], qcrBody($x, ['type' => $type, 'account_id' => $account])));

        Assert::assertInstanceOf(FinanceRefused::class, $refused, $label);
        Assert::assertSame($reason, $refused->reason, $label);
        Assert::assertSame('account_id', $refused->field, $label);
        Assert::assertSame($state, cashState(), $label);
    }

    foreach ([
        'a header' => [$header, AccountRefusal::AccountNotPostable],
        'an inactive account' => [$inactive, AccountRefusal::AccountInactive],
        'a deleted account' => [$deleted, AccountRefusal::AccountNotLive],
        'an unknown account' => [$unknown, AccountRefusal::AccountNotFound],
        'an unknown account in lower case' => [strtolower($unknown), AccountRefusal::AccountNotFound],
    ] as $label => [$account, $reason]) {
        $refused = cashRefusal(fn () => qcrCreate($x['manager'], qcrBody($x, ['account_id' => $account])));

        Assert::assertInstanceOf(AccountRefused::class, $refused, $label);
        Assert::assertSame($reason, $refused->reason, $label);
        Assert::assertSame('account_id', $refused->field, $label);
        Assert::assertSame($state, cashState(), $label);
    }

    foreach (['', 'abc', 123, null, ['x'], substr($w['cash'], 1), $w['cash'].'0'] as $index => $bad) {
        $refused = cashRefusal(fn () => qcrCreate($x['manager'], qcrBody($x, ['account_id' => $bad])));

        Assert::assertInstanceOf(FinanceRefused::class, $refused, "bad id {$index}");
        Assert::assertSame(FinanceRefusal::Validation, $refused->reason, "bad id {$index}");
        Assert::assertSame($state, cashState(), "bad id {$index}");
    }

    // The control: the same body with a right account is created.
    Assert::assertSame('cash_drawer', qcrCreate($x['manager'], qcrBody($x))->type->value);
});

it('keeps one live financial account per ledger account, lets a deleted holder be replaced, and keeps its code reserved in any letter case (AC-6, AC-10, AC-29)', function () {
    $x = qcrWorld();
    $first = qcrCreate($x['manager'], qcrBody($x, ['code' => 'till-1']));

    Assert::assertSame('TILL-1', $first->code);

    $dup = cashRefusal(fn () => qcrCreate($x['manager'], qcrBody($x, ['code' => 'OTHER'])));

    Assert::assertSame(FinanceRefusal::LedgerAccountInUse, $dup->reason);
    Assert::assertSame(['holder' => $first->id], $dup->context);

    foreach (['TILL-1', 'till-1', 'Till-1'] as $code) {
        $other = FinanceSeed::account('1200'.strlen($code).bin2hex($code), ['subtype' => 'cash']);
        $clash = cashRefusal(fn () => qcrCreate($x['manager'], qcrBody($x, ['code' => $code, 'account_id' => $other])));

        Assert::assertSame(FinanceRefusal::CodeInUse, $clash->reason, $code);
        Assert::assertSame(['holder' => $first->id], $clash->context, $code);
    }

    app(DeleteFinancialAccountHandler::class)->handle(new DeleteFinancialAccount($first->id, $x['manager']));

    // The ledger account is free again; the code is not.
    $stillReserved = cashRefusal(fn () => qcrCreate($x['manager'], qcrBody($x, ['code' => 'Till-1'])));

    Assert::assertSame(FinanceRefusal::CodeInUse, $stillReserved->reason);
    Assert::assertSame(['holder' => $first->id], $stillReserved->context);

    $second = qcrCreate($x['manager'], qcrBody($x, ['code' => 'TILL-2']));

    $third = cashRefusal(fn () => qcrCreate($x['manager'], qcrBody($x, ['code' => 'TILL-3'])));

    Assert::assertSame(FinanceRefusal::LedgerAccountInUse, $third->reason);
    Assert::assertSame(['holder' => $second->id], $third->context);
});

// ------------------------------------------------------------------ AC-16 to AC-22: the opening balance

it('refuses every hostile opening amount as invalid_amount, and a zero opening with a date or offset beside it as validation, writing nothing (AC-17, AC-20)', function () {
    $x = qcrWorld();
    $equity = $x['w']['equity'];
    $state = cashState();

    foreach ([
        'float' => 100.5,
        'int' => 100,
        'bool' => true,
        'array' => ['100'],
        'null' => null,
        'empty' => '',
        'space' => ' 100',
        'trailing space' => '100 ',
        'trailing newline' => "100\n",
        'negative' => '-1',
        'negative zero' => '-0',
        'plus' => '+1',
        'exponent' => '1e3',
        'comma' => '1,000',
        'five decimals' => '1.00001',
        '15 digits' => '100000000000000',
        'leading zero' => '01',
        'no integer part' => '.5',
        'arabic-indic' => "\u{0661}\u{0660}\u{0660}",
    ] as $label => $amount) {
        $refused = cashRefusal(fn () => qcrCreate($x['poster'], qcrBody($x, ['opening_balance' => $amount, 'opening_date' => '2026-01-01', 'opening_offset_account_id' => $equity])));

        Assert::assertInstanceOf(FinanceRefused::class, $refused, $label);
        Assert::assertSame(FinanceRefusal::InvalidAmount, $refused->reason, $label);
        Assert::assertSame('opening_balance', $refused->field, $label);
        Assert::assertSame($state, cashState(), $label);
    }

    foreach (['0', '0.0', '0.0000'] as $zero) {
        foreach (['opening_date' => '2026-01-01', 'opening_offset_account_id' => $equity] as $field => $value) {
            $refused = cashRefusal(fn () => qcrCreate($x['poster'], qcrBody($x, ['opening_balance' => $zero, $field => $value])));

            Assert::assertInstanceOf(FinanceRefused::class, $refused, "{$zero} {$field}");
            Assert::assertSame(FinanceRefusal::Validation, $refused->reason, "{$zero} {$field}");
            Assert::assertSame($field, $refused->field, "{$zero} {$field}");
            Assert::assertSame($state, cashState(), "{$zero} {$field}");
        }
    }

    // A zero opening alone creates the account with no entry and no second audit row.
    $view = qcrCreate($x['poster'], qcrBody($x, ['opening_balance' => '0.0000']));

    Assert::assertSame('0.0000', $view->balance);
    Assert::assertSame(0, FinanceSeed::connection()->table('journal_entries')->count());
    Assert::assertSame(1, FinanceSeed::connection()->table('audit_logs')->count());
});

it('posts the opening entry as the audit and the ledger say, needs the manual-post key, and rolls the account back with a refused entry (AC-16, AC-18, AC-19, AC-21, AC-22)', function () {
    $x = qcrWorld();
    $w = $x['w'];
    $connection = FinanceSeed::connection();
    $connection->table('fiscal_periods')->where('id', $w['periods'][2])->update(['status' => 'closed']);

    $opening = ['opening_balance' => '250.5', 'opening_date' => '2026-01-15', 'opening_offset_account_id' => $w['equity']];
    $state = cashState();

    // No manual-post key: refused before any statement on the cash or journal tables.
    [$statements, $thrown] = cashStatements(fn () => qcrCreate($x['manager'], qcrBody($x, $opening)));

    Assert::assertInstanceOf(FinanceRefused::class, $thrown);
    Assert::assertSame(FinanceRefusal::NotPermitted, $thrown->reason);
    Assert::assertSame(['permission' => FinancePermissions::JOURNAL_POST_MANUAL], $thrown->context);
    Assert::assertSame($state, cashState());

    foreach (['financial_accounts', 'journal_entries', 'accounts', 'fiscal_periods'] as $table) {
        Assert::assertSame([], cashStatementsOn($statements, $table), $table);
    }

    // The manual-post key alone is no key to manage the register.
    $postOnly = FinanceSeed::actor('qcr-postonly', FinancePermissions::JOURNAL_POST_MANUAL);
    $none = cashRefusal(fn () => qcrCreate($postOnly, qcrBody($x)));

    Assert::assertSame(FinanceRefusal::NotPermitted, $none->reason);

    // The posting service's refusals pass through unchanged, and take the account row with them.
    foreach ([
        'a closed period' => [['opening_date' => '2026-02-10'], PeriodRefusal::PeriodClosed, 'entry_date'],
        'no period at all' => [['opening_date' => '2031-02-10'], PeriodRefusal::NoFiscalPeriod, 'entry_date'],
    ] as $label => [$over, $reason, $field]) {
        $refused = cashRefusal(fn () => qcrCreate($x['poster'], qcrBody($x, array_merge($opening, $over))));

        Assert::assertInstanceOf(PostingRefused::class, $refused, $label);
        Assert::assertSame($reason, $refused->reason, $label);
        Assert::assertSame($field, $refused->field, $label);
        Assert::assertSame($state, cashState(), $label);
    }

    foreach ([
        'a missing date' => [['opening_date' => '__absent__'], FinanceRefusal::InvalidDate, 'opening_date'],
        'an impossible date' => [['opening_date' => '2026-02-30'], FinanceRefusal::InvalidDate, 'opening_date'],
        'a date-time' => [['opening_date' => '2026-01-15 00:00:00'], FinanceRefusal::InvalidDate, 'opening_date'],
        'a missing offset' => [['opening_offset_account_id' => '__absent__'], FinanceRefusal::Validation, 'opening_offset_account_id'],
        'a revenue offset' => [['opening_offset_account_id' => $w['sales']], FinanceRefusal::LedgerAccountMismatch, 'opening_offset_account_id'],
        'the mapped account as its own offset' => [['opening_offset_account_id' => $w['cash']], FinanceRefusal::LedgerAccountMismatch, 'opening_offset_account_id'],
    ] as $label => [$over, $reason, $field]) {
        $refused = cashRefusal(fn () => qcrCreate($x['poster'], qcrBody($x, array_merge($opening, $over))));

        Assert::assertInstanceOf(FinanceRefused::class, $refused, $label);
        Assert::assertSame($reason, $refused->reason, $label);
        Assert::assertSame($field, $refused->field, $label);
        Assert::assertSame($state, cashState(), $label);
    }

    $view = qcrCreate($x['poster'], qcrBody($x, $opening));

    Assert::assertSame('250.5000', $view->balance);
    Assert::assertSame('250.5000', qcrBalance($view->id));

    $entry = (array) $connection->table('journal_entries')->first();

    Assert::assertSame('opening', $entry['source_type']);
    Assert::assertSame($view->id, $entry['source_id']);
    Assert::assertSame('2026-01-15', $entry['entry_date']);
    Assert::assertSame($x['poster'], $entry['posted_by']);
    Assert::assertFalse((bool) $entry['is_auto']);

    $lines = $connection->table('journal_lines')->where('entry_id', $entry['id'])->orderBy('line_no')->get()->map(static fn (object $row): array => (array) $row)->all();

    Assert::assertSame([strtoupper($w['cash']), 250.5, 0.0], [strtoupper((string) $lines[0]['account_id']), (float) $lines[0]['debit'], (float) $lines[0]['credit']]);
    Assert::assertSame([strtoupper($w['equity']), 0.0, 250.5], [strtoupper((string) $lines[1]['account_id']), (float) $lines[1]['debit'], (float) $lines[1]['credit']]);
    Assert::assertSame(['journal_entry_posted', 'financial_account_created'], array_column($connection->table('audit_logs')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(), 'action'));
});

// ------------------------------------------------------------------ AC-26, AC-28, AC-29: deactivate, delete

it('deactivates only at an exactly zero balance, refuses a transfer to or from an inactive account, and reactivates (AC-26, AC-27, AC-28)', function () {
    $x = qcrWorld();
    $w = $x['w'];
    $till = qcrCreate($x['manager'], qcrBody($x, ['code' => 'TILL']));
    $bank = qcrCreate($x['manager'], qcrBody($x, ['code' => 'BANK', 'type' => 'bank', 'account_id' => $w['bank']]));
    $deactivate = static fn (string $id, ?string $actor = null) => app(DeactivateFinancialAccountHandler::class)->handle(new DeactivateFinancialAccount($id, $actor ?? $x['manager']));

    // Positive, then negative, then a draft entry only: only the first two refuse.
    CashSeed::entry($w['periods'][1], '2026-01-05', [[$w['cash'], '0.0001', '0.0000'], [$w['equity'], '0.0000', '0.0001']]);

    $positive = cashRefusal(fn () => $deactivate($till->id));

    Assert::assertSame(FinanceRefusal::BalanceNotZero, $positive->reason);
    Assert::assertSame(['balance' => '0.0001'], $positive->context);

    CashSeed::entry($w['periods'][1], '2026-01-06', [[$w['cash'], '0.0000', '0.0002'], [$w['equity'], '0.0002', '0.0000']]);

    $negative = cashRefusal(fn () => $deactivate($till->id));

    Assert::assertSame(FinanceRefusal::BalanceNotZero, $negative->reason);
    Assert::assertSame(['balance' => '-0.0001'], $negative->context);

    CashSeed::entry($w['periods'][1], '2026-01-07', [[$w['cash'], '0.0001', '0.0000'], [$w['equity'], '0.0000', '0.0001']]);
    CashSeed::entry($w['periods'][1], '2026-01-08', [[$w['cash'], '500.0000', '0.0000'], [$w['equity'], '0.0000', '500.0000']], 'draft');

    Assert::assertSame('0.0000', qcrBalance($till->id));

    $off = $deactivate($till->id);

    Assert::assertFalse($off->isActive);
    Assert::assertSame('0.0000', $off->balance);

    $again = cashRefusal(fn () => $deactivate($till->id));

    Assert::assertSame(FinanceRefusal::AlreadyInactive, $again->reason);

    // An inactive account takes no transfer in or out, and no reversal; reads still work.
    CashSeed::entry($w['periods'][1], '2026-01-09', [[$w['bank'], '50.0000', '0.0000'], [$w['equity'], '0.0000', '50.0000']]);

    $state = cashState();

    foreach ([[$bank->id, $till->id, 'to_financial_account_id'], [$till->id, $bank->id, 'from_financial_account_id']] as [$from, $to, $field]) {
        $refused = cashRefusal(fn () => app(PostTransferHandler::class)->handle(new PostTransfer([
            'transfer_id' => strtoupper((string) Str::ulid()), 'from_financial_account_id' => $from, 'to_financial_account_id' => $to, 'amount' => '1', 'transfer_date' => '2026-03-15',
        ], $x['mover'])));

        Assert::assertSame(FinanceRefusal::FinancialAccountInactive, $refused->reason, $field);
        Assert::assertSame($field, $refused->field, $field);
    }

    Assert::assertSame($state, cashState());
    Assert::assertSame('0.0000', app(GetFinancialAccountHandler::class)->handle(new GetFinancialAccount($till->id, null, $x['viewer']))->balance);
    Assert::assertSame('Renamed', app(UpdateFinancialAccountHandler::class)->handle(new UpdateFinancialAccount($till->id, ['name' => 'Renamed'], $x['manager']))->name);

    // The ledger account is made unusable while the account is inactive: reactivation refuses with the chart's code.
    FinanceSeed::connection()->table('accounts')->where('id', $w['cash'])->update(['subtype' => 'bank']);

    $blocked = cashRefusal(fn () => app(ReactivateFinancialAccountHandler::class)->handle(new ReactivateFinancialAccount($till->id, $x['manager'])));

    Assert::assertSame(FinanceRefusal::LedgerAccountMismatch, $blocked->reason);

    FinanceSeed::connection()->table('accounts')->where('id', $w['cash'])->update(['subtype' => 'cash']);

    app(ReactivateFinancialAccountHandler::class)->handle(new ReactivateFinancialAccount($till->id, $x['manager']));

    Assert::assertTrue((bool) (CashSeed::financialAccountRow($till->id)['is_active'] ?? false));

    $twice = cashRefusal(fn () => app(ReactivateFinancialAccountHandler::class)->handle(new ReactivateFinancialAccount($till->id, $x['manager'])));

    Assert::assertSame(FinanceRefusal::AlreadyActive, $twice->reason);
});

it('refuses a delete while the account is named by a movement as account or as contra, or its ledger account has postings, and deletes a clean one once (AC-29)', function () {
    $x = qcrWorld();
    $w = $x['w'];
    $manager = $x['manager'];
    $delete = static fn (string $id) => app(DeleteFinancialAccountHandler::class)->handle(new DeleteFinancialAccount($id, $manager));

    $till = qcrCreate($manager, qcrBody($x, ['code' => 'TILL']));
    $bank = qcrCreate($manager, qcrBody($x, ['code' => 'BANK', 'type' => 'bank', 'account_id' => $w['bank']]));
    $clean = qcrCreate($manager, qcrBody($x, ['code' => 'CLEAN', 'account_id' => $w['till']]));

    // A movement that names the bank account only as its contra account (the account row is the till's).
    CashSeed::leg($till->id, ['contra_financial_account_id' => $bank->id]);

    $asContra = cashRefusal(fn () => $delete($bank->id));

    Assert::assertSame(FinanceRefusal::HasMovements, $asContra->reason);

    $asAccount = cashRefusal(fn () => $delete($till->id));

    Assert::assertSame(FinanceRefusal::HasMovements, $asAccount->reason);

    // Postings on the ledger account of an account that has no movement.
    CashSeed::entry($w['periods'][1], '2026-01-05', [[$w['till'], '5.0000', '0.0000'], [$w['equity'], '0.0000', '5.0000']]);

    $posted = cashRefusal(fn () => $delete($clean->id));

    Assert::assertSame(FinanceRefusal::HasPostings, $posted->reason);

    $spare = qcrCreate($manager, qcrBody($x, ['code' => 'SPARE', 'account_id' => FinanceSeed::account('1300', ['subtype' => 'cash'])]));
    $before = FinanceSeed::connection()->table('audit_logs')->count();

    $delete($spare->id);

    $row = CashSeed::financialAccountRow($spare->id);

    Assert::assertNotNull($row);
    Assert::assertNotNull($row['deleted_at']);
    Assert::assertSame($before + 1, FinanceSeed::connection()->table('audit_logs')->count());

    $twice = cashRefusal(fn () => $delete($spare->id));

    Assert::assertSame(FinanceRefusal::FinancialAccountNotLive, $twice->reason);

    // A deleted account still reads (with its deletion mark), refuses a rename, and leaves the default list.
    $read = app(GetFinancialAccountHandler::class)->handle(new GetFinancialAccount($spare->id, null, $x['viewer']));

    Assert::assertNotNull($read->deletedAt);

    $rename = cashRefusal(fn () => app(UpdateFinancialAccountHandler::class)->handle(new UpdateFinancialAccount($spare->id, ['name' => 'x'], $manager)));

    Assert::assertSame(FinanceRefusal::FinancialAccountNotLive, $rename->reason);

    $codes = array_map(static fn (FinancialAccountView $view): string => $view->code, app(ListFinancialAccountsHandler::class)->handle(new ListFinancialAccounts([], null, null, null, $x['viewer']))->rows);

    Assert::assertSame(['BANK', 'CLEAN', 'TILL'], $codes);
});

// ------------------------------------------------------------------ AC-12, AC-32, AC-73: secrecy and masking

it('never lets an account number, an IBAN or a SWIFT code reach an audit row, a log line, a refusal or a message, and masks the first two for a view-only caller (AC-32, AC-73, AC-37)', function () {
    $x = qcrWorld();
    $w = $x['w'];
    $manager = $x['manager'];

    // Sentinels carry a slash and a quote so a JSON-escaped copy is found by the core as well as the raw form.
    $sentinels = [
        'account_no' => ['SENTACC881420/"A7', 'SENTACC881420'],
        'iban' => ['SENTIBAN55137/"B9', 'SENTIBAN55137'],
        'swift' => ['SENTSWF9/"C', 'SENTSWF9'],
    ];
    $second = ['account_no' => 'SENTACC992211/"A8', 'iban' => 'SENTIBAN66248/"B8', 'swift' => 'SENTSWF8/"D'];
    $cores = array_merge(array_column($sentinels, 1), ['SENTACC992211', 'SENTIBAN66248', 'SENTSWF8']);

    $logged = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context);
    });

    // The positive control: the listener sees a log line, and the row itself holds the sentinel.
    Log::warning('control line '.$sentinels['account_no'][1]);

    Assert::assertStringContainsString($sentinels['account_no'][1], implode("\n", $logged));

    $refusals = [];
    $run = static function (callable $call) use (&$refusals): mixed {
        try {
            return $call();
        } catch (Throwable $thrown) {
            $refusals[] = $thrown::class.'|'.$thrown->getMessage().'|'.json_encode($thrown instanceof FinanceRefused ? [$thrown->field, $thrown->context] : []);

            return null;
        }
    };

    $details = [
        'bank_name' => 'First Bank', 'bank_branch_name' => 'Main', 'account_no' => $sentinels['account_no'][0],
        'iban' => $sentinels['iban'][0], 'swift' => $sentinels['swift'][0],
    ];

    $bank = qcrCreate($manager, qcrBody($x, array_merge($details, ['code' => 'BANK', 'type' => 'bank', 'account_id' => $w['bank']])));

    Assert::assertSame($sentinels['account_no'][0], $bank->accountNo);

    // Every refusal that can happen with the secrets in the request.
    $run(fn () => qcrCreate($manager, qcrBody($x, array_merge($details, ['code' => 'BANK', 'type' => 'bank', 'account_id' => $w['bank']]))));
    $run(fn () => qcrCreate($manager, qcrBody($x, array_merge($details, ['code' => 'BANK2', 'type' => 'bank', 'account_id' => $w['bank']]))));
    $run(fn () => qcrCreate($manager, qcrBody($x, array_merge($details, ['code' => 'CASHX', 'type' => 'cash_drawer']))));
    $run(fn () => qcrCreate($manager, qcrBody($x, array_merge($details, ['code' => 'BANK3', 'type' => 'bank', 'account_id' => $w['cash']]))));
    $run(fn () => qcrCreate($manager, qcrBody($x, array_merge($details, ['code' => 'BANK4', 'type' => 'bank', 'account_id' => $w['bank'], 'allow_negative' => 'true']))));
    $run(fn () => qcrCreate($manager, qcrBody($x, array_merge($details, ['code' => 'BANK5', 'type' => 'bank', 'account_id' => $w['bank'], 'current_balance' => '1']))));
    $run(fn () => qcrCreate($manager, qcrBody($x, array_merge($details, ['code' => 'BANK6', 'type' => 'bank', 'account_id' => $w['bank'], 'account_no' => str_repeat($sentinels['account_no'][1], 6)]))));
    $run(fn () => qcrCreate($manager, qcrBody($x, array_merge($details, ['code' => 'BANK7', 'type' => 'bank', 'account_id' => $w['bank'], 'iban' => $sentinels['iban'][1]."\n"]))));

    // Updates: a change to each secret, an unchanged repeat, immutable and unknown keys, a refused flag.
    $run(fn () => app(UpdateFinancialAccountHandler::class)->handle(new UpdateFinancialAccount($bank->id, $second, $manager)));
    $run(fn () => app(UpdateFinancialAccountHandler::class)->handle(new UpdateFinancialAccount($bank->id, $second, $manager)));
    $run(fn () => app(UpdateFinancialAccountHandler::class)->handle(new UpdateFinancialAccount($bank->id, array_merge($second, ['type' => 'cash_drawer']), $manager)));
    $run(fn () => app(UpdateFinancialAccountHandler::class)->handle(new UpdateFinancialAccount($bank->id, array_merge($second, ['nope' => 1]), $manager)));
    $run(fn () => app(UpdateFinancialAccountHandler::class)->handle(new UpdateFinancialAccount($bank->id, ['name' => '', 'account_no' => $second['account_no']], $manager)));
    $run(fn () => app(UpdateFinancialAccountHandler::class)->handle(new UpdateFinancialAccount(strtoupper((string) Str::ulid()), $second, $manager)));
    $run(fn () => app(UpdateFinancialAccountHandler::class)->handle(new UpdateFinancialAccount($bank->id, ['name' => 'Renamed'], $x['viewer'])));

    // Money through it: a transfer in, a refused deactivation, a reversal, a deactivation, a reactivation, a refused delete.
    $till = qcrCreate($manager, qcrBody($x, ['code' => 'TILL', 'account_id' => $w['till']]));
    CashSeed::entry($w['periods'][1], '2026-01-05', [[$w['till'], '100.0000', '0.0000'], [$w['equity'], '0.0000', '100.0000']]);

    $transferId = strtoupper((string) Str::ulid());
    $run(fn () => app(PostTransferHandler::class)->handle(new PostTransfer([
        'transfer_id' => $transferId, 'from_financial_account_id' => $till->id, 'to_financial_account_id' => $bank->id, 'amount' => '40', 'transfer_date' => '2026-03-15',
    ], $x['mover'])));
    $run(fn () => app(DeactivateFinancialAccountHandler::class)->handle(new DeactivateFinancialAccount($bank->id, $manager)));
    $run(fn () => app(DeleteFinancialAccountHandler::class)->handle(new DeleteFinancialAccount($bank->id, $manager)));
    $run(fn () => app(ReverseTransferHandler::class)->handle(new ReverseTransfer(['transfer_id' => $transferId, 'reversal_date' => '2026-03-20', 'reason' => 'mistake'], $x['reverser'])));
    $run(fn () => app(DeactivateFinancialAccountHandler::class)->handle(new DeactivateFinancialAccount($bank->id, $manager)));
    $run(fn () => app(DeactivateFinancialAccountHandler::class)->handle(new DeactivateFinancialAccount($bank->id, $manager)));
    $run(fn () => app(ReactivateFinancialAccountHandler::class)->handle(new ReactivateFinancialAccount($bank->id, $manager)));

    // The reads: a view-only caller, then a manager.
    $viewedGet = app(GetFinancialAccountHandler::class)->handle(new GetFinancialAccount($bank->id, null, $x['viewer']));
    $viewedList = app(ListFinancialAccountsHandler::class)->handle(new ListFinancialAccounts([], null, null, null, $x['viewer']));
    $managedGet = app(GetFinancialAccountHandler::class)->handle(new GetFinancialAccount($bank->id, null, $manager));
    $run(fn () => app(GetFinancialAccountHandler::class)->handle(new GetFinancialAccount($bank->id, '2026-02-30', $x['viewer'])));

    Assert::assertGreaterThan(10, count($refusals), 'The scenario must have produced refusals to scan.');

    // What a view-only caller sees: masked, never the secret; and a manager sees it in full.
    Assert::assertSame(str_repeat('*', strlen($second['account_no']) - 4).substr($second['account_no'], -4), $viewedGet->accountNo);
    Assert::assertSame(str_repeat('*', strlen($second['iban']) - 4).substr($second['iban'], -4), $viewedGet->iban);
    Assert::assertSame($second['account_no'], $managedGet->accountNo);
    Assert::assertSame($second['iban'], $managedGet->iban);

    $viewedRow = $viewedList->rows[0];

    Assert::assertSame($viewedGet->accountNo, $viewedRow->accountNo);
    Assert::assertSame($viewedGet->iban, $viewedRow->iban);

    foreach ([$viewedGet->accountNo, $viewedGet->iban, $viewedRow->accountNo, $viewedRow->iban] as $shown) {
        foreach ($cores as $core) {
            Assert::assertStringNotContainsString($core, (string) $shown);
        }
    }

    // The sinks: every audit row (every column), every log line, every refusal and message.
    $audit = json_encode(FinanceSeed::connection()->table('audit_logs')->get()->all(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $sinks = [
        'audit' => (string) $audit,
        'audit escaped' => (string) json_encode(FinanceSeed::connection()->table('audit_logs')->get()->all()),
        'refusals' => implode("\n", $refusals),
        'log' => implode("\n", array_slice($logged, 1)),
    ];

    // The scan has teeth: the same scan finds the secret in the table that must hold it.
    $table = (string) json_encode(FinanceSeed::connection()->table('financial_accounts')->get()->all());

    Assert::assertStringContainsString('SENTACC992211', $table);

    Assert::assertGreaterThan(8, FinanceSeed::connection()->table('audit_logs')->count());

    foreach ($sinks as $name => $content) {
        foreach ($cores as $core) {
            Assert::assertStringNotContainsString($core, $content, "{$core} leaked into {$name}");
        }
    }
});

it('masks a short, a four-character, a multibyte and a null account number the way the rule says, in a get and in a list (AC-32, D-33)', function () {
    $x = qcrWorld();
    $w = $x['w'];
    $cases = [
        ['A1', 'b-two', '**'],
        ['ABCD', 'b-four', '****'],
        ['ABCDE', 'b-five', '*BCDE'],
        ["\u{00FC}\u{00E9}\u{00F1}\u{00F8}\u{00E5}-1234", 'b-multi', '******1234'],
        [null, 'b-null', null],
    ];

    $ids = [];

    foreach ($cases as $index => [$number, $code]) {
        $account = FinanceSeed::account('15'.$index, ['subtype' => 'bank']);
        $ids[$code] = qcrCreate($x['manager'], qcrBody($x, ['code' => $code, 'type' => 'bank', 'account_id' => $account, 'account_no' => $number, 'iban' => $number]))->id;
    }

    $page = app(ListFinancialAccountsHandler::class)->handle(new ListFinancialAccounts([], null, null, null, $x['viewer']));
    $byCode = [];

    foreach ($page->rows as $row) {
        $byCode[$row->code] = $row;
    }

    foreach ($cases as [$number, $code, $masked]) {
        $code = strtoupper($code);
        $get = app(GetFinancialAccountHandler::class)->handle(new GetFinancialAccount($ids[strtolower($code)], null, $x['viewer']));

        Assert::assertSame($masked, $get->accountNo, $code);
        Assert::assertSame($masked, $get->iban, $code);
        Assert::assertSame($masked, $byCode[$code]->accountNo, $code);
        Assert::assertSame($masked, $byCode[$code]->iban, $code);

        $full = app(GetFinancialAccountHandler::class)->handle(new GetFinancialAccount($byCode[$code]->id, null, $x['manager']));

        Assert::assertSame($number, $full->accountNo, $code);
        Assert::assertSame($number === null ? null : strtoupper($number), $full->iban, $code);
    }

    unset($w);
});

// ------------------------------------------------------------------ AC-83: the journal reversal guard

it('refuses the manual reversal of a real transfer entry, and still reverses an opening entry and a manual entry, end to end (AC-83, AC-23)', function () {
    $x = qcrWorld();
    $w = $x['w'];
    $connection = FinanceSeed::connection();

    $till = qcrCreate($x['poster'], qcrBody($x, ['code' => 'TILL', 'opening_balance' => '100', 'opening_date' => '2026-01-10', 'opening_offset_account_id' => $w['equity']]));
    $bank = qcrCreate($x['manager'], qcrBody($x, ['code' => 'BANK', 'type' => 'bank', 'account_id' => $w['bank']]));
    $transferId = strtoupper((string) Str::ulid());

    $view = app(PostTransferHandler::class)->handle(new PostTransfer([
        'transfer_id' => $transferId, 'from_financial_account_id' => $till->id, 'to_financial_account_id' => $bank->id, 'amount' => '30', 'transfer_date' => '2026-03-15',
    ], $x['mover']));

    $opening = (string) $connection->table('journal_entries')->where('source_type', 'opening')->value('id');
    $reverse = static fn (?string $actor, mixed $id, string $date = '2026-03-20') => app(ReverseJournalEntryHandler::class)->handle(new ReverseJournalEntry($id, $date, 'mistake', $actor));

    // The transfer's entry, in any case: refused, and nothing moves.
    $state = cashState();

    foreach ([$view->journalEntryId, strtolower($view->journalEntryId)] as $id) {
        $refused = cashRefusal(fn () => $reverse($x['journalReverser'], $id));

        Assert::assertInstanceOf(FinanceRefused::class, $refused);
        Assert::assertSame(FinanceRefusal::ReversalOwnedBySource, $refused->reason);
        Assert::assertSame(['source_type' => 'bank_transaction', 'source_id' => $transferId], $refused->context);
        Assert::assertSame($state, cashState());
    }

    // An outsider is told nothing about whose entry it is; an unknown or malformed id gets the old refusal.
    $outsider = cashRefusal(fn () => $reverse($x['viewer'], $view->journalEntryId));

    Assert::assertSame(FinanceRefusal::NotPermitted, $outsider->reason);

    foreach ([strtoupper((string) Str::ulid()), 'not-an-id', '', 12345] as $id) {
        $refused = cashRefusal(fn () => $reverse($x['journalReverser'], $id));

        Assert::assertInstanceOf(PostingRefused::class, $refused);
        Assert::assertSame('entry_not_found', $refused->reason->value, (string) $id);
    }

    expect(cashState())->toBe($state);
    Assert::assertSame('70.0000', qcrBalance($till->id));

    // The transfer is still reversible the right way, and the opening entry the journal way.
    $reversed = app(ReverseTransferHandler::class)->handle(new ReverseTransfer(['transfer_id' => $transferId, 'reversal_date' => '2026-03-20', 'reason' => 'mistake'], $x['reverser']));

    Assert::assertSame('100.0000', qcrBalance($till->id));

    $openingReversal = $reverse($x['journalReverser'], $opening, '2026-03-21');

    Assert::assertFalse($openingReversal->replayed);
    Assert::assertSame('0.0000', qcrBalance($till->id));
    Assert::assertNotNull($reversed->reversalEntryId);
});

// ------------------------------------------------------------------ AC-37: the list filters

it('treats a LIKE wildcard in the q filter as text, never as a pattern, and refuses a bad filter instead of ignoring it (AC-37)', function () {
    $x = qcrWorld();
    $rows = [['PCT', '100% real', '1500'], ['UND', 'Cash_box', '1501'], ['SPC', 'Cash box', '1502'], ['BSL', 'Back\slash', '1503']];

    foreach ($rows as [$code, $name, $ledger]) {
        qcrCreate($x['manager'], qcrBody($x, ['code' => $code, 'name' => $name, 'account_id' => FinanceSeed::account($ledger, ['subtype' => 'cash'])]));
    }

    $codes = static fn (string $q): array => array_map(
        static fn (FinancialAccountView $view): string => $view->code,
        app(ListFinancialAccountsHandler::class)->handle(new ListFinancialAccounts(['q' => $q], null, null, null, $x['viewer']))->rows,
    );

    Assert::assertSame(['PCT'], $codes('100%'));
    Assert::assertSame(['PCT'], $codes('%'));
    Assert::assertSame(['UND'], $codes('_'));
    Assert::assertSame(['BSL'], $codes('\\'));
    Assert::assertSame(['UND'], $codes('Cash_'));
    Assert::assertSame(['SPC', 'UND'], $codes('Cash'));
    Assert::assertSame(['BSL'], $codes('Back\\'));

    foreach ([
        'blank' => ['q' => ''],
        'over 100 characters' => ['q' => str_repeat('a', 101)],
        'a type in the wrong case' => ['type' => 'Bank'],
        'a string for the flag' => ['is_active' => 'true'],
        'an int for the flag' => ['is_active' => 1],
        'a bad branch' => ['branch_id' => 'nope'],
        'an unknown filter' => ['currency' => 'USD'],
    ] as $label => $filters) {
        $refused = cashRefusal(fn () => app(ListFinancialAccountsHandler::class)->handle(new ListFinancialAccounts($filters, null, null, null, $x['viewer'])));

        Assert::assertInstanceOf(FinanceRefused::class, $refused, $label);
        Assert::assertSame(FinanceRefusal::Validation, $refused->reason, $label);
    }

    foreach ([0, -1, 201, '10', 10.0, true, []] as $size) {
        $refused = cashRefusal(fn () => app(ListFinancialAccountsHandler::class)->handle(new ListFinancialAccounts([], $size, null, null, $x['viewer'])));

        Assert::assertInstanceOf(FinanceRefused::class, $refused, 'page size '.json_encode($size));
        Assert::assertSame(FinanceRefusal::PageSizeInvalid, $refused->reason, 'page size '.json_encode($size));
    }
});
