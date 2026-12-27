<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Cash\FinancialAccountWriter;
use Flexipos\Finance\Features\CreateFinancialAccount\CreateFinancialAccount;
use Flexipos\Finance\Features\CreateFinancialAccount\CreateFinancialAccountHandler;
use Flexipos\Finance\Features\UpdateFinancialAccount\UpdateFinancialAccount;
use Flexipos\Finance\Features\UpdateFinancialAccount\UpdateFinancialAccountHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PDOException;
use PHPUnit\Framework\Assert;
use Tests\TestCase;
use Throwable;

/*
|--------------------------------------------------------------------------
| QA T-042 round 2 - the BUG-1 fix, probed from every side a secret can leave by
|--------------------------------------------------------------------------
|
| Round 1 proved the leak in the exception message. This file scans everything
| an exception hands the outside world: its message, its string form, its trace
| string, every link of its previous chain, the SQL and bindings a query
| exception carries, the line the application's exception handler writes to the
| log, and what the handler renders (debug off and on), for a failing write of a
| financial account, of its update, of the opening entry's journal write and of
| the audit write. Sentinels are longer than 15 characters (a trace prints the
| first 15 of a string argument) and are scanned by their first 10.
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

const QCD_CORES = ['SENTACCDEE', 'SENTIBAND', 'SENTSWFTD'];

/**
 * @return array<string, string>
 */
function qcdSecrets(): array
{
    return ['account_no' => 'SENTACCDEEP90817/"x', 'iban' => 'SENTIBANDEEP90817', 'swift' => 'SENTSWFTDP'];
}

/**
 * Everything one throwable and its previous chain say.
 */
function qcdEverything(Throwable $thrown): string
{
    $parts = [];

    for ($link = $thrown; $link !== null; $link = $link->getPrevious()) {
        $parts[] = $link::class;
        $parts[] = $link->getMessage();
        $parts[] = (string) $link;
        $parts[] = $link->getTraceAsString();
        $parts[] = (string) $link->getCode();

        if ($link instanceof QueryException) {
            $parts[] = $link->getSql();
            $parts[] = (string) json_encode($link->getBindings());
        }

        if ($link instanceof PDOException) {
            $parts[] = (string) json_encode($link->errorInfo);
        }
    }

    return implode("\n", $parts);
}

/**
 * What the application's handler logs and renders for the throwable.
 *
 * @return array<string, string>
 */
function qcdHandlerOutput(Throwable $thrown): array
{
    $logged = [];

    Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
        $context = [];

        foreach ($event->context as $key => $value) {
            $context[$key] = $value instanceof Throwable ? qcdEverything($value) : $value;
        }

        $logged[] = $event->message.' '.json_encode($context);
    });

    $handler = app(ExceptionHandler::class);
    $handler->report($thrown);

    $out = ['log' => implode("\n", $logged)];

    foreach ([false, true] as $debug) {
        config(['app.debug' => $debug]);

        $request = Request::create('/finance/accounts', 'POST');
        $request->headers->set('Accept', 'application/json');

        $out['render debug='.($debug ? 'on' : 'off')] = (string) $handler->render($request, $thrown)->getContent();
    }

    config(['app.debug' => false]);

    return $out;
}

/**
 * @param  array<string, string>  $sinks
 */
function qcdAssertClean(array $sinks, string $label): void
{
    foreach ($sinks as $name => $content) {
        foreach (QCD_CORES as $core) {
            Assert::assertStringNotContainsString($core, $content, "{$label}: {$core} is in the {$name}");
        }
    }
}

function qcdTrigger(string $name, string $event, string $table, string $message = 'forced failure'): void
{
    FinanceSeed::connection()->unprepared("CREATE TRIGGER {$name} BEFORE {$event} ON {$table} BEGIN SELECT RAISE(ABORT, '{$message}'); END;");
}

function qcdCaught(callable $call): Throwable
{
    try {
        $call();
    } catch (Throwable $caught) {
        return $caught;
    }

    Assert::fail('The call was expected to fail and succeeded.');
}

