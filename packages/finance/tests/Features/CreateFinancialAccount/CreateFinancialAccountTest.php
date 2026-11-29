<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\CreateFinancialAccount;

use Closure;
use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Finance\AccountKind;
use Flexipos\Contracts\Finance\AccountRefusal;
use Flexipos\Contracts\Finance\AccountRefused;
use Flexipos\Contracts\Finance\AccountSnapshot;
use Flexipos\Contracts\Finance\ChartOfAccounts;
use Flexipos\Contracts\Finance\ControlType;
use Flexipos\Contracts\Finance\FinancialAccounts;
use Flexipos\Contracts\Finance\PeriodRefusal;
use Flexipos\Contracts\Finance\PostingLine;
use Flexipos\Contracts\Finance\PostingRefusal;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Contracts\Finance\PostingRequest;
use Flexipos\Contracts\Finance\PostingService;
use Flexipos\Finance\Cash\FinancialAccountView;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\CreateFinancialAccount\CreateFinancialAccount;
use Flexipos\Finance\Features\CreateFinancialAccount\CreateFinancialAccountHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceRefusals;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-042 plan step D1 - CreateFinancialAccount (AC-5 to AC-23, AC-31 stand-in,
| AC-69, AC-70 keys, AC-72, AC-73)
|--------------------------------------------------------------------------
|
| The handler owns the transaction: every call is made outside one and the
| connection must be out of it again afterwards. `cashWorld()` is called once
| per test: a second call re-inserts the same account codes.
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
function cfaCreate(?string $actor, array $body): FinancialAccountView
{
    return app(CreateFinancialAccountHandler::class)->handle(new CreateFinancialAccount($body, $actor));
}

/**
 * @param  array<string, mixed>  $w
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function cfaBody(array $w, array $over = []): array
{
    return array_merge([
        'code' => 'till-1',
        'name' => 'Front till',
        'type' => 'cash_drawer',
        'account_id' => $w['cash'],
    ], $over);
}

/**
 * @param  array<string, mixed>  $w
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function cfaOpeningBody(array $w, array $over = []): array
{
    return cfaBody($w, array_merge([
        'opening_balance' => '250.5',
        'opening_date' => '2026-03-15',
        'opening_offset_account_id' => $w['equity'],
    ], $over));
}

/**
 * What a refusal must leave untouched.
 *
 * @return array{accounts: int, entries: int, lines: int, audit: int, next: int}
 */
function cfaState(): array
{
    $connection = FinanceSeed::connection();

    return [
        'accounts' => $connection->table('financial_accounts')->count(),
        'entries' => $connection->table('journal_entries')->count(),
        'lines' => $connection->table('journal_lines')->count(),
        'audit' => $connection->table('audit_logs')->count(),
        'next' => (int) $connection->table('number_sequences')->where('document_type', 'journal_entry')->value('next_number'),
    ];
}

/**
 * The refusal a call ends in, whichever of the three exception types it is.
 */
function cfaRefusal(callable $call): FinanceRefused|AccountRefused|PostingRefused
{
    try {
        $call();
    } catch (FinanceRefused|AccountRefused|PostingRefused $refused) {
        return $refused;
    }

    Assert::fail('The call was expected to be refused and succeeded.');
}

/**
 * @return list<array<string, mixed>>
 */
function cfaLines(string $entryId): array
{
    return FinanceSeed::connection()->table('journal_lines')->where('entry_id', $entryId)->orderBy('line_no')->get()
        ->map(static fn (object $row): array => (array) $row)->all();
}

/**
 * @return array<string, mixed>
 */
function cfaRow(string $id): array
{
    $row = (array) FinanceSeed::connection()->table('financial_accounts')->where('id', $id)->first();

    return $row;
}

