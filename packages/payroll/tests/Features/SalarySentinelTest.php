<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Salaries\PayLock;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Illuminate\Log\Events\MessageLogged;
use LogicException;
use PDOException;
use Tests\TestCase;
use Throwable;

/*
|--------------------------------------------------------------------------
| T-050 step M4 - salaries stay out (T-048 AC-68, AC-69)
|--------------------------------------------------------------------------
|
| Every salary operation, every refusal of one and a forced database failure on
| both inserts run with a basic of `987654.3210`, an amount of `55555.5555`, a
| percentage of `77.7777` and a sentinel reason. None of them may appear in an
| audit row, a log record, an exception, a refusal or a table other than the two
| salary tables. The run is under the production `zend.exception_ignore_args`
| setting; `PayrollSentinelTest` shows why (the T-048 limit).
*/

uses(TestCase::class);

const SSENT_BASIC = '987654.3210';

const SSENT_AMOUNT = '55555.5555';

const SSENT_PERCENT = '77.7777';

const SSENT_REASON = 'sentinel-salary-reason';

beforeEach(function () {
    PayrollWorld::boot();
});

afterEach(function () {
    PayrollWorld::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * Each sentinel as written, without trailing zeros, and as each run of five digits of it (the point kept inside).
 *
 * @return list<string>
 */
function ssentNeedles(): array
{
    $needles = [SSENT_REASON];

    foreach ([SSENT_BASIC, SSENT_AMOUNT, SSENT_PERCENT] as $figure) {
        array_push($needles, $figure, rtrim(rtrim($figure, '0'), '.'));

        for ($start = 0; $start < strlen($figure); $start++) {
            for ($length = 5; $start + $length <= strlen($figure); $length++) {
                $window = substr($figure, $start, $length);

                if (strlen(str_replace('.', '', $window)) === 5) {
                    $needles[] = $window;

                    break;
                }
            }
        }
    }

    return array_values(array_unique($needles));
}

/**
 * @return list<string> the needles found in a text
 */
function ssentFindings(string $text): array
{
    return array_values(array_filter(ssentNeedles(), static fn (string $needle): bool => str_contains($text, $needle)));
}

/**
 * Everything a thrown exception shows a reader, its whole chain included.
 */
function ssentException(Throwable $failure): string
{
    $text = '';

    for ($e = $failure; $e !== null; $e = $e->getPrevious()) {
        $text .= $e->getMessage()."\n".$e->__toString()."\n".$e->getTraceAsString()."\n".json_encode($e instanceof PDOException ? $e->errorInfo : null)."\n";

        if ($e instanceof PayrollRefused) {
            $text .= (string) $e->field."\n".json_encode($e->context)."\n";
        }
    }

    return $text;
}

it('keeps every salary figure and reason out of audit rows, logs, exceptions, refusals and every other table (AC-68, AC-69)', function () {
    $previous = ini_set('zend.exception_ignore_args', '1');
    $logged = [];
    app('events')->listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->level.' '.$event->message.' '.json_encode($event->context);
    });

    $actor = PayrollWorld::everything();
    $reader = PayrollWorld::salaryReader();
    $employee = PayrollSeed::employee('ssent-one');
    $none = PayrollSeed::employee('ssent-none');
    $meal = PayrollSeed::component('MEAL');
    $epf = PayrollSeed::component('EPF', ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false]);
    $inactive = PayrollSeed::structure('OFFSTRUCT', ['is_active' => false]);
    $refusals = [];
    $codes = [];
    $thrown = [];

    $record = static function (callable $call) use (&$refusals, &$thrown, &$codes): void {
        try {
            $call();
        } catch (PayrollRefused $e) {
            $codes[] = $e->reason->value;
            $refusals[] = ssentException($e);
        } catch (Throwable $e) {
            $thrown[] = ssentException($e);
        }
    };

    $assignment = static fn (array $more = []): array => PayrollOps::assignmentBody($employee, ['basic_salary' => SSENT_BASIC, 'reason' => SSENT_REASON, ...$more]);
    $override = static fn (string $component, array $more): array => PayrollOps::overrideBody($employee, $component, ['reason' => SSENT_REASON, ...$more]);
    $stored = $assignment(['effective_from' => '2026-07-01']);

    // The successful writes and the four reads.
    $record(fn () => PayrollOps::assignSalary($stored, $actor));
    $record(fn () => PayrollOps::setOverride($override($meal, ['amount' => SSENT_AMOUNT]), $actor));
    $record(fn () => PayrollOps::setOverride($override($epf, ['percent' => SSENT_PERCENT]), $actor));
    $record(fn () => PayrollOps::listAssignments(['employee_id' => $employee], null, null, $reader));
    $record(fn () => PayrollOps::listOverrides(['employee_id' => $employee], null, null, $reader));
    $record(fn () => PayrollOps::getInForce(['employee_id' => $employee, 'date' => '2026-10-15'], $reader));
    $record(fn () => PayrollOps::calculate(['employee_id' => $employee, 'date' => '2026-10-15'], $reader));
    $successful = count($refusals) + count($thrown);

    // Refusals whose requests carry the sentinels.
    $record(fn () => PayrollOps::assignSalary(PayrollOps::assignmentBody(PayrollOps::ulid(), ['basic_salary' => SSENT_BASIC, 'reason' => SSENT_REASON]), $actor));
    $record(fn () => PayrollOps::assignSalary($assignment(['salary_structure_id' => $inactive]), $actor));
    $record(fn () => PayrollOps::assignSalary([...$assignment(), 'employee_id' => $actor], $actor));
    $record(fn () => PayrollOps::assignSalary($assignment(['effective_from' => '2026-01-01']), $actor));
    $record(fn () => PayrollOps::assignSalary($assignment(), $actor));
    $unbound = app(PayLock::class);
    app()->instance(PayLock::class, new class implements PayLock
    {
        public function isLocked(string $employeeId, string $date): bool
        {
            return true;
        }
    });
    $record(fn () => PayrollOps::assignSalary($assignment(['effective_from' => '2026-12-01']), $actor));
    $record(fn () => PayrollOps::setOverride($override($meal, ['effective_from' => '2026-12-01', 'amount' => SSENT_AMOUNT]), $actor));
    app()->instance(PayLock::class, $unbound);
    $record(fn () => PayrollOps::calculate(['employee_id' => $none, 'date' => '2026-10-15', SSENT_REASON => SSENT_BASIC], $reader));
    $record(fn () => PayrollOps::calculate(['employee_id' => $none, 'date' => '2026-10-15'], $reader));
    $record(fn () => PayrollOps::getInForce(['employee_id' => $employee, 'date' => SSENT_BASIC], $reader));
    $record(fn () => PayrollOps::assignSalary($assignment(['basic_salary' => SSENT_BASIC.'1']), $actor));
    $record(fn () => PayrollOps::assignSalary($assignment(['reason' => str_repeat(SSENT_REASON, 40)]), $actor));
    $record(fn () => PayrollOps::assignSalary([...$assignment(), SSENT_REASON => SSENT_BASIC], $actor));
    $record(fn () => PayrollOps::assignSalary([...$stored, 'basic_salary' => '1'], $actor));
    $record(fn () => PayrollOps::setOverride($override($meal, ['amount' => SSENT_AMOUNT.'1']), $actor));
    $record(fn () => PayrollOps::setOverride($override($epf, ['percent' => '1'.SSENT_PERCENT]), $actor));
    $record(fn () => PayrollOps::setOverride($override($meal, ['percent' => SSENT_PERCENT]), $actor));
    $record(fn () => PayrollOps::setOverride($override($meal, ['amount' => SSENT_AMOUNT]), $actor));
    $record(fn () => PayrollOps::setOverride($override($meal, ['amount' => SSENT_AMOUNT]), $reader));
    $record(fn () => PayrollOps::listAssignments(['employee_id' => $employee], 0, null, $reader));
    $record(fn () => PayrollOps::listOverrides(['employee_id' => $employee], null, SSENT_AMOUNT, $reader));

    // A figure beyond the column: the refusal is raised over stored salary rows.
    $big = PayrollSeed::structure('BIG');
    PayrollSeed::line($big, PayrollSeed::component('BIGLINE'), ['amount' => '1']);
    $huge = PayrollSeed::employee('ssent-huge');
    PayrollSeed::assignment($huge, ['salary_structure_id' => $big, 'basic_salary' => '99999999999999', 'reason' => SSENT_REASON]);
    $record(fn () => PayrollOps::calculate(['employee_id' => $huge, 'date' => '2026-10-15'], $reader));

    // A forced database failure on both inserts: the bound values are the sentinels, and so is the driver's message.
    PayrollSeed::connection()->unprepared("create trigger ssent_assignments before insert on employee_salary_assignments begin select raise(abort, 'DRIVER ".SSENT_BASIC."'); end");
    PayrollSeed::connection()->unprepared("create trigger ssent_overrides before insert on employee_salary_components begin select raise(abort, 'DRIVER ".SSENT_AMOUNT."'); end");
    $record(fn () => PayrollOps::assignSalary($assignment(['effective_from' => '2026-12-01', 'basic_salary' => SSENT_AMOUNT]), $actor));
    $record(fn () => PayrollOps::setOverride($override($meal, ['effective_from' => '2026-12-01', 'amount' => SSENT_BASIC]), $actor));
    ini_set('zend.exception_ignore_args', $previous === false ? '0' : $previous);

    $tables = [];
    $rows = 0;

    foreach (PayrollSeed::connection()->select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%' order by name") as $table) {
        $name = (string) $table->name;

        if (in_array($name, ['employee_salary_assignments', 'employee_salary_components', 'migrations'], true)) {
            continue;
        }

        $found = PayrollSeed::connection()->table($name)->get()->all();
        $rows += count($found);
        $tables[] = (string) json_encode($found);
    }

    $corpus = [
        'audit rows' => (string) json_encode(PayrollSeed::rows('audit_logs')),
        'log records' => implode("\n", $logged),
        'thrown exceptions' => implode("\n", $thrown),
        'refusals' => implode("\n", $refusals),
        'other tables' => implode("\n", $tables),
    ];
    $counts = ['audit rows' => PayrollSeed::count('audit_logs'), 'log records' => count($logged), 'thrown exceptions' => count($thrown), 'refusals' => count($refusals), 'other table rows' => $rows];

    fwrite(STDOUT, "\nsalary sentinel sweep examined: ".json_encode($counts).' codes: '.implode(',', array_unique($codes))."\n");

    foreach ($corpus as $label => $text) {
        expect(ssentFindings($text))->toBe([], $label.' leaked');
    }

    expect($successful)->toBe(0)
        ->and($counts['audit rows'])->toBeGreaterThanOrEqual(3)
        ->and($counts['thrown exceptions'])->toBe(2)
        ->and($counts['refusals'])->toBeGreaterThan(18)
        ->and($counts['other table rows'])->toBeGreaterThan(5)
        ->and(array_values(array_diff([
            'employee_not_found', 'structure_inactive', 'self_change_not_allowed', 'backdated_before_latest', 'no_change', 'day_locked', 'no_salary_in_force',
            'amount_too_large', 'invalid_date', 'unknown_field', 'validation', 'idempotency_conflict', 'page_size_invalid', 'cursor_invalid',
        ], $codes)))->toBe([]);

    // The figures really were stored where they may live.
    expect((float) PayrollSeed::connection()->table('employee_salary_assignments')->value('basic_salary'))->toBe(987654.321)
        ->and(PayrollSeed::connection()->table('employee_salary_components')->pluck('reason')->all())->toBe([SSENT_REASON, SSENT_REASON]);
});

it('reports a figure in a refusal context, an audit after or a log line (controls)', function () {
    expect(fn () => PayrollRefused::because(PayrollRefusal::InUse, 'x', null, ['basic_salary' => SSENT_BASIC]))->toThrow(LogicException::class)
        ->and(ssentFindings((string) json_encode(['after' => ['amount' => SSENT_AMOUNT]])))->toContain(SSENT_AMOUNT)
        ->and(ssentFindings('local.ERROR salary write failed: '.SSENT_REASON))->toBe([SSENT_REASON])
        ->and(ssentFindings('paid 987654.321'))->toContain('987654.321')
        ->and(ssentFindings('paid 98765 only'))->toContain('98765')
        ->and(ssentFindings('reference 12345'))->toBe([]);
});