it('leaves no secret in the exception, its trace, its chain, the log line or the rendered page of a failing create or update (AC-73, BUG-1)', function () {
    $w = cashWorld();
    $manager = FinanceSeed::actor('qcd-m1', FinancePermissions::CASH_MANAGE);
    $secrets = qcdSecrets();

    $created = app(CreateFinancialAccountHandler::class)->handle(new CreateFinancialAccount([
        'code' => 'BANKA', 'name' => 'Bank', 'type' => 'bank', 'account_id' => $w['bank'],
    ], $manager));

    qcdTrigger('qa_deep_upd', 'UPDATE', 'financial_accounts');
    qcdTrigger('qa_deep_ins', 'INSERT', 'financial_accounts');

    $insert = qcdCaught(fn () => app(CreateFinancialAccountHandler::class)->handle(new CreateFinancialAccount([
        'code' => 'BANKB', 'name' => 'Bank two', 'type' => 'bank', 'account_id' => FinanceSeed::account('1099', ['subtype' => 'bank']),
        'account_no' => $secrets['account_no'], 'iban' => $secrets['iban'], 'swift' => $secrets['swift'],
    ], $manager)));

    $update = qcdCaught(fn () => app(UpdateFinancialAccountHandler::class)->handle(new UpdateFinancialAccount($created->id, [
        'account_no' => $secrets['account_no'], 'iban' => $secrets['iban'], 'swift' => $secrets['swift'], 'bank_name' => 'Renamed bank',
    ], $manager)));

    foreach (['insert' => $insert, 'update' => $update] as $label => $thrown) {
        Assert::assertNull($thrown->getPrevious(), "{$label}: a previous exception is carried");
        Assert::assertStringContainsString('financial_accounts', $thrown->getMessage(), $label);

        qcdAssertClean(['everything' => qcdEverything($thrown)] + qcdHandlerOutput($thrown), $label);
    }
});

it('leaves no secret when the opening entry fails inside a create that carries bank details, or the audit write fails (AC-73, AC-21)', function () {
    $w = cashWorld();
    $poster = FinanceSeed::actor('qcd-m2', FinancePermissions::CASH_MANAGE, FinancePermissions::JOURNAL_POST_MANUAL);
    $secrets = qcdSecrets();
    $state = cashState();

    $body = [
        'code' => 'BANKC', 'name' => 'Bank', 'type' => 'bank', 'account_id' => $w['bank'],
        'account_no' => $secrets['account_no'], 'iban' => $secrets['iban'], 'swift' => $secrets['swift'],
        'opening_balance' => '10', 'opening_date' => '2026-01-15', 'opening_offset_account_id' => $w['equity'],
    ];

    foreach (['journal_entries' => 'qa_deep_je', 'audit_logs' => 'qa_deep_audit'] as $table => $trigger) {
        qcdTrigger($trigger, 'INSERT', $table);

        $thrown = qcdCaught(fn () => app(CreateFinancialAccountHandler::class)->handle(new CreateFinancialAccount(array_merge($body, ['code' => 'B'.$trigger]), $poster)));

        Assert::assertSame($state['accounts'], cashState()['accounts'], "{$table}: the account row was not rolled back");

        qcdAssertClean(['everything' => qcdEverything($thrown)] + qcdHandlerOutput($thrown), $table);

        FinanceSeed::connection()->unprepared("DROP TRIGGER {$trigger}");
    }
});

it('leaves no secret when the audit write of an update that changed bank details fails (AC-73)', function () {
    $w = cashWorld();
    $manager = FinanceSeed::actor('qcd-m3', FinancePermissions::CASH_MANAGE);
    $secrets = qcdSecrets();

    $created = app(CreateFinancialAccountHandler::class)->handle(new CreateFinancialAccount([
        'code' => 'BANKD', 'name' => 'Bank', 'type' => 'bank', 'account_id' => $w['bank'],
    ], $manager));

    qcdTrigger('qa_deep_audit2', 'INSERT', 'audit_logs');

    $thrown = qcdCaught(fn () => app(UpdateFinancialAccountHandler::class)->handle(new UpdateFinancialAccount($created->id, [
        'account_no' => $secrets['account_no'], 'iban' => $secrets['iban'], 'swift' => $secrets['swift'],
    ], $manager)));

    qcdAssertClean(['everything' => qcdEverything($thrown)] + qcdHandlerOutput($thrown), 'audit failure on update');
});