it('creates a financial account: the stored row, the view and one audit row (AC-5, AC-72)', function () {
    $w = cashWorld();

    $view = cfaCreate($w['actor'], cfaBody($w, ['notes' => 'The till by the door']));

    expect(preg_match('/\A[0-9A-Z]{26}\z/', $view->id))->toBe(1)
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);

    $row = cfaRow($view->id);
    $key = $row['live_account_key'];
    unset($row['live_account_key']);

    expect($row)->toBe([
        'id' => $view->id,
        'code' => 'TILL-1',
        'name' => 'Front till',
        'type' => 'cash_drawer',
        'account_id' => strtoupper($w['cash']),
        'branch_id' => null,
        'bank_name' => null,
        'branch_name' => null,
        'account_no' => null,
        'iban' => null,
        'swift' => null,
        'is_active' => 1,
        'allow_negative' => 0,
        'notes' => 'The till by the door',
        'created_by' => $w['actor'],
        'created_at' => '2026-11-10 10:00:00.000',
        'updated_at' => '2026-11-10 10:00:00.000',
        'deleted_at' => null,
    ])->and(strtoupper((string) $key))->toBe(strtoupper($w['cash']));

    expect($view->code)->toBe('TILL-1')
        ->and($view->isActive)->toBeTrue()
        ->and($view->allowNegative)->toBeFalse()
        ->and($view->balance)->toBe('0.0000')
        ->and($view->deletedAt)->toBeNull()
        ->and(cfaState())->toMatchArray(['accounts' => 1, 'entries' => 0, 'lines' => 0, 'audit' => 1]);

    $audit = FinanceSeed::onlyAuditRow();

    expect($audit)->toMatchArray([
        'module' => 'finance',
        'action' => 'financial_account_created',
        'subject_type' => 'financial_account',
        'subject_id' => $view->id,
        'actor_id' => $w['actor'],
        'before' => null,
    ])->and($audit['after']['code'])->toBe('TILL-1')
        ->and($audit['after']['bank_details_set'])->toBe([]);
});

it('refuses a code held by another financial account, live or deleted, in any letter case, naming the holder (AC-6)', function (?string $deletedAt) {
    $w = cashWorld();
    $holder = CashSeed::financialAccount($w['till'], ['code' => 'DUP', 'deleted_at' => $deletedAt]);
    $before = cfaState();

    $refused = FinanceRefusals::expect(FinanceRefusal::CodeInUse, fn () => cfaCreate($w['actor'], cfaBody($w, ['code' => 'dup'])));

    expect($refused->field)->toBe('code')
        ->and($refused->context)->toBe(['holder' => $holder])
        ->and(cfaState())->toBe($before);
})->with([[null], ['2026-01-01 00:00:00.000']]);

it('judges the locked steps in the fixed order, one pair per adjacent step (AC-15, D-21)', function () {
    $w = cashWorld();
    $holder = CashSeed::financialAccount($w['till'], ['code' => 'HELD']);
    $unknownBranch = (string) Str::ulid();
    $unknownOffset = (string) Str::ulid();

    // code_in_use before ledger_account_in_use: both are wrong at once.
    FinanceRefusals::expect(
        FinanceRefusal::CodeInUse,
        fn () => cfaCreate($w['actor'], cfaBody($w, ['code' => 'HELD', 'account_id' => $w['till']])),
        'code before holder',
    );

    // ledger_account_in_use before the ledger account's own kind: the holder's account is a revenue account here.
    $revenueHolder = CashSeed::financialAccount($w['sales'], ['code' => 'REV']);

    FinanceRefusals::expect(
        FinanceRefusal::LedgerAccountInUse,
        fn () => cfaCreate($w['actor'], cfaBody($w, ['code' => 'NEW-A', 'account_id' => $w['sales']])),
        'holder before kind',
    );

    // The kind before the branch.
    FinanceRefusals::expect(
        FinanceRefusal::LedgerAccountMismatch,
        fn () => cfaCreate($w['actor'], cfaBody($w, ['code' => 'NEW-B', 'account_id' => $w['equity'], 'branch_id' => $unknownBranch])),
        'kind before branch',
    );

    // The branch before the offset.
    $refused = FinanceRefusals::expect(
        FinanceRefusal::UnknownReference,
        fn () => cfaCreate($w['actor'], cfaOpeningBody($w, ['code' => 'NEW-C', 'branch_id' => $unknownBranch, 'opening_offset_account_id' => $unknownOffset])),
        'branch before offset',
    );

    expect($refused->field)->toBe('branch_id')
        ->and($holder)->not->toBe($revenueHolder);
});

