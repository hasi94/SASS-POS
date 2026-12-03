<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-048 - hostile input through the real handlers (conventions, AC-10 to
| AC-13, AC-18, AC-19, AC-21, AC-64, AC-70, AC-71).
|--------------------------------------------------------------------------
|
| Every row sends one hostile request and asserts the exact refusal, the exact
| field, that none of the submitted text came back in the message, and that
| the five tables and the audit table are row for row what they were.
*/

uses(TestCase::class);

beforeEach(function () {
    PayrollWorld::boot();
});

afterEach(function () {
    PayrollWorld::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

const QA48_MARK = 'QAMARK-7731';

/**
 * Run a call that must be refused: returns [reason, field] after checking the message does not echo the marker.
 *
 * @return array{0: string, 1: ?string}|string
 */
function qa48Refused(callable $call): array|string
{
    try {
        $call();
    } catch (PayrollRefused $e) {
        if (str_contains($e->getMessage(), QA48_MARK) || str_contains((string) $e->field, QA48_MARK)) {
            return 'ECHOED THE SUBMITTED TEXT: '.$e->getMessage();
        }

        return [$e->reason->value, $e->field];
    }

    return 'NOT REFUSED';
}

it('refuses every hostile field of a component create with the exact reason and field, echoing nothing, writing nothing (AC-10 to AC-13, conventions)', function () {
    $actor = PayrollWorld::definer();
    $valid = PayrollOps::ulid();

    $rows = [];

    foreach ([' ABC', 'ABC ', "AB\nC", "ABC\n", "AB\0C", 'A B', '.AB', '-AB', '', str_repeat('A', 21), 'ÄBC', 'ＡＢＣ', 123, null, ['A'], true, "ABC\t", "\u{00A0}ABC", 'AB%', 'A/B', 'A_B', 'A'.QA48_MARK.'!', QA48_MARK.str_repeat('X', 30), 1.5, "\u{FEFF}ABC", 'ABC'."\u{200B}"] as $i => $code) {
        $rows['code #'.$i] = [['code' => $code], 'invalid_code', 'code'];
    }

    foreach (['', '   ', "\u{00A0}\u{2003}", "a\0b", "a\x07b", "a\tb", "a\nb", "\x7f", "\u{0085}", "\xff\xfe", str_repeat('a', 151), str_repeat('é', 151), str_repeat('😀', 151), 123, true, ['x'], null, 1.5, QA48_MARK."\0", "\x1b[31m".QA48_MARK] as $i => $name) {
        $rows['name #'.$i] = [['name' => $name], 'validation', 'name'];
    }

    foreach (['true', 'false', 1, 0, '1', '0', null, [], 'yes', 1.0] as $i => $flag) {
        $rows['is_taxable #'.$i] = [['is_taxable' => $flag], 'validation', 'is_taxable'];
    }

    foreach (['Earning', 'EARNING', ' earning', 'earning ', '', null, 1, ['earning'], 'employer_contribution', 'informational', QA48_MARK] as $i => $kind) {
        $rows['kind #'.$i] = [['kind' => $kind], 'validation', 'kind'];
    }

    foreach (['Fixed', 'FIXED', ' fixed', '', null, 0, ['fixed'], 'percent', 'percent_of_net', 'formula', 'per_day', 'per_hour', 'from_attendance', 'from_commission', 'manual', QA48_MARK] as $i => $calculation) {
        $rows['calculation #'.$i] = [['calculation' => $calculation], 'validation', 'calculation'];
    }

    foreach (['', str_repeat('0', 25), str_repeat('0', 27), strtoupper(PayrollOps::ulid())."\n", "\n".PayrollOps::ulid(), ' '.PayrollOps::ulid(), '8'.substr(PayrollOps::ulid(), 1), 'ZZZZZZZZZZZZZZZZZZZZZZZZZZ', substr(PayrollOps::ulid(), 0, 25).'U', substr(PayrollOps::ulid(), 0, 25).'I', substr(PayrollOps::ulid(), 0, 25).'L', substr(PayrollOps::ulid(), 0, 25).'O', null, 123, [], true, QA48_MARK, str_repeat('0', 100000)] as $i => $id) {
        $rows['component_id #'.$i] = [['component_id' => $id], 'validation', 'component_id'];
    }

    expect($rows)->not->toBe([]);

    $before = PayrollWorld::snapshot();
    $failures = [];

    foreach ($rows as $label => [$override, $reason, $field]) {
        $body = PayrollOps::componentBody(['component_id' => $valid]);
        $result = qa48Refused(fn () => PayrollOps::createComponent([...$body, ...$override], $actor));

        if ($result !== [$reason, $field]) {
            $failures[$label] = $result;
        }
    }

    fwrite(STDOUT, sprintf("\nQA hostile component create: %d hostile requests examined\n", count($rows)));

    expect($failures)->toBe([])
        ->and(PayrollWorld::snapshot())->toBe($before);
});

it('accepts the legal edges: 150 characters counted as characters, 20-character codes, folded case, trimmed text (conventions)', function () {
    $actor = PayrollWorld::definer();

    $edge = PayrollOps::createComponent(PayrollOps::componentBody([
        'code' => strtolower('a'.str_repeat('b-.', 6).'z'),
        'name' => '  '.str_repeat('é', 150).' ',
    ]), $actor)->view;

    expect($edge->code)->toBe('AB-.B-.B-.B-.B-.B-.Z')
        ->and(strlen($edge->code))->toBe(20)
        ->and(mb_strlen($edge->name))->toBe(150);

    $emoji = PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'EMOJI', 'name' => str_repeat('😀', 150)]), $actor)->view;

    expect(mb_strlen($emoji->name))->toBe(150);

    $inner = PayrollOps::createComponent(PayrollOps::componentBody(['code' => '0LEAD', 'name' => "\u{00A0}\u{2003}Inner   spaces\u{3000}"]), $actor)->view;

    expect($inner->name)->toBe('Inner   spaces');

    $lower = PayrollOps::createComponent(PayrollOps::componentBody(['component_id' => strtolower(PayrollOps::ulid()), 'code' => 'low']), $actor)->view;

    expect($lower->componentId)->toBe(strtoupper($lower->componentId))
        ->and($lower->code)->toBe('LOW');
});

