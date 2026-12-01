<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Support;

use Flexipos\Hr\Leave\Features\RequestLeave\RequestLeave;
use Flexipos\Hr\Leave\Features\RequestLeave\RequestLeaveHandler;
use Flexipos\Hr\Leave\Features\RequestLeave\RequestLeaveResult;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;

/**
 * A small world for the request, decision and contract tests (T-044 plan steps
 * 12 to 17): one acting employee on a Monday to Friday roster who may request for
 * themselves at their branch, a manager who may request for others there, a
 * working-day type that keeps a balance and a calendar-day one, and the helpers
 * every one of those tests repeats.
 *
 * The fixture clock stands at Tuesday 2026-11-10 09:00 UTC. The default request
 * is the Monday and Tuesday of 2026-12-07, two rostered days, so it counts 2.
 * Everything is written directly through {@see LeaveSeed}, so a refusal state is
 * built by fixture and not by a run of handlers that would have to be correct to
 * reach it.
 */
final class LeaveRequestWorld
{
    /** A Monday three weeks ahead of the fixture clock. */
    public const MONDAY = '2026-12-07';

    public const TUESDAY = '2026-12-08';

    public const FRIDAY = '2026-12-11';

    public const SATURDAY = '2026-12-12';

    public const NEXT_MONDAY = '2026-12-14';

    /**
     * @param  array<string, mixed>  $type  overrides of the working-day type
     * @return array{branch: string, employee: string, manager: string, type: string, calendar: string, shift: string}
     */
    public static function make(array $type = [], bool $rostered = true): array
    {
        $tag = uniqid();
        $branch = LeaveSeed::branch();
        $employee = LeaveSeed::actor('rq-employee'.$tag, [LeavePermissions::REQUEST], $branch);
        $manager = LeaveSeed::actor('rq-manager'.$tag, [LeavePermissions::REQUEST_OTHERS], $branch);
        $shift = AttendanceSeed::shift('RQ'.$tag);

        if ($rostered) {
            AttendanceSeed::assignment($employee, $shift, ['weekdays' => [1, 2, 3, 4, 5]]);
        }

        return [
            'branch' => $branch,
            'employee' => $employee,
            'manager' => $manager,
            'shift' => $shift,
            'type' => LeaveSeed::type('RQ-W'.$tag, $type),
            'calendar' => LeaveSeed::type('RQ-C'.$tag, ['counts_as' => 'calendar_day']),
        ];
    }

    /**
     * A request body for the world's employee, the type and the Monday and Tuesday.
     *
     * @param  array<string, string>  $w
     * @param  array<string, mixed>  $over
     * @return array<string, mixed>
     */
    public static function body(array $w, array $over = []): array
    {
        return array_merge([
            'employee_id' => $w['employee'],
            'leave_type_id' => $w['type'],
            'branch_id' => $w['branch'],
            'from_date' => self::MONDAY,
            'to_date' => self::TUESDAY,
        ], $over);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    public static function send(array $fields, ?string $actor): RequestLeaveResult
    {
        return app(RequestLeaveHandler::class)->handle(new RequestLeave($fields, $actor));
    }

    /**
     * Request as the world's employee, for themselves, unless an actor is named.
     *
     * @param  array<string, string>  $w
     * @param  array<string, mixed>  $over
     */
    public static function request(array $w, array $over = [], ?string $actor = null): RequestLeaveResult
    {
        return self::send(self::body($w, $over), $actor ?? $w['employee']);
    }

    /**
     * An entitlement and its balance row, written directly and consistent with each other.
     */
    public static function fund(string $employeeId, string $typeId, string $days, int $year = 2026): void
    {
        LeaveSeed::entry($employeeId, $typeId, 'entitlement', $days, ['period_year' => $year]);
        LeaveSeed::balance($employeeId, $typeId, ['period_year' => $year, 'entitled' => $days, 'available' => $days]);
    }

    /**
     * The five figures of the stored balance row of a triple as floats, or null when it has none.
     *
     * @return array{entitled: float, adjusted: float, taken: float, pending: float, available: float}|null
     */
    public static function figures(string $employeeId, string $typeId, int $year = 2026): ?array
    {
        $row = LeaveSeed::connection()->table('leave_balances')
            ->where('employee_id', $employeeId)->where('leave_type_id', $typeId)->where('period_year', $year)->first();

        if ($row === null) {
            return null;
        }

        return [
            'entitled' => (float) $row->entitled, 'adjusted' => (float) $row->adjusted, 'taken' => (float) $row->taken,
            'pending' => (float) $row->pending, 'available' => (float) $row->available,
        ];
    }

    /**
     * Row counts of everything a request touches.
     *
     * @return array<string, int>
     */
    public static function counts(): array
    {
        $counts = [];

        foreach (['leave_requests', 'leave_request_days', 'leave_ledger_entries', 'leave_balances', 'audit_logs'] as $table) {
            $counts[$table] = LeaveSeed::count($table);
        }

        return $counts;
    }

    /**
     * The only stored request.
     *
     * @return array<string, mixed>
     */
    public static function onlyRequest(): array
    {
        $rows = LeaveSeed::connection()->table('leave_requests')->get();

        return (array) $rows->sole();
    }
}