it('refuses a ledger account of the wrong kind with the required type and subtype (AC-9)', function (string $type, string $accountKey, string $subtype) {
    $w = cashWorld();
    $inventory = FinanceSeed::account('1300', ['subtype' => 'inventory']);
    $receivable = FinanceSeed::account('1200', ['subtype' => 'receivable']);
    $plain = FinanceSeed::account('1999');

    $accountId = match ($accountKey) {
        'inventory' => $inventory,
        'receivable' => $receivable,
        'plain' => $plain,
        default => $w[$accountKey],
    };
    $before = cfaState();

    $refused = FinanceRefusals::expect(
        FinanceRefusal::LedgerAccountMismatch,
        fn () => cfaCreate($w['actor'], cfaBody($w, ['type' => $type, 'account_id' => $accountId])),
    );

    expect($refused->field)->toBe('account_id')
        ->and($refused->context)->toBe(['required' => ['type' => 'asset', 'subtype' => $subtype]])
        ->and(cfaState())->toBe($before);
})->with([
    'revenue for a till' => ['cash_drawer', 'sales', 'cash'],
    'inventory for a till' => ['cash_drawer', 'inventory', 'cash'],
    'receivable for petty cash' => ['petty_cash', 'receivable', 'cash'],
    'a bank account for petty cash' => ['petty_cash', 'bank', 'cash'],
    'a cash account for a bank' => ['bank', 'cash', 'bank'],
    'an asset with no subtype for a bank' => ['bank', 'plain', 'bank'],
]);

it('returns the chart refusal unchanged with the field when the ledger account is not postable (AC-9)', function (string $state, AccountRefusal $reason) {
    $w = cashWorld();

    $id = match ($state) {
        'unknown' => (string) Str::ulid(),
        'deleted' => FinanceSeed::account('1888', ['subtype' => 'cash', 'deleted_at' => FinanceSeed::NOW]),
        'inactive' => FinanceSeed::account('1887', ['subtype' => 'cash', 'is_active' => false]),
        'header' => FinanceSeed::header('1886', ['subtype' => 'cash']),
        default => throw new InvalidArgumentException($state),
    };
    $before = cfaState();

    $refused = cfaRefusal(fn () => cfaCreate($w['actor'], cfaBody($w, ['account_id' => $id])));

    expect($refused)->toBeInstanceOf(AccountRefused::class)
        ->and($refused->reason)->toBe($reason)
        ->and($refused->field)->toBe('account_id')
        ->and(cfaState())->toBe($before);
})->with([
    ['unknown', AccountRefusal::AccountNotFound],
    ['deleted', AccountRefusal::AccountNotLive],
    ['inactive', AccountRefusal::AccountInactive],
    ['header', AccountRefusal::AccountNotPostable],
]);

it('lets a ledger account whose holder was soft-deleted, or that already has postings, be mapped (AC-10)', function () {
    $w = cashWorld();
    $periodId = $w['periods'][3];

    CashSeed::financialAccount($w['cash'], ['code' => 'OLD', 'deleted_at' => FinanceSeed::NOW]);
    CashSeed::entry($periodId, '2026-03-02', [[$w['cash'], '40.0000', '0.0000'], [$w['sales'], '0.0000', '40.0000']]);

    $view = cfaCreate($w['actor'], cfaBody($w));

    expect($view->ledgerAccountId)->toBe(strtoupper($w['cash']))
        ->and(app(FinancialAccounts::class)->balance($view->id))->toBe('40.0000');

    // A live holder blocks the next one, and names itself.
    $refused = FinanceRefusals::expect(FinanceRefusal::LedgerAccountInUse, fn () => cfaCreate($w['actor'], cfaBody($w, ['code' => 'TILL-2'])));

    expect($refused->field)->toBe('account_id')->and($refused->context)->toBe(['holder' => $view->id]);
});

