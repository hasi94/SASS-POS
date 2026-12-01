<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Leave\Rows\RequestDayRows;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLeaveWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Illuminate\Database\Events\QueryExecuted;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-045 plan step 11 - no hidden state in a day (AC-37, D-11, D-28, Q-5)
|--------------------------------------------------------------------------
|
| Under the query log, every statement sent from inside a day recalculation
| (`DayRecalculator::recalculate` or `refreshForLeave`, called by the scripted
| month's rebuild and decisions) is attributed to it. The tables those
| statements READ are the read set of the day figures, and it is exactly the
| ruled list: the punch rows and voids, the assignments and shift, the settings
| and the branch timezone, the leave days, the status and half-day period of the
| requests and the paid flag of the types, and the day row's id and lock flag.
| (The settings are read through their registry, which is why `settings_registry`
| is in the list.) `overtime_records` is read and written after the figures, by
| the overtime reaction and by the refresh's one guard before it deletes a row
| (condition 5 of AC-33: no overtime record names the row), so it is listed apart
| and is not an input of any figure. The ledger, the balances and the audit log
| are never read.
|
| An independent query of the test's own, with its own half-day arithmetic over
| the leave days, recomputes every day's link and two quantities.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/** The tables a day's figures are computed from (D-28), sorted. */
const ALRS_INPUTS = ['attendance_days', 'attendance_record_voids', 'attendance_records', 'branches', 'leave_request_days', 'leave_requests', 'leave_types', 'settings', 'settings_registry', 'shift_assignments', 'shifts'];

/** What the overtime reaction and the refresh's deletion guard read after the figures, apart from them. */
const ALRS_REACTION = ['overtime_records'];

/**
 * Record every SELECT sent from inside a recalculation or a refresh, with the tables it names and whether the overtime
 * reaction was on the stack.
 *
 * @return object{entries: list<array{tables: list<string>, reaction: bool, sql: string}>}
 */
function alrsRecord(): object
{
    $log = new \stdClass;
    $log->entries = [];

    app('events')->listen(QueryExecuted::class, static function (QueryExecuted $query) use ($log): void {
        if (preg_match('/\A\s*select\b/i', $query->sql) !== 1) {
            return;
        }

        $inside = false;
        $reaction = false;

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 150) as $frame) {
            $name = ($frame['class'] ?? '').'::'.$frame['function'];
            $inside = $inside || $name === 'Flexipos\\Hr\\Attendance\\Days\\DayRecalculator::recalculate' || $name === 'Flexipos\\Hr\\Attendance\\Days\\DayRecalculator::refreshForLeave' || $name === 'Flexipos\\Hr\\Attendance\\Days\\DayRecalculator::leaveByDate';
            $reaction = $reaction || $name === 'Flexipos\\Hr\\Attendance\\Days\\OvertimeReactor::react' || $name === 'Flexipos\\Hr\\Attendance\\Rows\\OvertimeRows::forDayUnlocked' || $name === 'Flexipos\\Hr\\Attendance\\Rows\\OvertimeRows::anyNamingDayUnlocked';
        }

        if (! $inside) {
            return;
        }

        preg_match_all('/\b(?:from|join)\s+"(\w+)"/i', $query->sql, $found);

        $log->entries[] = ['tables' => array_values(array_unique($found[1])), 'reaction' => $reaction, 'sql' => $query->sql];
    });

    return $log;
}

/**
 * The tables read, split into the figures' inputs and the reaction's.
 *
 * @param  object{entries: list<array{tables: list<string>, reaction: bool, sql: string}>}  $log
 * @return array{inputs: list<string>, reaction: list<string>}
 */
function alrsTables(object $log): array
{
    $inputs = [];
    $reaction = [];

    foreach ($log->entries as $entry) {
        foreach ($entry['tables'] as $table) {
            if ($entry['reaction']) {
                $reaction[$table] = true;
            } else {
                $inputs[$table] = true;
            }
        }
    }

    $inputs = array_keys($inputs);
    $reaction = array_keys($reaction);
    sort($inputs);
    sort($reaction);

    return ['inputs' => $inputs, 'reaction' => $reaction];
}

/**
 * Every day's link and two quantities recomputed by the test's own SQL and its own half-day arithmetic, and what differs.
 *
 * @return list<string>
 */