it('names every offending key of an unknown-field refusal without echoing a hostile key name, and judges it before the field values (AC-71)', function () {
    $actor = PayrollWorld::definer();
    $before = PayrollWorld::snapshot();

    $body = PayrollOps::componentBody(['code' => 'bad code']);
    $body += [0 => 'x', 'a b' => 1, "k\n" => 2, str_repeat('k', 100) => 3, 'percent' => '8', 'amount' => '1', QA48_MARK.'!' => 5];

    try {
        PayrollOps::createComponent($body, $actor);
        $outcome = 'NOT REFUSED';
    } catch (PayrollRefused $e) {
        $outcome = [$e->reason->value, $e->field, $e->getMessage(), $e->context];
    }

    expect($outcome)->toBe([
        'unknown_field',
        '(invalid field name)',
        'These fields are not accepted here: (invalid field name), (invalid field name), (invalid field name), (invalid field name), percent, amount, (invalid field name).',
        [],
    ])->and(PayrollWorld::snapshot())->toBe($before);
});

it('refuses the hostile description and name of a structure create, update and clone, and stores a blank description as null (AC-18, AC-19, AC-23)', function () {
    $actor = PayrollWorld::definer();
    $source = PayrollSeed::structure('SOURCE');
    $before = PayrollWorld::snapshot();
    $failures = [];

    $hostile = [str_repeat('d', 501), str_repeat('é', 501), "a\0b", "a\tb", "a\nb", "\xff", 5, true, ['x'], 1.5, QA48_MARK."\x07"];

    foreach ($hostile as $i => $description) {
        foreach ([
            'create' => fn () => PayrollOps::createStructure(PayrollOps::structureBody(['description' => $description]), $actor),
            'clone' => fn () => PayrollOps::cloneStructure([...PayrollOps::structureBody(['code' => 'CLONED', 'description' => $description]), 'source_structure_id' => $source], $actor),
            'update' => fn () => PayrollOps::updateStructure($source, ['description' => $description], $actor),
        ] as $name => $call) {
            $result = qa48Refused($call);

            if ($result !== ['validation', 'description']) {
                $failures[$name.' description #'.$i] = $result;
            }
        }
    }

    foreach (['', '   ', "\u{00A0}", null, "\u{3000}\u{2003}"] as $i => $name) {
        foreach ([
            'create' => fn () => PayrollOps::createStructure(PayrollOps::structureBody(['name' => $name]), $actor),
            'clone' => fn () => PayrollOps::cloneStructure([...PayrollOps::structureBody(['code' => 'CLONED', 'name' => $name]), 'source_structure_id' => $source], $actor),
            'update' => fn () => PayrollOps::updateStructure($source, ['name' => $name], $actor),
        ] as $kind => $call) {
            $result = qa48Refused($call);

            if ($result !== ['validation', 'name']) {
                $failures[$kind.' name #'.$i] = $result;
            }
        }
    }

    expect($failures)->toBe([])
        ->and(PayrollWorld::snapshot())->toBe($before);

    foreach (['', '   ', "\u{00A0}\u{2003}", null] as $blank) {
        $made = PayrollOps::createStructure(PayrollOps::structureBody(['code' => 'B'.bin2hex(random_bytes(4)), 'description' => $blank]), $actor)->view;

        expect($made->description)->toBeNull();
    }

    PayrollOps::updateStructure($source, ['description' => '  kept  '], $actor);
    expect(PayrollOps::getStructure($source, PayrollWorld::reader())->description)->toBe('kept');

    $cleared = PayrollOps::updateStructure($source, ['description' => "\u{00A0}"], $actor);
    expect($cleared->description)->toBeNull();
});