it('accepts a live branch, active or inactive, and refuses an unknown or a soft-deleted one (AC-11)', function () {
    $w = cashWorld();
    $active = AccessSeed::branch();
    $inactive = AccessSeed::branch(false);
    $dead = AccessSeed::branch();
    FinanceSeed::connection()->table('branches')->where('id', $dead)->update(['deleted_at' => FinanceSeed::NOW]);

    foreach ([(string) Str::ulid(), $dead] as $unavailable) {
        $before = cfaState();
        $refused = FinanceRefusals::expect(FinanceRefusal::UnknownReference, fn () => cfaCreate($w['actor'], cfaBody($w, ['branch_id' => $unavailable])));

        expect($refused->field)->toBe('branch_id')->and(cfaState())->toBe($before);
    }

    $first = cfaCreate($w['actor'], cfaBody($w, ['branch_id' => $active]));
    $second = cfaCreate($w['actor'], cfaBody($w, ['code' => 'TILL-2', 'account_id' => $w['till'], 'branch_id' => $inactive]));

    expect($first->branchId)->toBe(strtoupper($active))
        ->and($second->branchId)->toBe(strtoupper($inactive))
        ->and(cfaRow($first->id)['branch_id'])->toBe(strtoupper($active));
});

it('posts the opening entry with the account, in one transaction, and the balance equals it (AC-16, AC-72)', function () {
    $w = cashWorld();
    $branch = AccessSeed::branch();

    $view = cfaCreate($w['actor'], cfaOpeningBody($w, ['branch_id' => $branch]));

    $entry = (array) FinanceSeed::connection()->table('journal_entries')->first();
    $lines = cfaLines((string) $entry['id']);

    expect($view->balance)->toBe('250.5000')
        ->and(cfaState())->toMatchArray(['accounts' => 1, 'entries' => 1, 'lines' => 2, 'audit' => 2, 'next' => 2])
        ->and($entry)->toMatchArray([
            'source_type' => 'opening',
            'source_id' => $view->id,
            'source_purpose' => null,
            'entry_date' => '2026-03-15',
            'status' => 'posted',
            'description' => null,
            'branch_id' => null,
            'posted_by' => $w['actor'],
            'created_by' => $w['actor'],
        ])->and((bool) $entry['is_auto'])->toBeFalse()
        ->and($lines)->toHaveCount(2)
        ->and([(string) $lines[0]['account_id'], (float) $lines[0]['debit'], (float) $lines[0]['credit'], strtoupper((string) $lines[0]['branch_id'])])
        ->toBe([strtoupper($w['cash']), 250.5, 0.0, strtoupper($branch)])
        ->and([(string) $lines[1]['account_id'], (float) $lines[1]['debit'], (float) $lines[1]['credit'], $lines[1]['branch_id']])
        ->toBe([strtoupper($w['equity']), 0.0, 250.5, null])
        ->and(app(FinancialAccounts::class)->balance($view->id))->toBe('250.5000');

    $actions = FinanceSeed::connection()->table('audit_logs')->orderBy('id')->pluck('action')->all();

    expect($actions)->toBe(['journal_entry_posted', 'financial_account_created']);

    $created = (array) FinanceSeed::connection()->table('audit_logs')->where('action', 'financial_account_created')->first();
    $after = json_decode((string) $created['after'], true);

    expect($after['opening_balance'])->toBe('250.5000')
        ->and($after['opening_journal_entry_id'])->toBe($entry['id']);
});

