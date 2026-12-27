<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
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
| T-048 step G3 - sensitive values stay out (AC-68, AC-69 definitions half;
| plan Ruling 10 item 6)
|--------------------------------------------------------------------------
|
| Structure lines carry the amount `55555.5555` and the percentage `77.7777`, and a
| structure the description `sentinel-structure-description`. Every operation, a
| set of refusals that carry them in their own bodies and a forced database
| failure on the structure and line inserts run (all 11 writer statements are
| forced to fail in `PayrollWriteFailureTest`); the test then looks in every audit row,
| every captured log record, every thrown exception (message, string form, trace,
| previous chain, error info), every refusal (message, field, context) and every
| table that is not allowed to hold them. It looks for each sentinel as the
| string, as the number without trailing zeros, with them to four places, and as
| each five-digit substring, and it prints what it examined.
*/

uses(TestCase::class);

const PSENT_AMOUNT = '55555.5555';

const PSENT_PERCENT = '77.7777';

const PSENT_DESCRIPTION = 'sentinel-structure-description';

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
 * Every spelling of the sentinels to look for.
 *
 * @return list<string>
 */
function psentNeedles(): array
{
    return [PSENT_AMOUNT, '55555.5555', PSENT_PERCENT, '77.7777', PSENT_DESCRIPTION, '55555', '77777', '5555.5', '777.77', '7777.7'];
}

/**
 * The needles found in a text.
 *
 * @return list<string>
 */
function psentFindings(string $text): array
{
    return array_values(array_filter(psentNeedles(), static fn (string $needle): bool => str_contains($text, $needle)));
}

/**
 * Everything a thrown exception shows a reader.
 */
function psentException(Throwable $failure): string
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

/**
 * Run the whole scenario, capturing everything a reader could see.
 *
 * @return array{corpus: array<string, string>, examined: array<string, int>}
 */