it('judges the update body in order: code, is_active, unknown, empty, then each value, and a malformed id before all of them (AC-15, AC-19)', function () {
    $actor = PayrollWorld::definer();
    $component = PayrollSeed::component('UPD');
    $structure = PayrollSeed::structure('UPDS');
    $before = PayrollWorld::snapshot();
    $failures = [];

    foreach ([
        'component' => fn (array $body, mixed $id = null) => PayrollOps::updateComponent($id ?? $component, $body, $actor),
        'structure' => fn (array $body, mixed $id = null) => PayrollOps::updateStructure($id ?? $structure, $body, $actor),
    ] as $which => $call) {
        $idField = $which.'_id';
        $newline = PayrollOps::ulid()."\n";

        foreach ([
            'code beats unknown and is_active' => [['code' => 'X', 'zzz' => 1, 'is_active' => true], null, ['field_immutable', 'code']],
            'is_active beats unknown' => [['is_active' => true, 'zzz' => 1], null, ['not_updatable_here', 'is_active']],
            'unknown beats a bad name' => [['zzz' => 1, 'name' => null], null, ['unknown_field', 'zzz']],
            'empty body' => [[], null, ['validation', 'fields']],
            'null name' => [['name' => null], null, ['validation', 'name']],
            'blank name' => [['name' => '  '], null, ['validation', 'name']],
            'bad id beats a good body' => [['name' => 'ok'], 'bad-id', ['validation', $idField]],
            'bad id beats code' => [['code' => 'X'], 'bad-id', ['validation', $idField]],
            'bad id beats an empty body' => [[], 'bad-id', ['validation', $idField]],
            'newline id' => [['name' => 'ok'], $newline, ['validation', $idField]],
        ] as $label => [$body, $id, $expected]) {
            $result = qa48Refused(fn () => $call($body, $id));

            if ($result !== $expected) {
                $failures[$which.': '.$label] = $result;
            }
        }
    }

    expect($failures)->toBe([])
        ->and(PayrollWorld::snapshot())->toBe($before);
});

