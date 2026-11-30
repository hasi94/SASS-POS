<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Rows;

use Flexipos\Hr\Leave\Rules\CountedDay;
use Flexipos\Hr\Leave\Support\LeaveDays;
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

    private function query(): Builder
    {
        return $this->tenant->get()->table('leave_request_days');
    }
}