function psentRun(): array
{
    // A production php.ini sets zend.exception_ignore_args = On, so a trace carries no frame arguments. The default
    // without an ini file is Off, and a trace then shows the arguments of every frame, a refusal's submitted value
    // among them; the sweep runs under the production setting (and the next test shows why that matters).
    $previous = ini_set('zend.exception_ignore_args', '1');

    $logged = [];
    app('events')->listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->level.' '.$event->message.' '.json_encode($event->context);
    });

    $actor = PayrollWorld::definer();
    $reader = PayrollWorld::reader();
    $thrown = [];
    $refusals = [];

    $record = static function (callable $call) use (&$thrown, &$refusals): mixed {
        try {
            return $call();
        } catch (PayrollRefused $e) {
            $refusals[] = psentException($e);
        } catch (Throwable $e) {
            $thrown[] = psentException($e);
        }

        return null;
    };

    $meal = $record(fn () => PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'MEAL']), $actor))->view->componentId;
    $epf = $record(fn () => PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'EPF', 'kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false]), $actor))->view->componentId;
    $structure = PayrollOps::ulid();
    $record(fn () => PayrollOps::createStructure(PayrollOps::structureBody(['structure_id' => $structure, 'code' => 'OFFICE', 'description' => PSENT_DESCRIPTION]), $actor));
    $record(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $meal, 'amount' => PSENT_AMOUNT], ['component_id' => $epf, 'percent' => PSENT_PERCENT]]], $actor));
    $record(fn () => PayrollOps::updateStructure($structure, ['description' => PSENT_DESCRIPTION.' two', 'name' => 'Renamed'], $actor));
    $record(fn () => PayrollOps::cloneStructure(['structure_id' => PayrollOps::ulid(), 'source_structure_id' => $structure, 'code' => 'COPY', 'name' => 'Copy', 'description' => PSENT_DESCRIPTION], $actor));
    $record(fn () => PayrollOps::getStructure($structure, $reader));
    $record(fn () => PayrollOps::listStructures(['q' => 'office'], null, null, null, $reader));

    // Refusals whose own bodies carry the sentinels.
    $record(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $meal, 'amount' => '55555.55555']]], $actor));
    $record(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $epf, 'percent' => '177.7777']]], $actor));
    $record(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $meal, 'percent' => PSENT_PERCENT]]], $actor));
    $record(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $meal, 'amount' => PSENT_AMOUNT, PSENT_DESCRIPTION => PSENT_AMOUNT]]], $actor));
    $record(fn () => PayrollOps::createStructure(PayrollOps::structureBody(['description' => str_repeat(PSENT_DESCRIPTION, 20)]), $actor));
    $record(fn () => PayrollOps::createStructure(PayrollOps::structureBody(['code' => 'OFFICE', 'description' => PSENT_DESCRIPTION]), $actor));
    $record(fn () => PayrollOps::updateStructure($structure, ['code' => PSENT_DESCRIPTION], $actor));
    $record(fn () => PayrollOps::createStructure(PayrollOps::structureBody(['description' => PSENT_DESCRIPTION]), $reader));
    $record(fn () => PayrollOps::deleteStructure($structure, $actor));

    // A forced database failure on the structure and line inserts: the bound values are the sentinels.
    PayrollSeed::connection()->unprepared("create trigger psent_lines before insert on salary_structure_components begin select raise(abort, 'DRIVER ".PSENT_AMOUNT."'); end");
    PayrollSeed::connection()->unprepared("create trigger psent_structures before insert on salary_structures begin select raise(abort, 'DRIVER ".PSENT_DESCRIPTION."'); end");

    $other = PayrollOps::ulid();
    $record(fn () => PayrollOps::createStructure(PayrollOps::structureBody(['structure_id' => $other, 'code' => 'FAIL1', 'description' => PSENT_DESCRIPTION]), $actor));
    $record(fn () => PayrollOps::cloneStructure(['structure_id' => PayrollOps::ulid(), 'source_structure_id' => $structure, 'code' => 'FAIL2', 'name' => 'x', 'description' => PSENT_DESCRIPTION], $actor));
    PayrollSeed::connection()->unprepared('drop trigger psent_structures');
    $fresh = PayrollOps::ulid();
    $record(fn () => PayrollOps::createStructure(PayrollOps::structureBody(['structure_id' => $fresh, 'code' => 'FAIL3']), $actor));
    $record(fn () => PayrollOps::replaceLines(['structure_id' => $fresh, 'lines' => [['component_id' => $meal, 'amount' => PSENT_AMOUNT]]], $actor));

    // What the tables hold outside the two places the figures may live.
    $tables = [];
    $examined = [];

    foreach (PayrollSeed::connection()->select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%' order by name") as $table) {
        $name = (string) $table->name;

        if (in_array($name, ['salary_structure_components', 'migrations'], true)) {
            continue;
        }

        $rows = PayrollSeed::connection()->table($name)->get()->map(static fn ($row): array => (array) $row)->all();

        if ($name === 'salary_structures') {
            // The description is stored here and nowhere else: every other column must be free of it.
            $rows = array_map(static function (array $row): array {
                unset($row['description']);

                return $row;
            }, $rows);
        }

        $tables[$name] = (string) json_encode($rows);
        $examined['table '.$name] = count($rows);
    }

    ini_set('zend.exception_ignore_args', $previous === false ? '0' : $previous);

    $corpus = [
        'log records' => implode("\n", $logged),
        'thrown exceptions' => implode("\n", $thrown),
        'refusals' => implode("\n", $refusals),
        'audit rows' => (string) json_encode(PayrollSeed::rows('audit_logs')),
        'other tables' => implode("\n", $tables),
    ];

    return ['corpus' => $corpus, 'examined' => [...$examined, 'log records' => count($logged), 'thrown exceptions' => count($thrown), 'refusals' => count($refusals), 'audit rows' => PayrollSeed::count('audit_logs')]];
}