function alrsMismatches(): array
{
    $db = AttendanceSeed::connection();
    $facts = [];

    foreach ($db->table('leave_request_days as d')
        ->join('leave_requests as r', 'r.id', '=', 'd.leave_request_id')
        ->join('leave_types as t', 't.id', '=', 'r.leave_type_id')
        ->where('r.status', 'approved')
        ->select(['d.employee_id', 'd.leave_date', 'd.leave_request_id', 'd.quantity', 't.is_paid'])
        ->get() as $row) {
        // Its own arithmetic: a quantity is a count of halves (the text before the point is whole days, the first decimal is 0 or 5).
        $parts = explode('.', number_format((float) $row->quantity, 1, '.', ''));
        $halves = ((int) $parts[0]) * 2 + ($parts[1] === '5' ? 1 : 0);

        $facts[$row->employee_id.' '.substr((string) $row->leave_date, 0, 10)][] = [(string) $row->leave_request_id, $halves, (bool) $row->is_paid];
    }

    $lines = [];
    $seen = 0;

    foreach ($db->table('attendance_days')->get() as $day) {
        $seen++;
        $key = $day->employee_id.' '.substr((string) $day->business_date, 0, 10);
        $paid = 0;
        $unpaid = 0;
        $link = null;
        $most = 0;

        foreach ($facts[$key] ?? [] as [$request, $halves, $isPaid]) {
            if ($isPaid) {
                $paid += $halves;
            } else {
                $unpaid += $halves;
            }

            if ($halves > $most || ($halves === $most && strcmp($request, (string) $link) < 0)) {
                $most = $halves;
                $link = $request;
            }
        }

        // Four-decimal strings on both sides; a multiple of a half is exact in a float, so the format loses nothing.
        $expected = [$link, number_format($paid * 0.5, 4, '.', ''), number_format($unpaid * 0.5, 4, '.', '')];
        $stored = [$day->leave_request_id === null ? null : (string) $day->leave_request_id, number_format((float) $day->leave_paid_quantity, 4, '.', ''), number_format((float) $day->leave_unpaid_quantity, 4, '.', '')];

        if ($stored !== $expected) {
            $lines[] = "{$key}: stored ".json_encode($stored).', recomputed '.json_encode($expected);
        }
    }

    return $seen === 0 ? ['no day was examined'] : $lines;
}

it('reads exactly the ruled tables to work out a day, the reaction\'s table apart, and never the ledger, the balances or the audit log (AC-37)', function () {
    $log = alrsRecord();
    $m = AttendanceLeaveWorld::scriptedMonth();
    $tables = alrsTables($log);

    fwrite(STDOUT, "\n".count($log->entries).' recalculation statements; figures read: '.implode(', ', $tables['inputs']).'; the reaction read: '.implode(', ', $tables['reaction'])."\n");

    // Liveness: the month's recalculations did run, and read something.
    expect($m['employees'])->toHaveCount(3)
        ->and(count($log->entries))->toBeGreaterThan(50)
        ->and($tables['inputs'])->toBe(ALRS_INPUTS)
        ->and($tables['reaction'])->toBe(ALRS_REACTION);

    // The day table is read only for the row's id and lock flag, and only the day's own row: no figure comes from an earlier row.
    $dayReads = array_values(array_filter($log->entries, static fn (array $entry): bool => $entry['tables'] === ['attendance_days']));

    expect($dayReads)->not->toBe([]);

    foreach ($dayReads as $entry) {
        // Either the refresh's id-and-lock-flag read, or the recalculation's `FOR UPDATE` read of the row it is about to rewrite.
        expect($entry['sql'])->toContain('"attendance_days"');
        expect(str_starts_with($entry['sql'], 'select "id", "is_locked" from "attendance_days"') || str_starts_with($entry['sql'], 'select * from "attendance_days"'))->toBeTrue();
    }

    // The three that must never be read.
    foreach (['leave_ledger_entries', 'leave_balances', 'audit_logs'] as $never) {
        expect(array_merge($tables['inputs'], $tables['reaction']))->not->toContain($never);
    }
});

it('recomputes every day\'s link and two quantities by a query of its own, with no mismatch (AC-37 sweep)', function () {
    AttendanceLeaveWorld::scriptedMonth();

    $count = AttendanceSeed::connection()->table('attendance_days')->count();
    $withLeave = AttendanceSeed::connection()->table('attendance_days')->whereNotNull('leave_request_id')->count();

    fwrite(STDOUT, "\n{$count} days recomputed, {$withLeave} of them with leave\n");

    expect($count)->toBeGreaterThan(20)
        ->and($withLeave)->toBeGreaterThan(5)
        ->and(alrsMismatches())->toBe([]);

    // Mutation: a quantity changed with no leave fact behind it is reported, naming the day.
    AttendanceSeed::connection()->table('attendance_days')->whereNull('leave_request_id')->limit(1)->update(['leave_unpaid_quantity' => '0.5000']);

    $reported = alrsMismatches();

    expect($reported)->toHaveCount(1)
        ->and($reported[0])->toContain('recomputed');
});

it('reports a recalculation that also reads the ledger (AC-37 mutation)', function () {
    $log = alrsRecord();

    // A leave read that also asks the ledger: the read set grows by a table the rule forbids.
    app()->bind(RequestDayRows::class, fn () => new class(app(TenantConnection::class)) extends RequestDayRows
    {
        public function __construct(private readonly TenantConnection $connection)
        {
            parent::__construct($connection);
        }

        public function approvedFactsOfEmployeeInRangeUnlocked(string $employeeId, string $from, string $to): array
        {
            $this->connection->get()->table('leave_ledger_entries')->where('employee_id', $employeeId)->count();

            return parent::approvedFactsOfEmployeeInRangeUnlocked($employeeId, $from, $to);
        }
    });

    AttendanceLeaveWorld::scriptedMonth();

    $tables = alrsTables($log);

    expect($tables['inputs'])->not->toBe(ALRS_INPUTS)
        ->and($tables['inputs'])->toContain('leave_ledger_entries');
});