it('refuses a malformed id of every id-taking operation as validation naming the field, never as not found (AC-71)', function () {
    $actor = PayrollWorld::everything();
    PayrollSeed::component('IDS');
    $structure = PayrollSeed::structure('IDSS');
    $before = PayrollWorld::snapshot();
    $failures = [];

    $malformed = ['', 'x', str_repeat('0', 25), str_repeat('0', 27), PayrollOps::ulid()."\n", ' '.PayrollOps::ulid(), '8'.substr(PayrollOps::ulid(), 1), null, 5, [], true, 1.5, str_repeat('0', 200000), 'ZZZZZZZZZZZZZZZZZZZZZZZZZZ'];

    $operations = [
        'GetPayComponent' => ['component_id', fn ($id) => PayrollOps::getComponent($id, $actor)],
        'UpdatePayComponent' => ['component_id', fn ($id) => PayrollOps::updateComponent($id, ['name' => 'N'], $actor)],
        'DeactivatePayComponent' => ['component_id', fn ($id) => PayrollOps::deactivateComponent($id, $actor)],
        'ReactivatePayComponent' => ['component_id', fn ($id) => PayrollOps::reactivateComponent($id, $actor)],
        'DeletePayComponent' => ['component_id', fn ($id) => PayrollOps::deleteComponent($id, $actor)],
        'GetSalaryStructure' => ['structure_id', fn ($id) => PayrollOps::getStructure($id, $actor)],
        'UpdateSalaryStructure' => ['structure_id', fn ($id) => PayrollOps::updateStructure($id, ['name' => 'N'], $actor)],
        'DeactivateSalaryStructure' => ['structure_id', fn ($id) => PayrollOps::deactivateStructure($id, $actor)],
        'ReactivateSalaryStructure' => ['structure_id', fn ($id) => PayrollOps::reactivateStructure($id, $actor)],
        'DeleteSalaryStructure' => ['structure_id', fn ($id) => PayrollOps::deleteStructure($id, $actor)],
        'ReplaceStructureLines' => ['structure_id', fn ($id) => PayrollOps::replaceLines(['structure_id' => $id, 'lines' => []], $actor)],
        'CloneSalaryStructure new id' => ['structure_id', fn ($id) => PayrollOps::cloneStructure(['structure_id' => $id, 'source_structure_id' => $structure, 'code' => 'CL', 'name' => 'n'], $actor)],
        'CloneSalaryStructure source id' => ['source_structure_id', fn ($id) => PayrollOps::cloneStructure(['structure_id' => PayrollOps::ulid(), 'source_structure_id' => $id, 'code' => 'CL', 'name' => 'n'], $actor)],
        'CreateSalaryStructure' => ['structure_id', fn ($id) => PayrollOps::createStructure(['structure_id' => $id, 'code' => 'CS', 'name' => 'n'], $actor)],
    ];

    foreach ($operations as $name => [$field, $call]) {
        foreach ($malformed as $i => $id) {
            $result = qa48Refused(fn () => $call($id));

            if ($result !== ['validation', $field]) {
                $failures[$name.' #'.$i] = $result;
            }
        }
    }

    fwrite(STDOUT, sprintf("\nQA malformed ids: %d operations x %d ids examined\n", count($operations), count($malformed)));

    expect($failures)->toBe([])
        ->and(PayrollWorld::snapshot())->toBe($before);
});

it('takes a lower-case id of an existing row as that row (AC-71)', function () {
    $actor = PayrollWorld::everything();
    $component = PayrollSeed::component('LOWER');
    $structure = PayrollSeed::structure('LOWERS', ['is_active' => false]);

    expect(PayrollOps::getComponent(strtolower($component), $actor)->componentId)->toBe($component)
        ->and(PayrollOps::getStructure(strtolower($structure), $actor)->structureId)->toBe($structure)
        ->and(PayrollOps::deactivateComponent(strtolower($component), $actor)->isActive)->toBeFalse()
        ->and(PayrollOps::reactivateComponent(strtolower($component), $actor)->isActive)->toBeTrue()
        ->and(PayrollOps::reactivateStructure(strtolower($structure), $actor)->isActive)->toBeTrue()
        ->and(PayrollOps::updateStructure(strtolower($structure), ['name' => 'Renamed'], $actor)->name)->toBe('Renamed')
        ->and(PayrollOps::replaceLines(['structure_id' => strtolower($structure), 'lines' => [['component_id' => strtolower($component), 'amount' => '5']]], $actor)->lines[0]->componentId)->toBe($component);

    $clone = PayrollOps::cloneStructure(['structure_id' => strtolower(PayrollOps::ulid()), 'source_structure_id' => strtolower($structure), 'code' => 'low-clone', 'name' => 'Clone'], $actor);

    expect($clone->view->clonedFromId)->toBe($structure)
        ->and($clone->view->code)->toBe('LOW-CLONE')
        ->and($clone->view->lines)->toHaveCount(1)
        ->and(PayrollOps::deleteStructure(strtolower($clone->view->structureId), $actor)->deletedAt)->not->toBeNull();
});