it('keeps every sentinel out of audit rows, logs, exceptions, refusals and every table that may not hold it (AC-68, AC-69)', function () {
    $run = psentRun();

    foreach ($run['corpus'] as $label => $text) {
        expect(psentFindings($text))->toBe([], $label.' leaked');
    }

    fwrite(STDOUT, "\nsentinel sweep examined: ".json_encode(array_filter($run['examined'], static fn (int $n, string $k): bool => ! str_starts_with($k, 'table ') || $n > 0, ARRAY_FILTER_USE_BOTH))."\n");

    // Each channel was non-empty: an empty corpus would pass for the wrong reason.
    expect($run['examined']['refusals'])->toBeGreaterThan(8)
        ->and($run['examined']['thrown exceptions'])->toBeGreaterThanOrEqual(2)
        ->and($run['examined']['audit rows'])->toBeGreaterThan(5)
        ->and(strlen($run['corpus']['refusals']))->toBeGreaterThan(0)
        ->and(strlen($run['corpus']['thrown exceptions']))->toBeGreaterThan(0)
        ->and(strlen($run['corpus']['other tables']))->toBeGreaterThan(0);

    // The scenario really stored the sentinels where they are allowed to live.
    expect((float) PayrollSeed::connection()->table('salary_structure_components')->where('percent', '>', 0)->value('percent'))->toBe(77.7777)
        ->and(PayrollSeed::connection()->table('salary_structures')->where('code', 'OFFICE')->value('description'))->toContain(PSENT_DESCRIPTION);
});

it('refuses to build a refusal context that carries a figure, and a scan reports a figure in an audit after or a log line (controls)', function () {
    // Control 1: the fence refuses the amount, the percent and the description.
    foreach ([['lines' => PSENT_AMOUNT], ['overrides' => PSENT_PERCENT], ['holder_id' => PSENT_DESCRIPTION], ['basic_salary' => 5]] as $context) {
        expect(fn () => PayrollRefused::because(PayrollRefusal::InUse, 'x', null, $context))->toThrow(LogicException::class);
    }

    // Control 2: an audit `after` carrying the percent is reported by the scan.
    $auditCorpus = (string) json_encode(['after' => ['code' => 'X', 'percent' => PSENT_PERCENT]]);

    expect(psentFindings($auditCorpus))->toContain(PSENT_PERCENT);

    // Control 3: a log line carrying the description, and one carrying the amount without its trailing zeros.
    expect(psentFindings('error creating structure '.PSENT_DESCRIPTION))->toContain(PSENT_DESCRIPTION)
        ->and(psentFindings('basic 55555.5'))->toBe(['55555', '5555.5'])
        ->and(psentFindings('reference 12345'))->toBe([])
        ->and(psentFindings('amount 777.77'))->toContain('777.77');
});

it('shows why the sweep runs under the production exception setting: with frame arguments on, a trace carries a submitted value (limit)', function () {
    $previous = ini_set('zend.exception_ignore_args', '0');

    try {
        PayrollOps::replaceLines(['structure_id' => PayrollOps::ulid(), 'lines' => [['component_id' => PayrollOps::ulid(), 'amount' => '55555.55555']]], PayrollWorld::definer());
        $trace = '';
    } catch (PayrollRefused $e) {
        $trace = $e->getTraceAsString();
    } finally {
        ini_set('zend.exception_ignore_args', $previous === false ? '0' : $previous);
    }

    expect(psentFindings($trace))->not->toBe([]);

    ini_set('zend.exception_ignore_args', '1');

    try {
        PayrollOps::replaceLines(['structure_id' => PayrollOps::ulid(), 'lines' => [['component_id' => PayrollOps::ulid(), 'amount' => '55555.55555']]], PayrollWorld::definer());
        $trace = '';
    } catch (PayrollRefused $e) {
        $trace = $e->getTraceAsString();
    } finally {
        ini_set('zend.exception_ignore_args', $previous === false ? '0' : $previous);
    }

    expect($trace)->not->toBe('')
        ->and(psentFindings($trace))->toBe([]);
});

it('reads the field and the context of every refusal in an exception chain, not only the outermost one (S-2)', function () {
    $inner = PayrollRefused::because(PayrollRefusal::UnknownField, 'x', PSENT_DESCRIPTION);
    $outer = new \RuntimeException('wrapped', 0, $inner);

    expect(psentFindings(psentException($outer)))->toContain(PSENT_DESCRIPTION);
});
