<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\CloneSalaryStructure;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Features\CloneSalaryStructure\CloneSalaryStructure;
use Flexipos\Payroll\Features\CloneSalaryStructure\CloneSalaryStructureHandler;
use Flexipos\Payroll\Structures\SalaryStructureRows;
use Flexipos\Payroll\Support\TenantConnection;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step F5 - CloneSalaryStructure (AC-23, AC-31 definition half, AC-72.a,
| AC-73)
|--------------------------------------------------------------------------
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

/**
 * A source structure with a fixed line, a percent line and a line on an inactive component.
 *
 * @return array{string, string, string, string}
 */
function csWorld(): array
{
    $source = PayrollSeed::structure('SRC');
    $meal = PayrollSeed::component('MEAL');
    $epf = PayrollSeed::component('EPF', ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false]);
    $old = PayrollSeed::component('OLD', ['is_active' => false]);
    PayrollSeed::line($source, $meal, ['amount' => '1500.5000']);
    PayrollSeed::line($source, $epf, ['amount' => null, 'percent' => '8.0000']);
    PayrollSeed::line($source, $old, ['amount' => '300.0000']);

    return [$source, $meal, $epf, $old];
}

it('creates a live active structure from the source with its lines copied exactly, an inactive component\'s included (AC-23)', function () {
    [$source, $meal, $epf, $old] = csWorld();
    $actor = PayrollWorld::definer();
    $body = ['structure_id' => PayrollOps::ulid(), 'source_structure_id' => strtolower($source), 'code' => 'copy', 'name' => 'Copy', 'description' => 'd'];
    $sourceLines = PayrollSeed::rows('salary_structure_components');

    $result = PayrollOps::cloneStructure($body, $actor);

    expect($result->replayed)->toBeFalse()
        ->and($result->view->clonedFromId)->toBe($source)
        ->and($result->view->isActive)->toBeTrue()
        ->and($result->view->createdBy)->toBe($actor)
        ->and(array_map(static fn ($line): array => [$line->code, $line->amount, $line->percent], $result->view->lines))
        ->toBe([['MEAL', '1500.5000', null], ['OLD', '300.0000', null], ['EPF', null, '8.0000']]);

    $copied = PayrollSeed::connection()->table('salary_structure_components')->where('structure_id', $body['structure_id'])->get();
    $originalIds = array_column($sourceLines, 'id');

    expect($copied)->toHaveCount(3)
        ->and(array_intersect($copied->pluck('id')->all(), $originalIds))->toBe([])
        ->and(PayrollSeed::connection()->table('salary_structure_components')->where('structure_id', $source)->count())->toBe(3);

    $audit = PayrollWorld::auditRows();

    expect($audit)->toHaveCount(1)
        ->and($audit[0]['action'])->toBe('salary_structure_cloned')
        ->and($audit[0]['subject_id'])->toBe($body['structure_id'])
        ->and(json_decode((string) $audit[0]['after'], true))->toBe(['code' => 'COPY', 'name' => 'Copy', 'source_structure_id' => $source, 'line_count' => 3])
        ->and(json_encode($audit[0]))->not->toContain('1500');

    expect([$meal, $epf, $old])->each->toBeString();
});

it('accepts an inactive and an assigned source and leaves it unchanged (AC-23)', function () {
    [$source] = csWorld();
    PayrollSeed::connection()->table('salary_structures')->where('id', $source)->update(['is_active' => false]);
    PayrollSeed::assignment(PayrollSeed::employee('emp-1'), ['salary_structure_id' => $source]);
    $before = PayrollSeed::row('salary_structures', $source);
    $linesBefore = PayrollSeed::connection()->table('salary_structure_components')->where('structure_id', $source)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

    PayrollOps::cloneStructure(['structure_id' => PayrollOps::ulid(), 'source_structure_id' => $source, 'code' => 'COPY', 'name' => 'Copy'], PayrollWorld::definer());

    expect(PayrollSeed::row('salary_structures', $source))->toBe($before)
        ->and(PayrollSeed::connection()->table('salary_structure_components')->where('structure_id', $source)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all())->toBe($linesBefore);
});

