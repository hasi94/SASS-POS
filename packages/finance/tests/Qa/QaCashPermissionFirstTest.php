<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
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
use Flexipos\Finance\Features\GetTransfer\GetTransfer;
use Flexipos\Finance\Features\GetTransfer\GetTransferHandler;
use Flexipos\Finance\Features\ListFinancialAccounts\ListFinancialAccounts;
use Flexipos\Finance\Features\ListFinancialAccounts\ListFinancialAccountsHandler;
use Flexipos\Finance\Features\ListTransfers\ListTransfers;
use Flexipos\Finance\Features\ListTransfers\ListTransfersHandler;
use Flexipos\Finance\Features\PostTransfer\PostTransfer;
use Flexipos\Finance\Features\PostTransfer\PostTransferHandler;
use Flexipos\Finance\Features\ReactivateFinancialAccount\ReactivateFinancialAccount;
use Flexipos\Finance\Features\ReactivateFinancialAccount\ReactivateFinancialAccountHandler;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransfer;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransferHandler;
use Flexipos\Finance\Features\UpdateFinancialAccount\UpdateFinancialAccount;
use Flexipos\Finance\Features\UpdateFinancialAccount\UpdateFinancialAccountHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\Events\TransactionBeginning;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-042 - the permission is judged before the request is read (AC-70)
|--------------------------------------------------------------------------
|
| The developers' matrix calls each slice with a well-formed request, so a
| handler that read and validated its body before it asked for the key would
| still pass it. Here every call carries a request that is wrong in every way a
| request can be (a malformed id, an unknown key, a bad filter, a page size of
| zero), made by a caller without the key. The answer must be `not_permitted`
| naming the key, with no read of any cash, journal or chart table and no
| transaction: not a validation refusal, which would tell an outsider about the
| shape of the request.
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
 * Each slice with a deliberately malformed request: `[key, call(actor)]`.
 *
 * @return array<string, array{0: string, 1: callable(?string): mixed}>
 */
function qcpSlices(): array
{
    return [
        'CreateFinancialAccount' => [FinancePermissions::CASH_MANAGE, fn (?string $actor) => app(CreateFinancialAccountHandler::class)->handle(new CreateFinancialAccount(['id' => 'x', 'code' => ' bad', 'type' => 'nope'], $actor))],
        'UpdateFinancialAccount' => [FinancePermissions::CASH_MANAGE, fn (?string $actor) => app(UpdateFinancialAccountHandler::class)->handle(new UpdateFinancialAccount('not-an-id', ['code' => 'x', 'zzz' => 1], $actor))],
        'DeactivateFinancialAccount' => [FinancePermissions::CASH_MANAGE, fn (?string $actor) => app(DeactivateFinancialAccountHandler::class)->handle(new DeactivateFinancialAccount('not-an-id', $actor))],
        'ReactivateFinancialAccount' => [FinancePermissions::CASH_MANAGE, fn (?string $actor) => app(ReactivateFinancialAccountHandler::class)->handle(new ReactivateFinancialAccount(['x'], $actor))],
        'DeleteFinancialAccount' => [FinancePermissions::CASH_MANAGE, fn (?string $actor) => app(DeleteFinancialAccountHandler::class)->handle(new DeleteFinancialAccount(12345, $actor))],
        'GetFinancialAccount' => [FinancePermissions::CASH_VIEW, fn (?string $actor) => app(GetFinancialAccountHandler::class)->handle(new GetFinancialAccount('not-an-id', '2026-02-30', $actor))],
        'ListFinancialAccounts' => [FinancePermissions::CASH_VIEW, fn (?string $actor) => app(ListFinancialAccountsHandler::class)->handle(new ListFinancialAccounts(['type' => 'Bank', 'zzz' => 1], 0, 'x', null, $actor))],
        'GetTransfer' => [FinancePermissions::CASH_VIEW, fn (?string $actor) => app(GetTransferHandler::class)->handle(new GetTransfer('not-an-id', $actor))],
        'ListTransfers' => [FinancePermissions::CASH_VIEW, fn (?string $actor) => app(ListTransfersHandler::class)->handle(new ListTransfers(['from' => 'nope', 'status' => 'Posted'], 0, 'x', null, $actor))],
        'PostTransfer' => [FinancePermissions::CASH_TRANSFER, fn (?string $actor) => app(PostTransferHandler::class)->handle(new PostTransfer(['status' => 'x', 'amount' => 1.5], $actor))],
        'ReverseTransfer' => [FinancePermissions::CASH_REVERSE, fn (?string $actor) => app(ReverseTransferHandler::class)->handle(new ReverseTransfer(['entry_id' => 'x'], $actor))],
    ];
}

it('answers not_permitted, naming the key, before it validates, reads a table or opens a transaction, for every slice and every kind of caller without the key (AC-70)', function () {
    $world = cashWorld();
    $before = cashState();
    $touched = ['financial_accounts', 'bank_transactions', 'journal_entries', 'journal_lines', 'accounts', 'fiscal_periods', 'fiscal_years', 'number_sequences'];

    foreach (qcpSlices() as $name => [$key, $call]) {
        $others = array_values(array_diff(FinancePermissions::KEYS, [$key]));
        $callers = [
            'nobody' => FinanceSeed::actor('qn'.substr(md5($name), 0, 8)),
            'every other key' => FinanceSeed::actor('qo'.substr(md5($name), 0, 8), ...$others),
            'null actor' => null,
            'not an id' => 'not-a-ulid',
        ];

        foreach ($callers as $kind => $actor) {
            $transactions = 0;
            FinanceSeed::connection()->getEventDispatcher()?->listen(TransactionBeginning::class, function () use (&$transactions): void {
                $transactions++;
            });

            [$statements, $thrown] = cashStatements(fn () => $call($actor));

            Assert::assertInstanceOf(FinanceRefused::class, $thrown, "{$name} / {$kind}");
            Assert::assertSame(FinanceRefusal::NotPermitted, $thrown->reason, "{$name} / {$kind}");
            Assert::assertSame(['permission' => $key], $thrown->context, "{$name} / {$kind}");
            Assert::assertSame(0, $transactions, "{$name} / {$kind}: opened a transaction");

            foreach ($touched as $table) {
                Assert::assertSame([], cashStatementsOn($statements, $table), "{$name} / {$kind}: read {$table}");
            }
        }
    }

    Assert::assertSame($before, cashState());
    unset($world);
});

it('lets the holder of the key past authorization into the validation of the same malformed request, so the control is not a handler that refuses everyone (AC-70)', function () {
    foreach (qcpSlices() as $name => [$key, $call]) {
        $actor = FinanceSeed::actor('qh'.substr(md5($name), 0, 8), $key);

        [, $thrown] = cashStatements(fn () => $call($actor));

        Assert::assertInstanceOf(FinanceRefused::class, $thrown, $name);
        Assert::assertNotSame(FinanceRefusal::NotPermitted, $thrown->reason, $name);
    }
});
