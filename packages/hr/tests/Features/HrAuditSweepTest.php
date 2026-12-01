<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Features\GetEmployeeProfile\GetEmployeeProfile;
use Flexipos\Hr\Features\GetEmployeeProfile\GetEmployeeProfileHandler;
use Flexipos\Hr\Features\ListDepartments\ListDepartments;
use Flexipos\Hr\Features\ListDepartments\ListDepartmentsHandler;
use Flexipos\Hr\Features\ListDesignations\ListDesignations;
use Flexipos\Hr\Features\ListDesignations\ListDesignationsHandler;
use Flexipos\Hr\Features\ListDirectReports\ListDirectReports;
use Flexipos\Hr\Features\ListDirectReports\ListDirectReportsHandler;
use Flexipos\Hr\Features\ListEmployeeDocuments\ListEmployeeDocuments;
use Flexipos\Hr\Features\ListEmployeeDocuments\ListEmployeeDocumentsHandler;
use Flexipos\Hr\Features\ListEmployeeProfiles\ListEmployeeProfiles;
use Flexipos\Hr\Features\ListEmployeeProfiles\ListEmployeeProfilesHandler;
use Flexipos\Hr\Features\ListExpiringDocuments\ListExpiringDocuments;
use Flexipos\Hr\Features\ListExpiringDocuments\ListExpiringDocumentsHandler;
use Flexipos\Hr\Registry\HrAuditActions;
use Flexipos\Hr\Tests\Support\HrDocs;
use Flexipos\Hr\Tests\Support\HrOperations;
use Flexipos\Hr\Tests\Support\HrScenario;
use Flexipos\Hr\Tests\Support\HrSeed;
use Flexipos\Hr\Tests\Support\HrTempFiles;
use LogicException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 22 - AC-88 and AC-104: the audit sweep and the list sweep
|--------------------------------------------------------------------------
|
| **AC-88.** Every operation is enumerated from the package's own `Features`
| directory and run once in its success shape (the scenario's script, so the
| one audited read runs in its audited shape: the flag true and both keys).
| It writes exactly one row, with an action from the list of eighteen, module
| `hr`, the actor and a subject, or none for a read that is not one of the two
| audited ones. A refusal writes none. The list of eighteen is written out
| here in full and compared with `HrAuditActions::ALL`, which is built from the
| handlers' own constants, so a handler cannot add an action without this file
| seeing it.
|
| **Mutation control.** A scratch handler naming `employee_profile_xyz` is
| reported by the sweep's rule, and the writer itself refuses it (the
| catalogue check), so an undeclared action fails twice.
|
| **AC-104.** Every list operation, enumerated by name from the directory and
| printed, refuses a page size of 0 and of 201 `page_size_invalid` and a
| malformed cursor `cursor_invalid`; the sizes 1 and 200 are not refused (the
| control that the refusal is the bound and not a blanket).
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/hr-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    hrEnterTenant();
    HrDocs::bind();
});