it('refuses an unknown and a soft-deleted source naming source_structure_id, a taken code, and shape errors in order (AC-23)', function () {
    [$source] = csWorld();
    $gone = PayrollSeed::structure('GONE', ['deleted_at' => PayrollSeed::NOW]);
    $actor = PayrollWorld::definer();
    $good = ['structure_id' => PayrollOps::ulid(), 'source_structure_id' => $source, 'code' => 'COPY', 'name' => 'Copy'];

    expect(PayrollOps::refusal(fn () => PayrollOps::cloneStructure([...$good, 'source_structure_id' => PayrollOps::ulid()], $actor)))->toBe(['structure_not_found', 'source_structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::cloneStructure([...$good, 'source_structure_id' => $gone], $actor)))->toBe(['structure_not_found', 'source_structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::cloneStructure([...$good, 'code' => 'src'], $actor)))->toBe(['code_in_use', 'code', ['holder_id' => $source]])
        ->and(PayrollOps::refusal(fn () => PayrollOps::cloneStructure([...$good, 'extra' => 1, 'structure_id' => 'x'], $actor)))->toBe(['unknown_field', 'extra', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::cloneStructure([...$good, 'structure_id' => 'x', 'source_structure_id' => 'y'], $actor)))->toBe(['validation', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::cloneStructure([...$good, 'source_structure_id' => 'y', 'code' => ''], $actor)))->toBe(['validation', 'source_structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::cloneStructure([...$good, 'code' => '', 'name' => ''], $actor)))->toBe(['invalid_code', 'code', []])
        ->and(PayrollSeed::count('salary_structures'))->toBe(2);
});

it('replays when the code and the source match, whatever the clone\'s lines became, and conflicts otherwise (AC-72.a, AC-73)', function () {
    [$source] = csWorld();
    $other = PayrollSeed::structure('OTHER');
    $actor = PayrollWorld::definer();
    $body = ['structure_id' => PayrollOps::ulid(), 'source_structure_id' => $source, 'code' => 'COPY', 'name' => 'Copy'];
    PayrollOps::cloneStructure($body, $actor);

    // The documented workflow edits the clone's lines right after; a replay is not affected.
    PayrollOps::replaceLines(['structure_id' => $body['structure_id'], 'lines' => []], $actor);

    $before = PayrollWorld::snapshot();
    $captured = PayrollWorld::capture(fn () => PayrollOps::cloneStructure([...$body, 'name' => 'Renamed since'], $actor));

    expect($captured['result']->replayed)->toBeTrue()
        ->and($captured['begins'])->toBe(0)
        ->and(PayrollWorld::snapshot())->toBe($before)
        ->and(PayrollOps::refusal(fn () => PayrollOps::cloneStructure([...$body, 'source_structure_id' => $other], $actor)))->toBe(['idempotency_conflict', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::cloneStructure([...$body, 'code' => 'ELSE'], $actor)))->toBe(['idempotency_conflict', 'structure_id', []]);

    // A structure created (not cloned) under the id is a conflict, not a replay.
    $created = PayrollSeed::structure('MADE');

    expect(PayrollOps::refusal(fn () => PayrollOps::cloneStructure(['structure_id' => $created, 'source_structure_id' => $source, 'code' => 'MADE', 'name' => 'x'], $actor)))->toBe(['idempotency_conflict', 'structure_id', []]);
});

it('answers the winner when the look misses once or twice (AC-81)', function () {
    [$source] = csWorld();
    $actor = PayrollWorld::definer();
    $body = ['structure_id' => PayrollOps::ulid(), 'source_structure_id' => $source, 'code' => 'COPY', 'name' => 'Copy'];
    PayrollOps::cloneStructure($body, $actor);

    foreach ([1, 2] as $misses) {
        app()->instance(SalaryStructureRows::class, new class(app(TenantConnection::class), $misses) extends SalaryStructureRows
        {
            private int $idLooks = 0;

            private int $codeLooks = 0;

            public function __construct(TenantConnection $tenant, private readonly int $idMisses)
            {
                parent::__construct($tenant);
            }

            public function byIdUnlocked(string $id): ?object
            {
                return ++$this->idLooks <= $this->idMisses ? null : parent::byIdUnlocked($id);
            }

            public function byCodeUnlocked(string $code): ?object
            {
                return ++$this->codeLooks <= 1 ? null : parent::byCodeUnlocked($code);
            }
        });

        expect(app(CloneSalaryStructureHandler::class)->handle(new CloneSalaryStructure($body, $actor))->replayed)->toBeTrue('misses '.$misses);
    }

    expect(PayrollSeed::count('salary_structures'))->toBe(2);
});

it('runs the supported sequence: clone, edit the clone, and the assigned source stays frozen (AC-31)', function () {
    [$source, $meal] = csWorld();
    $actor = PayrollWorld::definer();
    PayrollSeed::assignment(PayrollSeed::employee('emp-1'), ['salary_structure_id' => $source]);
    $copy = PayrollOps::ulid();

    PayrollOps::cloneStructure(['structure_id' => $copy, 'source_structure_id' => $source, 'code' => 'COPY', 'name' => 'Copy'], $actor);

    expect(PayrollOps::refusal(fn () => PayrollOps::replaceLines(['structure_id' => $source, 'lines' => []], $actor)))->toBe(['in_use', 'structure_id', ['assignments' => 1]])
        ->and(PayrollOps::replaceLines(['structure_id' => $copy, 'lines' => [['component_id' => $meal, 'amount' => '2000']]], $actor)->lines)->toHaveCount(1)
        ->and(PayrollSeed::connection()->table('salary_structure_components')->where('structure_id', $source)->count())->toBe(3);
});

it('takes the source\'s shared lock first, then the replay re-check as the first plain read, then the source (AC-80 construction)', function () {
    [$source] = csWorld();
    $id = PayrollOps::ulid();
    $captured = PayrollWorld::capture(fn () => PayrollOps::cloneStructure(['structure_id' => $id, 'source_structure_id' => $source, 'code' => 'COPY', 'name' => 'Copy'], PayrollWorld::definer()));

    $reads = [];

    foreach ($captured['statements'] as $index => $sql) {
        if (preg_match('/^\s*select .* from "salary_structures" where "id" = \?/i', $sql) === 1) {
            $reads[] = (string) $captured['bindings'][$index][0];
        }
    }

    // The replay look-up outside the transaction (the id), then inside: the source lock, the id again, the source plain.
    expect(array_slice($reads, 0, 4))->toBe([$id, $source, $id, $source])
        ->and($captured['begins'])->toBe(1);
});

it('refuses a caller without the key and leaves nothing when the audit write fails (AC-64, AC-74)', function () {
    [$source] = csWorld();
    $body = ['structure_id' => PayrollOps::ulid(), 'source_structure_id' => $source, 'code' => 'COPY', 'name' => 'Copy'];
    $before = PayrollWorld::snapshot();

    expect(PayrollOps::refusal(fn () => PayrollOps::cloneStructure($body, PayrollWorld::reader())))->toBe(['not_permitted', null, []])
        ->and(fn () => PayrollWorld::withFailingAudit(fn () => PayrollOps::cloneStructure($body, PayrollWorld::definer())))->toThrow(\RuntimeException::class)
        ->and(PayrollWorld::snapshot())->toBe($before);
});