it('refuses a hostile actor with not_permitted, no field, no context and no statement, and an actor the store does not hold likewise (AC-64, AC-64.a, AC-70)', function () {
    $actorDeleted = PayrollWorld::actor('gone', ['payroll.structures.manage']);
    PayrollSeed::connection()->table('employees')->where('id', $actorDeleted)->update(['deleted_at' => PayrollSeed::NOW]);
    $valid = PayrollWorld::definer();
    $failures = [];

    $hostile = [
        'null' => [null, true], 'empty' => ['', true], 'short' => ['abc', true], 'long' => [$valid.'0', true], 'newline' => [$valid."\n", true],
        'leading space' => [' '.substr($valid, 1), true], 'bad alphabet' => [substr($valid, 0, 25).'U', true], 'first char 9' => ['9'.substr($valid, 1), true],
        'unknown employee' => [PayrollOps::ulid(), false], 'soft-deleted holder of the key' => [$actorDeleted, false],
    ];

    foreach ($hostile as $label => [$actor, $noStatement]) {
        $captured = PayrollWorld::capture(fn () => PayrollOps::refusal(fn () => PayrollOps::createComponent(PayrollOps::componentBody(), $actor)));

        if ($captured['result'] !== ['not_permitted', null, []]) {
            $failures[$label] = $captured['result'];
        }

        if ($noStatement && $captured['statements'] !== []) {
            $failures[$label.' statements'] = $captured['statements'];
        }
    }

    expect($failures)->toBe([])
        ->and(PayrollSeed::count('pay_components'))->toBe(0)
        ->and(PayrollOps::createComponent(PayrollOps::componentBody(), strtolower($valid))->replayed)->toBeFalse();
});

it('refuses every hostile amount and percent of a line with the exact reason and the zero-based path, and leaves the stored lines alone (AC-21, AC-21.a)', function () {
    $actor = PayrollWorld::definer();
    $structure = PayrollSeed::structure('HOSTILE');
    $fixed = PayrollSeed::component('FIXED');
    $percent = PayrollSeed::component('PCT', ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false]);
    PayrollSeed::line($structure, $fixed, ['amount' => '10.0000']);
    $before = PayrollWorld::snapshot();
    $failures = [];

    $badMoney = ['1e3', '1E3', '1,000', ' 1', '1 ', "1\n", '+1', '-1', '-0', '01', '1.', '.5', '1.00001', '100000000000000', '123456789012345678', '０１', '١', '1_0', '0x10', 'NaN', 'INF', '', 'abc', 5, 1.5, true, null, [], ['1'], QA48_MARK];
    $zeroMoney = ['0', '0.0', '0.0000', '0.00'];

    foreach ($badMoney as $i => $amount) {
        $result = qa48Refused(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $percent, 'percent' => '1'], ['component_id' => $fixed, 'amount' => $amount]]], $actor));

        if ($result !== ['invalid_amount', 'lines.1.amount']) {
            $failures['amount #'.$i] = $result;
        }
    }

    foreach ($zeroMoney as $i => $amount) {
        $result = qa48Refused(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $fixed, 'amount' => $amount]]], $actor));

        if ($result !== ['amount_not_positive', 'lines.0.amount']) {
            $failures['zero amount #'.$i] = $result;
        }
    }

    foreach (['1e1', ' 5', '5 ', '-1', '+1', '00', '05', '1.00001', '.5', '5.', '1,5', '', 'abc', 5, 1.5, true, null, [], '１', QA48_MARK] as $i => $value) {
        $result = qa48Refused(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $percent, 'percent' => $value]]], $actor));

        if ($result !== ['invalid_percent', 'lines.0.percent']) {
            $failures['percent #'.$i] = $result;
        }
    }

    foreach (['100.0001', '101', '999', '999.9999', '0', '0.0', '0.0000'] as $i => $value) {
        $result = qa48Refused(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $percent, 'percent' => $value]]], $actor));

        if ($result !== ['percent_out_of_range', 'lines.0.percent']) {
            $failures['percent range #'.$i] = $result;
        }
    }

    expect($failures)->toBe([])
        ->and(PayrollWorld::snapshot())->toBe($before);

    // Positive controls: the edges are accepted.
    foreach ([['amount' => '99999999999999.0000'], ['amount' => '0.0001'], ['amount' => '1']] as $edge) {
        PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $fixed, ...$edge]]], $actor);
    }

    foreach (['100', '100.0000', '0.0001', '99.9999'] as $edge) {
        PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $percent, 'percent' => $edge]]], $actor);
    }

    // Seven calls, six audit rows: the second percent edge (100.0000) equals the stored 100 and writes nothing.
    expect(PayrollWorld::auditRows())->toHaveCount(6);
});

