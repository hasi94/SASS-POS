<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Support;

use Flexipos\Payroll\Salaries\PayLock;

/**
 * A pay lock that records each question it is asked (T-048 AC-32, AC-87; T-050 R-8).
 *
 * It answers yes only for the employee and date it was given, so without them it answers no. Each call also runs a
 * harmless read of `branches`, which no salary write reads itself, so {@see SalaryStatementLog} shows where in the
 * write the question was asked.
 */
final class RecordingPayLock implements PayLock
{
    /** @var list<array{string, string, int}> employee id, date, transaction level of the tenant connection */
    public array $calls = [];

    public function __construct(private readonly ?string $lockedEmployee = null, private readonly ?string $lockedDate = null) {}

    public function isLocked(string $employeeId, string $date): bool
    {
        $connection = PayrollSeed::connection();
        $this->calls[] = [$employeeId, $date, $connection->transactionLevel()];
        $connection->table('branches')->whereRaw('1 = 0')->get();

        return $employeeId === $this->lockedEmployee && $date === $this->lockedDate;
    }
}