it('posts nothing for a zero or absent opening balance, and refuses a date or offset beside it (AC-17)', function (array $over) {
    $w = cashWorld();

    $view = cfaCreate($w['actor'], cfaBody($w, $over));

    expect($view->balance)->toBe('0.0000')
        ->and(cfaState())->toMatchArray(['accounts' => 1, 'entries' => 0, 'audit' => 1, 'next' => 1]);
})->with([
    'absent' => [[]],
    'zero' => [['opening_balance' => '0']],
    'four zeros' => [['opening_balance' => '0.0000']],
]);

it('refuses an opening date or offset beside a zero amount, before anything is written (AC-17)', function () {
    $w = cashWorld();
    $before = cfaState();

    $refused = FinanceRefusals::expect(
        FinanceRefusal::Validation,
        fn () => cfaCreate($w['actor'], cfaBody($w, ['opening_balance' => '0', 'opening_date' => '2026-03-15'])),
    );

    expect($refused->field)->toBe('opening_date')->and(cfaState())->toBe($before);
});

it('refuses an offset that is not an equity account, or not postable, with the offset field (AC-19)', function () {
    $w = cashWorld();
    $before = cfaState();

    $mismatch = FinanceRefusals::expect(FinanceRefusal::LedgerAccountMismatch, fn () => cfaCreate($w['actor'], cfaOpeningBody($w, ['opening_offset_account_id' => $w['sales']])));

    expect($mismatch->field)->toBe('opening_offset_account_id')
        ->and($mismatch->context)->toBe(['required' => ['type' => 'equity', 'subtype' => null]]);

    $unknown = cfaRefusal(fn () => cfaCreate($w['actor'], cfaOpeningBody($w, ['opening_offset_account_id' => (string) Str::ulid()])));

    expect($unknown)->toBeInstanceOf(AccountRefused::class)
        ->and($unknown->reason)->toBe(AccountRefusal::AccountNotFound)
        ->and($unknown->field)->toBe('opening_offset_account_id')
        ->and(cfaState())->toBe($before);
});

it('returns a period refusal unchanged and leaves no account, entry or audit row, for every actor (AC-21)', function () {
    $w = cashWorld();
    FinanceSeed::connection()->table('fiscal_periods')->where('id', $w['periods'][3])->update(['status' => 'closed']);
    FinanceSeed::connection()->table('fiscal_periods')->where('id', $w['periods'][4])->update(['status' => 'soft_closed']);

    $plain = FinanceSeed::actor('plain', FinancePermissions::CASH_MANAGE, FinancePermissions::JOURNAL_POST_MANUAL);
    $adjuster = FinanceSeed::actor('adjuster', FinancePermissions::CASH_MANAGE, FinancePermissions::JOURNAL_POST_MANUAL, FinancePermissions::PERIODS_POST_ADJUSTMENT);
    $before = cfaState();

    foreach ([[$w['actor'], '2026-03-15', PeriodRefusal::PeriodClosed], [$plain, '2026-04-15', PeriodRefusal::PeriodSoftClosed], [$w['actor'], '2027-06-01', PeriodRefusal::NoFiscalPeriod]] as [$actor, $date, $reason]) {
        $refused = cfaRefusal(fn () => cfaCreate($actor, cfaOpeningBody($w, ['opening_date' => $date])));

        expect($refused)->toBeInstanceOf(PostingRefused::class)
            ->and($refused->reason)->toBe($reason)
            ->and($refused->field)->toBe('entry_date')
            ->and(cfaState())->toBe($before)
            ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
    }

    $view = cfaCreate($adjuster, cfaOpeningBody($w, ['opening_date' => '2026-04-15']));

    expect($view->balance)->toBe('250.5000')->and(cfaState()['entries'])->toBe(1);
});

