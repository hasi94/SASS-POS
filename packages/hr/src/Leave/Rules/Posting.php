<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Rules;

use Flexipos\Hr\Leave\Support\LeaveDays;
use Flexipos\Hr\Leave\Support\LedgerKind;
use LogicException;

/**
 * One ledger entry a decision wants written, before it is written (T-044
 * Ruling 8, AC-53).
 *
 * The pure core produces postings; `LeaveLedger` is the only class that turns
 * them into rows. The constructor holds the ledger's own invariants, so a
 * posting that could not be a legitimate entry cannot exist: a hold and a take
 * lower `available` (negative), a release, a restore and an entitlement raise
 * it (positive), an adjustment moves it either way, and none is zero. A hold, a
 * release, a take and a restore belong to one request; an entitlement and an
 * adjustment belong to none. Only an adjustment carries a note.
 *
 * The entry's own id is optional: a caller that must name the new entry in its
 * audit row (a grant, an adjustment) supplies it; otherwise the ledger writer
 * generates one.
 *
 * A breach is a `LogicException`: the rules in front of this never build one.
 */
final readonly class Posting
{
    public function __construct(
        public LedgerKind $kind,
        public LeaveDays $days,
        public ?string $requestId,
        public ?string $note = null,
        public ?string $id = null,
    ) {
        if ($days->isZero()) {
            throw new LogicException('A ledger entry never moves nothing.');
        }

        $lowers = $kind === LedgerKind::Hold || $kind === LedgerKind::Take;
        $raises = $kind === LedgerKind::Release || $kind === LedgerKind::Restore || $kind === LedgerKind::Entitlement;

        if (($lowers && ! $days->isNegative()) || ($raises && $days->isNegative())) {
            throw new LogicException('A ledger entry of this kind has the wrong sign.');
        }

        $ofRequest = $kind !== LedgerKind::Entitlement && $kind !== LedgerKind::Adjustment;

        if ($ofRequest !== ($requestId !== null)) {
            throw new LogicException('A ledger entry names a request exactly when its kind belongs to one.');
        }

        if ($note !== null && $kind !== LedgerKind::Adjustment) {
            throw new LogicException('Only an adjustment carries a note.');
        }
    }
}
