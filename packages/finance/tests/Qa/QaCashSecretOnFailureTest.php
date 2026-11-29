<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Features\CreateFinancialAccount\CreateFinancialAccount;
use Flexipos\Finance\Features\CreateFinancialAccount\CreateFinancialAccountHandler;
use Flexipos\Finance\Features\UpdateFinancialAccount\UpdateFinancialAccount;
use Flexipos\Finance\Features\UpdateFinancialAccount\UpdateFinancialAccountHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use PHPUnit\Framework\Assert;
use Tests\TestCase;
use Throwable;

/*
|--------------------------------------------------------------------------
| QA T-042 - AC-73 on a failing database: no secret in any error message
|--------------------------------------------------------------------------
|
| AC-73: "no log line or error message of this task contains" the account
| number, the IBAN or the SWIFT code. The slices keep them out of audit rows,
| refusals and logs, but a database failure on the write itself (a deadlock
| that survives the one retry, a lock wait timeout, a dropped connection) is
| raised by the framework as a QueryException whose message embeds the whole
| statement WITH its bindings. That message reaches the application log through
| the exception handler.
|
| The failure is forced here with a trigger that aborts the write, the only way
| to make the stand-in fail on a well-formed statement.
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
 * Every message in the chain of a throwable, joined.
 */
function qcfMessages(Throwable $thrown): string
{
    $messages = [];

    for ($link = $thrown; $link !== null; $link = $link->getPrevious()) {
        $messages[] = $link->getMessage();
    }

    return implode("\n", $messages);
}

it('keeps the account number, the IBAN and the SWIFT code out of the error a failing insert raises (AC-73)', function () {
    $w = cashWorld();
    $manager = FinanceSeed::actor('qcf-create', FinancePermissions::CASH_MANAGE);

    FinanceSeed::connection()->unprepared("CREATE TRIGGER qa_fail_insert BEFORE INSERT ON financial_accounts BEGIN SELECT RAISE(ABORT, 'forced failure'); END;");

    $thrown = null;

    try {
        app(CreateFinancialAccountHandler::class)->handle(new CreateFinancialAccount([
            'code' => 'BANKX', 'name' => 'Bank', 'type' => 'bank', 'account_id' => $w['bank'],
            'account_no' => 'SENTACCFAIL7711', 'iban' => 'SENTIBANFAIL8822', 'swift' => 'SENTSWFTFL',
        ], $manager));
    } catch (Throwable $caught) {
        $thrown = $caught;
    }

    Assert::assertNotNull($thrown, 'The forced failure must reach the caller.');

    $messages = qcfMessages($thrown);

    foreach (['SENTACCFAIL7711', 'SENTIBANFAIL8822', 'SENTSWFTFL'] as $secret) {
        Assert::assertStringNotContainsString($secret, $messages, "{$secret} is in the error message of a failed create");
    }
});

it('keeps the account number, the IBAN and the SWIFT code out of the error a failing update raises (AC-73)', function () {
    $w = cashWorld();
    $manager = FinanceSeed::actor('qcf-update', FinancePermissions::CASH_MANAGE);

    $created = app(CreateFinancialAccountHandler::class)->handle(new CreateFinancialAccount([
        'code' => 'BANKY', 'name' => 'Bank', 'type' => 'bank', 'account_id' => $w['bank'],
    ], $manager));

    FinanceSeed::connection()->unprepared("CREATE TRIGGER qa_fail_update BEFORE UPDATE ON financial_accounts BEGIN SELECT RAISE(ABORT, 'forced failure'); END;");

    $thrown = null;

    try {
        app(UpdateFinancialAccountHandler::class)->handle(new UpdateFinancialAccount($created->id, [
            'account_no' => 'SENTACCFAIL9933', 'iban' => 'SENTIBANFAIL4455', 'swift' => 'SENTSWFTUP',
        ], $manager));
    } catch (Throwable $caught) {
        $thrown = $caught;
    }

    Assert::assertNotNull($thrown, 'The forced failure must reach the caller.');

    $messages = qcfMessages($thrown);

    foreach (['SENTACCFAIL9933', 'SENTIBANFAIL4455', 'SENTSWFTUP'] as $secret) {
        Assert::assertStringNotContainsString($secret, $messages, "{$secret} is in the error message of a failed update");
    }
});