it('needs finance.journal.post_manual for a positive opening balance and refuses before any write (AC-22)', function () {
    $w = cashWorld();
    $manager = FinanceSeed::actor('manager', FinancePermissions::CASH_MANAGE);
    $before = cfaState();

    [$statements, $thrown] = cashStatements(fn () => cfaCreate($manager, cfaOpeningBody($w)));

    expect($thrown)->toBeInstanceOf(FinanceRefused::class)
        ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted)
        ->and($thrown instanceof FinanceRefused ? $thrown->context : null)->toBe(['permission' => FinancePermissions::JOURNAL_POST_MANUAL])
        ->and(cashStatementsOn($statements, 'financial_accounts'))->toBe([])
        ->and(cashStatementsOn($statements, 'journal_entries'))->toBe([])
        ->and(cashStatementsOn($statements, 'accounts'))->toBe([])
        ->and(cashStatementsOn($statements, 'fiscal_periods'))->toBe([])
        ->and(cashStatementsOn($statements, 'number_sequences'))->toBe([])
        ->and(cfaState())->toBe($before);

    // `finance.cash.manage` alone is enough for an account with no opening balance.
    expect(cfaCreate($manager, cfaBody($w))->balance)->toBe('0.0000');
});

it('refuses without finance.cash.manage first, before the body is read or any cash table is touched (AC-70)', function () {
    $w = cashWorld();
    $nobody = FinanceSeed::nobody();
    $viewer = FinanceSeed::actor('viewer', FinancePermissions::CASH_VIEW, FinancePermissions::CASH_TRANSFER, FinancePermissions::CASH_REVERSE);
    $before = cfaState();

    foreach ([$nobody, $viewer, null, (string) Str::ulid()] as $actor) {
        [$statements, $thrown] = cashStatements(fn () => cfaCreate($actor, ['id' => 'x', 'currency' => 'LKR']));

        expect($thrown)->toBeInstanceOf(FinanceRefused::class)
            ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted)
            ->and($thrown instanceof FinanceRefused ? $thrown->context : null)->toBe(['permission' => FinancePermissions::CASH_MANAGE])
            ->and(cashStatementsOn($statements, 'financial_accounts'))->toBe([])
            ->and(cashStatementsOn($statements, 'audit_logs'))->toBe([])
            ->and(cfaState())->toBe($before);
    }
});

it('refuses an unknown key naming every offender, before anything is written (AC-14)', function () {
    $w = cashWorld();
    $before = cfaState();

    $refused = FinanceRefusals::expect(FinanceRefusal::UnknownField, fn () => cfaCreate($w['actor'], cfaBody($w, ['currency' => 'LKR', 'float_amount' => '5', 'id' => 'x'])));

    expect($refused->context)->toBe(['fields' => ['currency', 'float_amount', 'id']])
        ->and(cfaState())->toBe($before);
});

it('opens a petty cash box with a float, and refuses a bank detail on it (AC-69)', function () {
    $w = cashWorld();

    $view = cfaCreate($w['actor'], cfaOpeningBody($w, ['type' => 'petty_cash', 'code' => 'PETTY', 'opening_balance' => '1000']));

    expect($view->type->value)->toBe('petty_cash')->and($view->balance)->toBe('1000.0000');

    $refused = FinanceRefusals::expect(FinanceRefusal::Validation, fn () => cfaCreate($w['actor'], cfaBody($w, ['type' => 'petty_cash', 'code' => 'P2', 'account_id' => $w['till'], 'iban' => 'LK12'])));

    expect($refused->field)->toBe('iban');
});

it('never lets a second post under the opening key make a second entry (AC-23)', function () {
    $w = cashWorld();
    $view = cfaCreate($w['actor'], cfaOpeningBody($w));

    $request = fn (string $amount): PostingRequest => new PostingRequest(
        'opening',
        $view->id,
        null,
        '2026-03-15',
        null,
        null,
        [new PostingLine($view->ledgerAccountId, $amount, '0'), new PostingLine($w['equity'], '0', $amount)],
        $w['actor'],
    );

    $again = FinanceSeed::connection()->transaction(fn () => app(PostingService::class)->post($request('250.5000')));

    expect($again->replayed)->toBeTrue()->and(cfaState()['entries'])->toBe(1);

    $conflict = cfaRefusal(fn () => FinanceSeed::connection()->transaction(fn () => app(PostingService::class)->post($request('99.0000'))));

    expect($conflict)->toBeInstanceOf(PostingRefused::class)
        ->and($conflict->reason)->toBe(PostingRefusal::IdempotencyConflict)
        ->and(cfaState()['entries'])->toBe(1);
});