it('still retries once for a deadlock or a lock wait on the write, and not for an ordinary failure, with no secret either way (BUG-1 fix keeps the retry)', function () {
    $w = cashWorld();
    $manager = FinanceSeed::actor('qcd-m4', FinancePermissions::CASH_MANAGE);
    $secrets = qcdSecrets();

    $begins = 0;
    FinanceSeed::connection()->getEventDispatcher()?->listen(TransactionBeginning::class, function () use (&$begins): void {
        $begins++;
    });

    foreach ([
        'deadlock' => ['Deadlock found when trying to get lock; try restarting transaction', 2],
        'lock wait' => ['Lock wait timeout exceeded; try restarting transaction', 2],
        'locked' => ['database is locked', 2],
        'ordinary' => ['forced failure', 1],
    ] as $label => [$message, $attempts]) {
        qcdTrigger('qa_deep_retry', 'INSERT', 'financial_accounts', $message);
        $begins = 0;

        $thrown = qcdCaught(fn () => app(CreateFinancialAccountHandler::class)->handle(new CreateFinancialAccount([
            'code' => 'R'.strtoupper(substr(md5($label), 0, 6)), 'name' => 'Bank', 'type' => 'bank', 'account_id' => FinanceSeed::account('11'.substr((string) crc32($label), 0, 5), ['subtype' => 'bank']),
            'account_no' => $secrets['account_no'], 'iban' => $secrets['iban'], 'swift' => $secrets['swift'],
        ], $manager)));

        Assert::assertSame($attempts, $begins, "{$label}: attempts");
        qcdAssertClean(['everything' => qcdEverything($thrown)] + qcdHandlerOutput($thrown), $label);

        FinanceSeed::connection()->unprepared('DROP TRIGGER qa_deep_retry');
    }

    unset($w);
});

it('raises a duplicate key from the writer as a unique-violation exception with no statement, no bindings and no secret, and the handler still refuses with the holder (AC-31, AC-73)', function () {
    $w = cashWorld();
    $manager = FinanceSeed::actor('qcd-m5', FinancePermissions::CASH_MANAGE);
    $secrets = qcdSecrets();

    $first = app(CreateFinancialAccountHandler::class)->handle(new CreateFinancialAccount([
        'code' => 'BANKE', 'name' => 'Bank', 'type' => 'bank', 'account_id' => $w['bank'],
    ], $manager));

    $row = [
        'id' => strtoupper((string) Str::ulid()), 'code' => 'BANKE', 'name' => 'x', 'type' => 'bank', 'account_id' => $w['bank'], 'branch_id' => null,
        'bank_name' => null, 'branch_name' => null, 'account_no' => $secrets['account_no'], 'iban' => $secrets['iban'], 'swift' => $secrets['swift'],
        'is_active' => true, 'allow_negative' => false, 'notes' => null, 'created_by' => null,
        'created_at' => FinanceSeed::NOW, 'updated_at' => FinanceSeed::NOW, 'deleted_at' => null,
    ];

    $thrown = qcdCaught(fn () => (new FinancialAccountWriter(app(TenantConnection::class)))->insert($row));

    Assert::assertInstanceOf(UniqueConstraintViolationException::class, $thrown);
    Assert::assertSame([], $thrown->getBindings());
    qcdAssertClean(['everything' => qcdEverything($thrown)] + qcdHandlerOutput($thrown), 'duplicate key');

    // The handler path: a rival row wins the index between the checks and the insert.
    $rival = FinanceSeed::account('1098', ['subtype' => 'bank']);

    app()->bind(FinancialAccountWriter::class, fn () => new class(app(TenantConnection::class), $rival) extends FinancialAccountWriter
    {
        public function __construct(TenantConnection $tenant, private readonly string $rivalLedger)
        {
            parent::__construct($tenant);
        }

        public function insert(array $row): void
        {
            if ($row['code'] === 'RACEX') {
                parent::insert(array_merge($row, ['id' => strtoupper((string) Str::ulid()), 'account_id' => $this->rivalLedger, 'account_no' => null, 'iban' => null, 'swift' => null]));
            }

            parent::insert($row);
        }
    });

    $refused = cashRefusal(fn () => app(CreateFinancialAccountHandler::class)->handle(new CreateFinancialAccount([
        'code' => 'RACEX', 'name' => 'Bank', 'type' => 'bank', 'account_id' => FinanceSeed::account('1097', ['subtype' => 'bank']),
        'account_no' => $secrets['account_no'], 'iban' => $secrets['iban'], 'swift' => $secrets['swift'],
    ], $manager)));

    Assert::assertSame('code_in_use', $refused->reason->value);
    qcdAssertClean(['everything' => qcdEverything($refused)], 'handler race refusal');
    Assert::assertSame('BANKE', $first->code);
});
