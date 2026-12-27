<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Exceptions;

/**
 * The closed refusal vocabulary {@see PayrollRefused} carries (T-048 AC-9, D-40).
 *
 * Exactly thirty-three cases, in the order of AC-9. Every case is a stable
 * snake_case identifier a client may switch on, so a rename is a coordinated
 * edit and `PayrollRefusalTest` pins the set in both directions. T-048 declares
 * and pins all thirty-three, including the six only a salary operation can
 * raise (T-050), so the set never moves in T-050. A criterion that proves a
 * refusal asserts the cause, never just "refused". No code is reused for a
 * different meaning.
 */
enum PayrollRefusal: string
{
    /** A field is missing, malformed, over-long or not one of the accepted values (names the field). */
    case Validation = 'validation';

    /** A body names a key the operation does not define (names every offending key). */
    case UnknownField = 'unknown_field';

    /** The caller lacks the operation's permission key, or is not a live employee (no field, no context). */
    case NotPermitted = 'not_permitted';

    /** A code is not 1 to 20 upper-case letters, digits, "." or "-", starting with a letter or digit. */
    case InvalidCode = 'invalid_code';

    /** The code is held by another row of the same table, live or soft-deleted (context holder_id). */
    case CodeInUse = 'code_in_use';

    /** A money value is not a string of at most fourteen integer digits and four decimals. */
    case InvalidAmount = 'invalid_amount';

    /** A money value that must be above zero is zero in some spelling. */
    case AmountNotPositive = 'amount_not_positive';

    /** A percentage is not a string of at most three integer digits and four decimals. */
    case InvalidPercent = 'invalid_percent';

    /** A percentage is above 100, or a structure line's percentage is not above 0. */
    case PercentOutOfRange = 'percent_out_of_range';

    /** A date is not a real strict Y-m-d between 2000-01-01 and 2099-12-31. */
    case InvalidDate = 'invalid_date';

    /** The pay component does not exist or is soft-deleted. */
    case ComponentNotFound = 'component_not_found';

    /** The salary structure does not exist or is soft-deleted. */
    case StructureNotFound = 'structure_not_found';

    /** The employee does not exist or is soft-deleted (a salary operation, T-050). */
    case EmployeeNotFound = 'employee_not_found';

    /** A new use of an inactive component. */
    case ComponentInactive = 'component_inactive';

    /** A new assignment of an inactive structure (T-050). */
    case StructureInactive = 'structure_inactive';

    /** Reactivation of a row that is already active. */
    case AlreadyActive = 'already_active';

    /** Deactivation of a row that is already inactive. */
    case AlreadyInactive = 'already_inactive';

    /** The row is named by another row and cannot be deleted or have its lines replaced (context counts). */
    case InUse = 'in_use';

    /** A field that cannot change (the code, or a method field while the component is in use). */
    case FieldImmutable = 'field_immutable';

    /** An update named a field that has its own operation. */
    case NotUpdatableHere = 'not_updatable_here';

    /** An earning was given a gross-based calculation (it would be circular). */
    case BaseNotAllowed = 'base_not_allowed';

    /** A line's value does not fit its component's method, or both or neither value was given. */
    case ValueMismatch = 'value_mismatch';

    /** A component is named twice in one set of lines. */
    case DuplicateComponent = 'duplicate_component';

    /** A structure was given more than fifty lines. */
    case TooManyLines = 'too_many_lines';

    /** An actor tried to assign or override their own pay (T-050). */
    case SelfChangeNotAllowed = 'self_change_not_allowed';

    /** A salary row is dated before the latest date of its key (T-050; context latest_effective_from). */
    case BackdatedBeforeLatest = 'backdated_before_latest';

    /** A salary row equals the one already in force (T-050). */
    case NoChange = 'no_change';

    /** The pay lock answered that the date is already consumed by a locked period (T-050). */
    case DayLocked = 'day_locked';

    /** No salary assignment is in force on the date (T-050). */
    case NoSalaryInForce = 'no_salary_in_force';

    /** A calculated figure has fifteen or more integer digits. */
    case AmountTooLarge = 'amount_too_large';

    /** The id of a create or clone is already stored under a different payload. */
    case IdempotencyConflict = 'idempotency_conflict';

    /** The page size is outside 1 to 200. */
    case PageSizeInvalid = 'page_size_invalid';

    /** The pagination cursor is malformed or half a key. */
    case CursorInvalid = 'cursor_invalid';
}
