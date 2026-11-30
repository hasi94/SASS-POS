<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\GetLeaveBalances;

use Flexipos\Contracts\Access\EmployeeStanding;
use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Hr\Attendance\Support\EventLocation;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Leave\Rows\BalanceRows;
use Flexipos\Hr\Leave\Rows\TypeRows;
use Flexipos\Hr\Leave\Support\LeaveLimits;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;

/**
 * Read an employee's balances (T-044 plan step 11, AC-25, D-37, D-48; Ruling 3).
 *
 * **Two keys, by whose balance it is**: the actor's own needs `hr.leave.request`
 * at the branch the caller states; another employee's needs `hr.leave.view`.
 * The permission is asked first and before any read, from the command alone: a
 * malformed employee id is never the actor's own, so it is asked for the view
 * key and a caller without it learns nothing.
 *
 * It returns one row per triple that has a balance row, **inactive types
 * included** (a deactivated type keeps its balances readable; a balance row
 * cannot exist for a soft-deleted type), ordered by year descending then by
 * the type's code. A triple with no row is not returned: it is zero. The
 * figures are the stored row's, which the ledger writer keeps equal to the
 * ledger; no decision reads them.
 *
 * **A soft-deleted employee's balances are readable with the view key** (a
 * leaver's history); an id that names no employee at all is `not_found`. The
 * own-balance read is unchanged.
 */
final class GetLeaveBalancesHandler
{
    /** The key for the actor's own balance, asked at the stated branch. */
    public const PERMISSION = LeavePermissions::REQUEST;

    /** The key for another employee's balance, company-wide. */
    public const PERMISSION_OTHERS = LeavePermissions::VIEW;

    /** @var list<HrRefusal> */
    public const REFUSALS = [HrRefusal::NotPermitted, HrRefusal::Validation, HrRefusal::NotFound];

    public function __construct(
        private readonly Authorize $authorize,
        private readonly EmployeeStandings $employees,
        private readonly BalanceRows $balances,
        private readonly TypeRows $types,
    ) {}

    /**
     * @return list<array<string, mixed>>
     *
     * @throws HrRefused
     */
    public function handle(GetLeaveBalances $query): array
    {
        $actorId = $query->actorId === null ? null : strtoupper($query->actorId);
        $asked = EventLocation::wellFormed($query->employeeId);

        if ($asked !== null && $asked === $actorId) {
            $this->authorize->requireAt($actorId, self::PERMISSION, EventLocation::wellFormed($query->branchId));
        } else {
            $this->authorize->require($actorId, self::PERMISSION_OTHERS);
        }

        $employeeId = Input::id($query->employeeId, 'employee_id');
        $typeId = $query->leaveTypeId === null ? null : Input::id($query->leaveTypeId, 'leave_type_id');
        $year = $query->periodYear === null ? null : Input::integer($query->periodYear, LeaveLimits::YEAR_MIN, LeaveLimits::YEAR_MAX, 'period_year');

        // Another's history stays readable after they leave (W-3): the view key finds a soft-deleted employee, and an id
        // that names nobody is not found. The self-service read keeps the live check: an employee who has left does not act.
        $found = $employeeId === $actorId
            ? $this->employees->standingOf($employeeId) !== EmployeeStanding::Unknown
            : $this->employees->existsIncludingDeleted($employeeId);

        if (! $found) {
            throw Refusals::notFound('employee', 'employee_id');
        }

        $rows = $this->balances->ofEmployeeUnlocked($employeeId, $typeId, $year);
        $codes = $this->types->codesUnlocked(array_values(array_unique(array_map(static fn (object $row): string => (string) $row->leave_type_id, $rows))));

        usort($rows, static function (object $a, object $b) use ($codes): int {
            return [(int) $b->period_year, $codes[(string) $a->leave_type_id] ?? '']
                <=> [(int) $a->period_year, $codes[(string) $b->leave_type_id] ?? ''];
        });

        return array_map(fn (object $row): array => $this->balances->present($row), $rows);
    }
}
