<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Rows;

use Flexipos\Hr\Leave\Days\LeaveForAttendance;
use Flexipos\Hr\Leave\Rules\CountedDay;
use Flexipos\Hr\Leave\Support\LeaveDays;
use Flexipos\Hr\Leave\Support\RequestStatus;
use Flexipos\Hr\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Every read and write of the `leave_request_days` table (T-044 plan Ruling 9,
 * AC-5, AC-34, AC-35).
 *
 * **Insert and read only.** The dates a request counts are written once, when
 * the request is made, and never updated or deleted: a rejected or a cancelled
 * request keeps its day rows, and a later roster change never alters a stored
 * request. This class has no `update` and no `delete` (a source rule proves
 * it), and the method name states the lock mode of every read.
 */
class RequestDayRows
{
    /** How many day rows one insert statement carries: far under any engine's bound-parameter limit. */
    private const INSERT_CHUNK = 200;

    public function __construct(private readonly TenantConnection $tenant) {}

    /**
     * One row per counted date, in one statement.
     *
     * @param  list<CountedDay>  $days
     */
    public function insertAll(string $requestId, string $employeeId, array $days): void
    {
        foreach (array_chunk($days, self::INSERT_CHUNK) as $chunk) {
            $this->query()->insert(array_map(
                static fn (CountedDay $day): array => [
                    'leave_request_id' => $requestId,
                    'leave_date' => $day->date,
                    'employee_id' => $employeeId,
                    'quantity' => $day->quantity->toStored(),
                ],
                $chunk,
            ));
        }
    }

    /**
     * A request's counted dates in date order, no lock: the detail read.
     *
     * @return list<array{date: string, quantity: string}>
     */
    public function ofRequestUnlocked(string $requestId): array
    {
        return array_values(array_map(
            static fn (object $row): array => ['date' => substr((string) $row->leave_date, 0, 10), 'quantity' => LeaveDays::fromStored($row->quantity)->toStored()],
            $this->query()
                ->select(['leave_date', 'quantity'])
                ->where('leave_request_id', $requestId)
                ->orderBy('leave_date')
                ->get()
                ->all(),
        ));
    }

    /**
     * The counted dates of an employee's **approved** requests inside an
     * inclusive range, with the request's half-day period and its type's code
     * and paid flag, in date order then request id: what the payroll contract
     * returns (AC-59, AC-60). No lock, and no join to an employee, so a leaver's
     * leave is still read; the type's state is not judged either, so a request
     * under a deactivated type is still returned.
     *
     * The joins to `leave_requests` and `leave_types` are the one place this
     * class names them: the contract needs the status, the period and the type
     * with each date.
     *
     * @return list<object{leave_date: string, leave_request_id: string, employee_id: string, quantity: int|float|string, half_day_period: ?string, leave_type_id: string, code: string, is_paid: int|bool}>
     */
    public function approvedOfEmployeeInRangeUnlocked(string $employeeId, string $from, string $to): array
    {
        return array_values($this->query()
            ->join('leave_requests', 'leave_requests.id', '=', 'leave_request_days.leave_request_id')
            ->join('leave_types', 'leave_types.id', '=', 'leave_requests.leave_type_id')
            ->where('leave_request_days.employee_id', $employeeId)
            ->where('leave_requests.status', RequestStatus::Approved->value)
            ->where('leave_request_days.leave_date', '>=', $from)
            ->where('leave_request_days.leave_date', '<=', $to)
            ->select([
                'leave_request_days.leave_date',
                'leave_request_days.leave_request_id',
                'leave_request_days.employee_id',
                'leave_request_days.quantity',
                'leave_requests.half_day_period',
                'leave_requests.leave_type_id',
                'leave_types.code',
                'leave_types.is_paid',
            ])
            ->orderBy('leave_request_days.leave_date')
            ->orderBy('leave_request_days.leave_request_id')
            ->get()
            ->all());
    }

    /**
     * The counted dates of an employee's **approved** requests inside an
     * inclusive range with what a day needs of each: the quantity, the request's
     * half-day period and its type's paid flag, in date order then request id
     * (T-045 plan Ruling 1, AC-37). **No lock**: the read of
     * {@see LeaveForAttendance}, sound only inside a
     * transaction that already holds the employee's row. Like the payroll read
     * above it joins no employee and judges neither the type's state nor the
     * employee's standing, so a leaver's and a deactivated type's leave is read.
     * It selects no type code, no reason and no note.
     *
     * @return list<object{leave_date: string, leave_request_id: string, quantity: int|float|string, half_day_period: ?string, is_paid: int|bool}>
     */
    public function approvedFactsOfEmployeeInRangeUnlocked(string $employeeId, string $from, string $to): array
    {
        return array_values($this->query()
            ->join('leave_requests', 'leave_requests.id', '=', 'leave_request_days.leave_request_id')
            ->join('leave_types', 'leave_types.id', '=', 'leave_requests.leave_type_id')
            ->where('leave_request_days.employee_id', $employeeId)
            ->where('leave_requests.status', RequestStatus::Approved->value)
            ->where('leave_request_days.leave_date', '>=', $from)
            ->where('leave_request_days.leave_date', '<=', $to)
            ->select([
                'leave_request_days.leave_date',
                'leave_request_days.leave_request_id',
                'leave_request_days.quantity',
                'leave_requests.half_day_period',
                'leave_types.is_paid',
            ])
            ->orderBy('leave_request_days.leave_date')
            ->orderBy('leave_request_days.leave_request_id')
            ->get()
            ->all());
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('leave_request_days');
    }
}
