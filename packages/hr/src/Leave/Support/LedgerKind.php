<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Support;

/**
 * The kind of a ledger entry (T-044 AC-20, AC-53, D-7).
 *
 * Stored as `leave_ledger_entries.kind`. The days of an entry are signed: a
 * positive amount raises `available`, a negative one lowers it.
 *
 * - `entitlement`: a yearly grant (at most one per employee, type and year).
 * - `adjustment`: a signed correction with a note.
 * - `hold`: a request made, reserving its days (negative).
 * - `release`: a hold returned or converted (positive).
 * - `take`: a request approved, the days taken (negative).
 * - `restore`: approved leave cancelled or revoked (positive).
 */
enum LedgerKind: string
{
    case Entitlement = 'entitlement';

    case Adjustment = 'adjustment';

    case Hold = 'hold';

    case Release = 'release';

    case Take = 'take';

    case Restore = 'restore';
}
