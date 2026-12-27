<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Rules;

/**
 * What makes two sends of one request id "the same request" (T-044 AC-41,
 * AC-42, D-47).
 *
 * The employee, the type, the branch, both dates, the half-day flag and period
 * and the trimmed reason. **Never the actor, never the time**: a retry by
 * somebody else, or a day later, is still a retry. An omitted `is_half_day` is
 * false, which is what the stored row says too.
 *
 * Built from a submitted {@see RequestInput} and from a stored row, so the two
 * sides are compared in one canonical form: ids upper-cased, dates cut to
 * `Y-m-d`, the flag a real boolean, an empty reason the same as none.
 */
final readonly class ReplayPayload
{
    private function __construct(
        private string $employeeId,
        private string $leaveTypeId,
        private string $branchId,
        private string $fromDate,
        private string $toDate,
        private bool $isHalfDay,
        private ?string $halfDayPeriod,
        private ?string $reason,
    ) {}

    public static function of(RequestInput $request): self
    {
        return new self(
            strtoupper($request->employeeId),
            strtoupper($request->leaveTypeId),
            strtoupper($request->branchId),
            $request->fromDate,
            $request->toDate,
            $request->isHalfDay,
            $request->halfDayPeriod?->value,
            $request->reason,
        );
    }

    /**
     * The same payload as a stored `leave_requests` row holds it.
     *
     * @param  array<string, mixed>  $row
     */
    public static function fromRow(array $row): self
    {
        $period = $row['half_day_period'] ?? null;
        $reason = $row['reason'] ?? null;

        return new self(
            strtoupper(self::text($row['employee_id'] ?? null)),
            strtoupper(self::text($row['leave_type_id'] ?? null)),
            strtoupper(self::text($row['branch_id'] ?? null)),
            substr(self::text($row['from_date'] ?? null), 0, 10),
            substr(self::text($row['to_date'] ?? null), 0, 10),
            (bool) ($row['is_half_day'] ?? false),
            $period === null || $period === '' ? null : self::text($period),
            $reason === null || $reason === '' ? null : self::text($reason),
        );
    }

    public function equals(self $other): bool
    {
        return $this->employeeId === $other->employeeId
            && $this->leaveTypeId === $other->leaveTypeId
            && $this->branchId === $other->branchId
            && $this->fromDate === $other->fromDate
            && $this->toDate === $other->toDate
            && $this->isHalfDay === $other->isHalfDay
            && $this->halfDayPeriod === $other->halfDayPeriod
            && $this->reason === $other->reason;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
