<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Rules;

use Flexipos\Hr\Leave\Support\LeaveDays;
use Flexipos\Hr\Leave\Support\LedgerKind;
use LogicException;

/**
 * What each step in a request's life writes to the ledger, pure (T-044 plan
 * Ruling 8, AC-53, D-7, D-20).
 *
 * | Step | Entries |
 * |---|---|
 * | submit | `hold -d` |
 * | approve | `take -d`, `release +d` |
 * | reject, cancel while pending | `release +d` |
 * | cancel or revoke while approved | `restore +d` |
 *
 * `d` is **always the request's own stored days**, read from the locked request
 * row by the caller and never recounted from the roster or the type: a reverse
 * is scoped to what was done (lesson 6). Approval leaves `available` unchanged;
 * that is the table's point and a test proves it.
 *
 * **Whether a step writes anything is decided by the request's own ledger, not
 * by the type's flag.** The caller passes the kinds of the entries the request
 * already has and whether its type uses a balance. A type without a balance has
 * no hold, so nothing is written; a type with one has a hold, so something is.
 * A request whose ledger disagrees with its type, or which has already been
 * through the step, is a `LogicException`: the type's flag is frozen while a
 * request references it (AC-16) and the status guard comes first, so neither
 * can happen. The unique key over request and kind is the last backstop.
 */
final class Transitions
{
    /**
     * Making a request: the hold. Nothing for a type without a balance.
     *
     * @return list<Posting>
     */
    public static function submit(string $requestId, LeaveDays $days, bool $typeRequiresBalance): array
    {
        if (! $typeRequiresBalance) {
            return [];
        }

        return [new Posting(LedgerKind::Hold, $days->negate(), $requestId)];
    }

    /**
     * Approving a pending request: the hold becomes a taking, so `available`
     * does not move.
     *
     * @param  list<LedgerKind>  $existing  the kinds of the request's own ledger entries
     * @return list<Posting>
     *
     * @throws LogicException the ledger disagrees with the type, or the step was already taken
     */
    public static function approve(string $requestId, LeaveDays $days, array $existing, bool $typeRequiresBalance): array
    {
        $hasHold = self::agreeing($existing, $typeRequiresBalance);

        if (! $hasHold) {
            return [];
        }

        self::refuseRepeat($existing, [LedgerKind::Take, LedgerKind::Release]);

        return [
            new Posting(LedgerKind::Take, $days->negate(), $requestId),
            new Posting(LedgerKind::Release, $days, $requestId),
        ];
    }

    /**
     * Rejecting a pending request, or cancelling one while it is pending: the
     * hold is returned.
     *
     * @param  list<LedgerKind>  $existing  the kinds of the request's own ledger entries
     * @return list<Posting>
     *
     * @throws LogicException the ledger disagrees with the type, or the step was already taken
     */
    public static function returnHold(string $requestId, LeaveDays $days, array $existing, bool $typeRequiresBalance): array
    {
        $hasHold = self::agreeing($existing, $typeRequiresBalance);

        if (! $hasHold) {
            return [];
        }

        self::refuseRepeat($existing, [LedgerKind::Take, LedgerKind::Release]);

        return [new Posting(LedgerKind::Release, $days, $requestId)];
    }

    /**
     * Cancelling approved leave, or revoking it: the taken days are restored.
     *
     * @param  list<LedgerKind>  $existing  the kinds of the request's own ledger entries
     * @return list<Posting>
     *
     * @throws LogicException the ledger disagrees with the type, or the step was already taken
     */
    public static function restore(string $requestId, LeaveDays $days, array $existing, bool $typeRequiresBalance): array
    {
        $hasHold = self::agreeing($existing, $typeRequiresBalance);

        if (! $hasHold) {
            return [];
        }

        if (! in_array(LedgerKind::Take, $existing, true)) {
            throw new LogicException('Approved leave of a type with a balance has a taking in its ledger.');
        }

        self::refuseRepeat($existing, [LedgerKind::Restore]);

        return [new Posting(LedgerKind::Restore, $days, $requestId)];
    }

    /**
     * Whether the request's own ledger and its type agree, and whether it has a hold.
     *
     * @param  list<LedgerKind>  $existing
     */
    private static function agreeing(array $existing, bool $typeRequiresBalance): bool
    {
        $hasHold = in_array(LedgerKind::Hold, $existing, true);

        if ($hasHold !== $typeRequiresBalance) {
            throw new LogicException('A request of a type with a balance holds days, and one without holds none; this one disagrees with its type.');
        }

        return $hasHold;
    }

    /**
     * @param  list<LedgerKind>  $existing
     * @param  list<LedgerKind>  $kinds
     */
    private static function refuseRepeat(array $existing, array $kinds): void
    {
        foreach ($kinds as $kind) {
            if (in_array($kind, $existing, true)) {
                throw new LogicException('This request has already been through this step.');
            }
        }
    }

    private function __construct() {}
}