afterEach(function () {
    HrTempFiles::cleanup();
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * The spec's closed list (D-36), written out in full.
 *
 * @return list<string>
 */
function hrSpecActions(): array
{
    return [
        'department_created', 'department_updated', 'department_moved', 'department_deactivated', 'department_reactivated', 'department_deleted',
        'designation_created', 'designation_updated', 'designation_deactivated', 'designation_reactivated', 'designation_deleted',
        'employee_profile_created', 'employee_profile_updated', 'employee_profile_sensitive_viewed',
        'employee_document_added', 'employee_document_updated', 'employee_document_deleted', 'employee_document_downloaded',
    ];
}

/**
 * What is wrong with these operations' declared actions.
 *
 * @param  list<array{slice: string, handler: string, permission: ?string, actions: list<string>}>  $operations
 * @param  list<string>  $declared
 * @return list<string>
 */
function hrUndeclaredActions(array $operations, array $declared): array
{
    $problems = [];

    foreach ($operations as $operation) {
        foreach ($operation['actions'] as $action) {
            if (! in_array($action, $declared, true)) {
                $problems[] = "{$operation['slice']} writes the undeclared action [{$action}]";
            }
        }
    }

    return $problems;
}

it('declares exactly the spec\'s eighteen actions, printed (AC-88)', function () {
    $declared = HrAuditActions::ALL;
    $spec = hrSpecActions();

    foreach ($declared as $action) {
        fwrite(STDOUT, "\n".$action);
    }

    fwrite(STDOUT, "\n".count($declared)." actions\n");

    sort($declared);
    sort($spec);

    expect($spec)->toHaveCount(18)
        ->and($declared)->toBe($spec)
        ->and(HrAuditActions::MODULE)->toBe('hr')
        // Every handler's action is one of them.
        ->and(hrUndeclaredActions(HrOperations::all(), $spec))->toBe([]);
});

it('writes exactly one declared audit row for each operation that changes something and none for the rest, and none for a refusal (AC-88)', function () {
    $v = HrScenario::ordinary();
    $world = HrScenario::world('audit');
    $scripts = HrScenario::scripts($world, $v);

    $operations = [];

    foreach (HrOperations::all() as $operation) {
        $operations[$operation['slice']] = $operation;
    }

    $audited = 0;
    $table = [];

    foreach (HrScenario::order(array_keys($operations)) as $slice) {
        $operation = $operations[$slice];
        $script = $scripts[$slice];

        // A refusal first: it writes nothing.
        $before = HrSeed::connection()->table('audit_logs')->count();

        expect(fn () => $script['refusal']())->toThrow(HrRefused::class);
        expect(HrSeed::connection()->table('audit_logs')->count())->toBe($before, "{$slice} refusal wrote an audit row");

        // The success shape.
        $mark = (int) HrSeed::connection()->table('audit_logs')->max('id');

        $script['success']();

        $rows = HrSeed::connection()->table('audit_logs')->where('id', '>', $mark)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();

        $table[] = sprintf('%-26s %d row(s) %s', $slice, count($rows), $rows === [] ? '' : $rows[0]['action']);

        if ($operation['actions'] === []) {
            expect($rows)->toBe([], "{$slice} is a read and wrote an audit row");

            continue;
        }

        $audited++;

        expect($rows)->toHaveCount(1, "{$slice} must write exactly one audit row");

        $row = $rows[0];

        expect($row['module'])->toBe(HrAuditActions::MODULE)
            ->and($operation['actions'])->toContain($row['action'])
            ->and(HrAuditActions::ALL)->toContain($row['action'])
            ->and($row['actor_type'])->toBe('employee')
            ->and($row['actor_id'])->toBe($world['admin'])
            ->and($row['subject_type'])->toBeIn([HrAuditActions::SUBJECT_DEPARTMENT, HrAuditActions::SUBJECT_DESIGNATION, HrAuditActions::SUBJECT_PROFILE, HrAuditActions::SUBJECT_DOCUMENT])
            ->and((string) $row['subject_id'])->not->toBe('');
    }

    fwrite(STDOUT, "\n".implode("\n", $table)."\n".count($operations).' operations, '.$audited." audited\n");

    // Eighteen actions, eighteen audited operations: the two document reads are one audited (download) and one not.
    expect($audited)->toBe(18);
});

it('writes the sensitive-view row only with the flag true and both keys (AC-88)', function () {
    $world = HrScenario::world('sensitive');
    $handler = fn (mixed $flag, string $actor) => app(GetEmployeeProfileHandler::class)->handle(new GetEmployeeProfile($world['emp'], $flag, $actor));

    $count = static fn (): int => HrSeed::connection()->table('audit_logs')->where('action', 'employee_profile_sensitive_viewed')->count();

    // The flag false, the flag true without the second key, and a refused flag: none.
    $handler(false, $world['admin']);
    $handler(true, $world['viewer']);

    expect(fn () => $handler('true', $world['admin']))->toThrow(HrRefused::class);
    expect($count())->toBe(0);

    // The flag true with both keys: one row, naming the employee and no value.
    $handler(true, $world['admin']);

    $row = HrSeed::connection()->table('audit_logs')->where('action', 'employee_profile_sensitive_viewed')->first();

    expect($count())->toBe(1)
        ->and($row)->not->toBeNull()
        ->and((string) ($row->subject_id ?? ''))->toBe($world['emp']);
});

it('reports a scratch handler writing an undeclared action, and the writer refuses it (the mutation control)', function () {
    $scratch = HrOperations::describe('ScratchXyz', new class
    {
        public const ACTION = 'employee_profile_xyz';
    });

    $real = HrOperations::all();

    expect(hrUndeclaredActions([...$real, $scratch], hrSpecActions()))->toBe(['ScratchXyz writes the undeclared action [employee_profile_xyz]'])
        ->and(hrUndeclaredActions($real, hrSpecActions()))->toBe([]);

    // And the writer itself refuses it, so it could never have been recorded.
    $actor = HrSeed::admin('scratch-admin');
    $before = HrSeed::connection()->table('audit_logs')->count();

    expect(fn () => app(AuditTrail::class)->record('hr', $actor, 'employee_profile_xyz', 'employee_profile', $actor, null, ['x' => 1]))
        ->toThrow(LogicException::class, 'employee_profile_xyz')
        ->and(HrSeed::connection()->table('audit_logs')->count())->toBe($before);
});

/**
 * One call of a list operation with the given page size and cursor.
 *
 * @param  array<string, string>  $w
 */
function hrListCall(string $slice, array $w, mixed $size, mixed $cursor): mixed
{
    $a = $w['admin'];

    return match ($slice) {
        'ListDepartments' => app(ListDepartmentsHandler::class)->handle(new ListDepartments([], $size, $cursor, $a)),
        'ListDesignations' => app(ListDesignationsHandler::class)->handle(new ListDesignations([], $size, $cursor, $a)),
        'ListDirectReports' => app(ListDirectReportsHandler::class)->handle(new ListDirectReports($w['boss'], $size, $cursor, $a)),
        'ListEmployeeDocuments' => app(ListEmployeeDocumentsHandler::class)->handle(new ListEmployeeDocuments($w['emp'], [], $size, $cursor, $a)),
        'ListEmployeeProfiles' => app(ListEmployeeProfilesHandler::class)->handle(new ListEmployeeProfiles([], $size, $cursor, $a)),
        'ListExpiringDocuments' => app(ListExpiringDocumentsHandler::class)->handle(new ListExpiringDocuments(30, true, $size, $cursor, $a)),
        default => throw new LogicException("There is no list call for [{$slice}]: add it here."),
    };
}

it('refuses page size 0 and 201 and a malformed cursor on every list, enumerated and printed (AC-104)', function () {
    $world = HrScenario::world('lists');

    $lists = array_values(array_filter(
        array_map(static fn (array $operation): string => $operation['slice'], HrOperations::all()),
        static fn (string $slice): bool => str_starts_with($slice, 'List'),
    ));

    fwrite(STDOUT, "\n".count($lists).' lists: '.implode(', ', $lists)."\n");

    expect($lists)->toHaveCount(6);

    foreach ($lists as $slice) {
        foreach ([0, 201, -1] as $size) {
            try {
                hrListCall($slice, $world, $size, null);

                $reason = null;
            } catch (HrRefused $refused) {
                $reason = $refused->reason;
            }

            expect($reason)->toBe(HrRefusal::PageSizeInvalid, "{$slice} page size {$size}");
        }

        foreach (['not-a-cursor', '!!!', ''] as $cursor) {
            try {
                hrListCall($slice, $world, 10, $cursor);

                $reason = null;
            } catch (HrRefused $refused) {
                $reason = $refused->reason;
            }

            expect($reason)->toBe(HrRefusal::CursorInvalid, "{$slice} cursor [{$cursor}]");
        }

        // The control: the bounds themselves are accepted, so the refusals above are the bound.
        foreach ([1, 200] as $size) {
            expect(hrListCall($slice, $world, $size, null))->not->toBeNull();
        }
    }
});