it('refuses every hostile shape of the lines list and of an element, with the path of the first offender (AC-21, AC-21.a)', function () {
    $actor = PayrollWorld::definer();
    $structure = PayrollSeed::structure('SHAPES');
    $fixed = PayrollSeed::component('FIXED');
    $before = PayrollWorld::snapshot();
    $failures = [];

    $cases = [
        'absent' => [['structure_id' => $structure], 'validation', 'lines'],
        'null' => [['structure_id' => $structure, 'lines' => null], 'validation', 'lines'],
        'string' => [['structure_id' => $structure, 'lines' => 'x'], 'validation', 'lines'],
        'int' => [['structure_id' => $structure, 'lines' => 5], 'validation', 'lines'],
        'true' => [['structure_id' => $structure, 'lines' => true], 'validation', 'lines'],
        'object keyed by name' => [['structure_id' => $structure, 'lines' => ['a' => ['component_id' => $fixed, 'amount' => '1']]], 'validation', 'lines'],
        'list with a gap' => [['structure_id' => $structure, 'lines' => [1 => ['component_id' => $fixed, 'amount' => '1']]], 'validation', 'lines'],
        'scalar element' => [['structure_id' => $structure, 'lines' => [5]], 'validation', 'lines.0'],
        'null element' => [['structure_id' => $structure, 'lines' => [null]], 'validation', 'lines.0'],
        'string element' => [['structure_id' => $structure, 'lines' => ['x']], 'validation', 'lines.0'],
        'empty element' => [['structure_id' => $structure, 'lines' => [[]]], 'validation', 'lines.0.component_id'],
        'component null' => [['structure_id' => $structure, 'lines' => [['component_id' => null, 'amount' => '1']]], 'validation', 'lines.0.component_id'],
        'component malformed on line 2' => [['structure_id' => $structure, 'lines' => [['component_id' => $fixed, 'amount' => '1'], ['component_id' => 'x', 'amount' => '1']]], 'validation', 'lines.1.component_id'],
        'unknown key on line 1' => [['structure_id' => $structure, 'lines' => [['component_id' => $fixed, 'amount' => '1', 'note' => 'x']]], 'unknown_field', 'lines.0.note'],
        'both values' => [['structure_id' => $structure, 'lines' => [['component_id' => $fixed, 'amount' => '1', 'percent' => '1']]], 'value_mismatch', 'lines.0'],
        'neither value' => [['structure_id' => $structure, 'lines' => [['component_id' => $fixed]]], 'value_mismatch', 'lines.0'],
        'explicit null amount' => [['structure_id' => $structure, 'lines' => [['component_id' => $fixed, 'amount' => null]]], 'invalid_amount', 'lines.0.amount'],
        'duplicate folded' => [['structure_id' => $structure, 'lines' => [['component_id' => $fixed, 'amount' => '1'], ['component_id' => strtolower($fixed), 'amount' => '2']]], 'duplicate_component', 'lines.1.component_id'],
        'unknown key in body' => [['structure_id' => $structure, 'lines' => [], 'extra' => 1], 'unknown_field', 'extra'],
        'unknown key beats a bad structure id' => [['structure_id' => 'x', 'lines' => [], 'extra' => 1], 'unknown_field', 'extra'],
        'bad structure id beats a bad lines' => [['structure_id' => 'x', 'lines' => 'x'], 'validation', 'structure_id'],
        'too many beats a bad line' => [['structure_id' => $structure, 'lines' => array_fill(0, 51, 'garbage')], 'too_many_lines', 'lines'],
        'too many valid' => [['structure_id' => $structure, 'lines' => array_fill(0, 51, ['component_id' => $fixed, 'amount' => '1'])], 'too_many_lines', 'lines'],
    ];

    foreach ($cases as $label => [$body, $reason, $field]) {
        $result = qa48Refused(fn () => PayrollOps::replaceLines($body, $actor));

        if ($result !== [$reason, $field]) {
            $failures[$label] = $result;
        }
    }

    expect($failures)->toBe([])
        ->and(PayrollWorld::snapshot())->toBe($before);
});
