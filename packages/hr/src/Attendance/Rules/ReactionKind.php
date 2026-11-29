<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

/**
 * What a recalculation does to an overtime record (T-041 plan section 4, AC-65).
 */
enum ReactionKind: string
{
    /** The record, or its absence, stays as it is. */
    case Nothing = 'nothing';

    /** There was no record and there is overtime: a pending one is created. */
    case Create = 'create';

    /** A pending record takes new minutes and keeps its multiplier. */
    case Update = 'update';

    /** The overtime is gone: the record becomes cancelled with zero minutes. */
    case Cancel = 'cancel';

    /** A decided record whose minutes changed becomes pending again at the new minutes. */
    case Reopen = 'reopen';

    /** A cancelled record whose overtime returned becomes pending again. */
    case Revive = 'revive';
}
