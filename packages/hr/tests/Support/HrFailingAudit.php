<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Support;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Audit\RedactingAuditTrail;
use RuntimeException;

/**
 * The real audit writer that records for real and then throws (T-038 AC-59's
 * forced-failure seam, AC-30, AC-79).
 *
 * Bound under both contracts for one call and restored after it: the row,
 * the audit row and (for a document) the stored file all exist when the
 * failure arrives, so the surrounding transaction is what must undo them,
 * and the exception that comes out is what a sentinel scan reads.
 */
final class HrFailingAudit implements AuditTrail, RedactingAuditTrail
{
    public function __construct(
        private readonly AuditTrail $inner,
        private readonly RedactingAuditTrail $redacting,
    ) {}

    public function record(string $module, ?string $actorId, string $action, string $subjectType, string $subjectId, ?array $before, ?array $after, ?string $branchId = null): void
    {
        $this->inner->record($module, $actorId, $action, $subjectType, $subjectId, $before, $after, $branchId);

        throw new RuntimeException('forced failure after the change and the audit row');
    }

    public function recordRedacted(string $module, ?string $actorId, string $action, string $subjectType, string $subjectId, ?array $before, ?array $after, array $redact, ?string $branchId = null): void
    {
        $this->redacting->recordRedacted($module, $actorId, $action, $subjectType, $subjectId, $before, $after, $redact, $branchId);

        throw new RuntimeException('forced failure after the change and the audit row');
    }

    /**
     * Run `$work` with this wrapper bound, then put the real writers back.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function during(callable $work): mixed
    {
        $audit = app(AuditTrail::class);
        $redacting = app(RedactingAuditTrail::class);

        $failing = new self($audit, $redacting);

        app()->instance(AuditTrail::class, $failing);
        app()->instance(RedactingAuditTrail::class, $failing);

        try {
            return $work();
        } finally {
            app()->instance(AuditTrail::class, $audit);
            app()->instance(RedactingAuditTrail::class, $redacting);
        }
    }
}