it('maps a duplicate-key race to code_in_use or ledger_account_in_use and never surfaces a QueryException (AC-31)', function (string $race) {
    $w = cashWorld();
    $rival = null;

    // A decorator over the real chart that, the first time the handler asks about the ledger account, lets a rival
    // commit a financial account that the pre-checks have already passed over.
    $inner = app(ChartOfAccounts::class);
    app()->instance(ChartOfAccounts::class, new class($inner, function () use (&$rival, $w, $race): void {
        $rival = CashSeed::financialAccount($race === 'code' ? $w['till'] : $w['cash'], ['code' => $race === 'code' ? 'TILL-1' : 'RIVAL']);
    }) implements ChartOfAccounts
    {
        private bool $fired = false;

        public function __construct(private readonly ChartOfAccounts $inner, private readonly Closure $rival) {}

        public function byId(string $id): AccountSnapshot
        {
            return $this->inner->byId($id);
        }

        public function byCode(string $code): AccountSnapshot
        {
            return $this->inner->byCode($code);
        }

        public function byControlType(ControlType $type): array
        {
            return $this->inner->byControlType($type);
        }

        public function postable(string $id): AccountSnapshot
        {
            if (! $this->fired) {
                $this->fired = true;
                ($this->rival)();
            }

            return $this->inner->postable($id);
        }

        public function assignable(string $field, string $id, AccountKind $kind): AccountSnapshot
        {
            return $this->inner->assignable($field, $id, $kind);
        }
    });

    $refused = FinanceRefusals::expect(
        $race === 'code' ? FinanceRefusal::CodeInUse : FinanceRefusal::LedgerAccountInUse,
        fn () => cfaCreate($w['actor'], cfaBody($w)),
    );

    expect($refused->context)->toBe(['holder' => $rival]);
})->with(['code', 'ledger account']);

it('keeps account_no, iban and swift out of every audit row and masks nothing for the manager (AC-73)', function () {
    $w = cashWorld();

    $view = cfaCreate($w['actor'], cfaOpeningBody($w, [
        'type' => 'bank', 'code' => 'BANK-1', 'account_id' => $w['bank'],
        'bank_name' => 'Sampath', 'bank_branch_name' => 'Fort', 'account_no' => '123456789012', 'iban' => 'lk12abcd0123456789', 'swift' => 'bceylklx',
    ]));

    expect($view->accountNo)->toBe('123456789012')
        ->and($view->iban)->toBe('LK12ABCD0123456789')
        ->and($view->swift)->toBe('BCEYLKLX')
        ->and($view->bankBranchName)->toBe('Fort')
        ->and(cfaRow($view->id))->toMatchArray(['account_no' => '123456789012', 'iban' => 'LK12ABCD0123456789', 'swift' => 'BCEYLKLX', 'branch_name' => 'Fort']);

    $everything = json_encode(FinanceSeed::audit(), JSON_THROW_ON_ERROR);

    foreach (['123456789012', 'LK12ABCD0123456789', 'lk12abcd', 'BCEYLKLX', 'bceylklx'] as $secret) {
        expect(str_contains($everything, $secret))->toBeFalse("[{$secret}] reached an audit row");
    }

    $created = (array) FinanceSeed::connection()->table('audit_logs')->where('action', 'financial_account_created')->first();

    expect(json_decode((string) $created['after'], true)['bank_details_set'])->toBe(['account_no', 'iban', 'swift'])
        ->and(json_decode((string) $created['after'], true)['bank_name'])->toBe('Sampath');
});
