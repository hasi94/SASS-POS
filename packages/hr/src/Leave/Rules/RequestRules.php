<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Rules;

use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Support\HalfDayPeriod;
use Flexipos\Hr\Leave\Support\LeaveLimits;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;

/**
 * The shape of a leave request and its date rules, pure (T-044 AC-30, AC-32,
 * AC-33, AC-36, Ruling 7 steps 2 and 8).
 *
 * {@see self::parse()} is the **shape** check: it runs before the replay
 * lookup, so a malformed retry never replays (D-52). {@see self::judge()} is
 * the **type and date rules**: it runs after the type is read, in the order the
 * plan fixes, and returns the request's `period_year`. Neither echoes a
 * submitted value.
 */
final class RequestRules
{
    /** @var list<string> */
    public const FIELDS = [
        'id', 'employee_id', 'leave_type_id', 'branch_id', 'from_date', 'to_date', 'is_half_day', 'half_day_period',
        'reason',
    ];

    /** The five fields a request must carry; the other four are optional. */
    private const REQUIRED = ['employee_id', 'leave_type_id', 'branch_id', 'from_date', 'to_date'];

    /**
     * @param  array<array-key, mixed>  $body
     *
     * @throws HrRefused validation, date_order
     */
    public static function parse(array $body): RequestInput
    {
        Fields::only($body, self::FIELDS);

        foreach (self::REQUIRED as $field) {
            if (! array_key_exists($field, $body)) {
                throw HrRefused::validation($field, "The {$field} is required.");
            }
        }

        $employeeId = Input::id($body['employee_id'], 'employee_id');
        $typeId = Input::id($body['leave_type_id'], 'leave_type_id');
        $branchId = Input::id($body['branch_id'], 'branch_id');
        $from = Input::date($body['from_date'], 'from_date');
        $to = Input::date($body['to_date'], 'to_date');

        $isHalfDay = array_key_exists('is_half_day', $body) ? Input::flag($body['is_half_day'], 'is_half_day') : false;
        $period = null;

        if ($isHalfDay) {
            if (! array_key_exists('half_day_period', $body)) {
                throw HrRefused::validation('half_day_period', 'The half_day_period is required for a half day.');
            }

            $period = Input::enum($body['half_day_period'], HalfDayPeriod::class, 'half_day_period');

            if ($from !== $to) {
                throw HrRefused::validation('to_date', 'The to_date must equal the from_date for a half day.');
            }
        } elseif (array_key_exists('half_day_period', $body)) {
            throw HrRefused::validation('half_day_period', 'The half_day_period is accepted only for a half day.');
        }

        $reason = ($body['reason'] ?? null) === null ? null : Input::text($body['reason'], LeaveLimits::REASON_MAX, true, 'reason');
        // An id is optional, but one that is given must be well formed: a null is not "omitted" (the replay key is never guessed).
        $id = array_key_exists('id', $body) ? Input::id($body['id'], 'id') : null;

        if ($from > $to) {
            throw HrRefused::because(HrRefusal::DateOrder, 'The from_date must not be after the to_date.', 'from_date');
        }

        return new RequestInput($id, $employeeId, $typeId, $branchId, $from, $to, $isHalfDay, $period, $reason);
    }

    /**
     * The type and date rules, in the plan's order, naming the first to fail
     * (Ruling 7 step 8): a half day on a type without half days
     * (`is_half_day`), a span above the type's longest (`to_date`), a span
     * above the protective bound (`to_date`), dates in different calendar years
     * (`to_date`), a year beyond the current UTC year plus one (`from_date`, the
     * grant's bound), a start earlier than the branch's date less the backdate
     * allowance (`from_date`). Returns the request's `period_year`.
     *
     * @param  string  $branchToday  the branch's current date, `Y-m-d`
     * @param  int  $currentUtcYear  the UTC year of the injected clock
     *
     * @throws HrRefused validation
     */
    public static function judge(
        RequestInput $request,
        bool $typeAllowsHalfDay,
        ?int $typeMaxConsecutiveDays,
        string $branchToday,
        int $maxBackdateDays,
        int $currentUtcYear,
    ): int {
        if ($request->isHalfDay && ! $typeAllowsHalfDay) {
            throw HrRefused::validation('is_half_day', 'This leave type does not allow half days.');
        }

        $span = $request->span();

        if ($typeMaxConsecutiveDays !== null && $span > $typeMaxConsecutiveDays) {
            throw HrRefused::validation('to_date', 'The request is longer than this leave type allows.');
        }

        if ($span > LeaveLimits::REQUEST_SPAN_MAX) {
            throw HrRefused::validation('to_date', 'The request is longer than '.LeaveLimits::REQUEST_SPAN_MAX.' days.');
        }

        $year = self::yearOf($request->fromDate);

        if ($year !== self::yearOf($request->toDate)) {
            throw HrRefused::validation('to_date', 'A request must fall within one calendar year; make one request for each year.');
        }

        // The same bound as a grant's year: the current UTC year plus LeaveLimits::YEARS_AHEAD, so a request cannot name a
        // year no balance can exist for (S-1).
        if ($year > $currentUtcYear + LeaveLimits::YEARS_AHEAD) {
            throw HrRefused::validation('from_date', 'The from_date is further ahead than is allowed.');
        }

        if ($request->fromDate < WallClock::addDays($branchToday, -$maxBackdateDays)) {
            throw HrRefused::validation('from_date', 'The from_date is further in the past than is allowed.');
        }

        return $year;
    }

    private static function yearOf(string $date): int
    {
        return (int) substr($date, 0, 4);
    }

    private function __construct() {}
}
