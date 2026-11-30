<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Support;

use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use PDOException;

/**
 * What a failed write of a leave row that binds free text raises instead of the
 * framework's query exception (T-044 plan Ruling 12, AC-64, lesson 7; the
 * T-042 `FinancialAccountWriteFailed` shape, deliberately not shared across
 * packages).
 *
 * The framework's message carries the whole statement with its bindings
 * substituted, and the bindings of a request insert or update are a `reason` or
 * a note, and of a ledger insert a `note`: words a person typed about why they
 * are away. That message must not reach the exception handler and the log. This
 * one carries the table, the operation, the SQLSTATE and the driver code and
 * nothing else: no SQL, no bindings, no driver text, and **no previous
 * exception**, because the previous one holds the same message.
 *
 * What the callers read off the exception survives the replacement:
 *
 * - A duplicate key comes back as a {@see UniqueConstraintViolationException}
 *   (the handlers map the request id's to a replay and the entitlement marker's
 *   to `already_granted`), with the statement withheld and no bindings.
 * - A concurrency error (a deadlock, a lock wait timeout, a locked database) is
 *   still recognised by the framework's own detector, which is what makes the
 *   transaction helper retry once. The detector reads the SQLSTATE code
 *   `40001` or one of its known phrases in the message, so the exception keeps
 *   the SQLSTATE as its code and, when the original was a concurrency error
 *   without that code, names one of those phrases (a constant, never the
 *   driver's own text).
 */
final class LeaveWriteFailed extends PDOException
{
    /** The phrases the framework's detector looks for, by the driver code that raises them. */
    private const PHRASES = [
        1205 => 'Lock wait timeout exceeded; try restarting transaction',
        5 => 'database is locked',
        6 => 'database table is locked',
    ];

    /** Said of any other concurrency error: it is still retried, as it was before the replacement. */
    private const DEADLOCK = 'Deadlock found when trying to get lock; try restarting transaction';

    public readonly string $table;

    public readonly string $operation;

    public readonly ?string $sqlState;

    public readonly ?int $driverCode;

    private function __construct(string $table, string $operation, ?string $sqlState, ?int $driverCode, ?string $phrase)
    {
        $message = sprintf(
            '%s %s failed (SQLSTATE %s, driver code %s).',
            $table,
            $operation,
            $sqlState ?? 'unknown',
            $driverCode === null ? 'unknown' : (string) $driverCode,
        );

        parent::__construct($phrase === null ? $message : $message.' '.$phrase);

        $this->code = $sqlState ?? 0;
        $this->errorInfo = [$sqlState, $driverCode, null];
        $this->table = $table;
        $this->operation = $operation;
        $this->sqlState = $sqlState;
        $this->driverCode = $driverCode;
    }

    /**
     * The exception to throw in place of `$failure`, for the named table and operation.
     */
    public static function from(QueryException $failure, string $table, string $operation): UniqueConstraintViolationException|self
    {
        $info = $failure->errorInfo ?? [];

        $candidate = $info[0] ?? $failure->getCode();
        $sqlState = is_string($candidate) && preg_match('/\A[0-9A-Z]{5}\z/', $candidate) === 1 ? $candidate : null;
        $driverCode = is_int($info[1] ?? null) ? $info[1] : null;

        $phrase = null;

        if ($sqlState !== '40001' && (new ConcurrencyErrorDetector)->causedByConcurrencyError($failure)) {
            $phrase = self::PHRASES[$driverCode ?? -1] ?? self::DEADLOCK;
        }

        $safe = new self($table, $operation, $sqlState, $driverCode, $phrase);

        if ($failure instanceof UniqueConstraintViolationException) {
            return new UniqueConstraintViolationException(
                $failure->getConnectionName(),
                $table.' '.$operation.' (statement withheld)',
                [],
                $safe,
            );
        }

        return $safe;
    }
}
