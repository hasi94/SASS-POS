<?php

declare(strict_types=1);

namespace Flexipos\Hr\Exceptions;

/**
 * The closed refusal vocabulary {@see HrRefused} carries (T-038 spec, the
 * list at the head of the acceptance criteria; D-20).
 *
 * Exactly fifty-one cases: T-038's twenty-seven, T-041's twenty (D-27) and
 * T-044's four (D-29).
 * Every case is a stable snake_case identifier a
 * client may switch on, so a rename is a coordinated edit and `HrRefusalTest`
 * pins the set in both directions. A criterion that proves a refusal asserts
 * the cause, never just "refused".
 */
enum HrRefusal: string
{
    // Input and access.

    /** A field is missing, malformed, over-long, or not accepted here (names the fields). */
    case Validation = 'validation';

    /** The caller lacks the operation's permission key. */
    case NotPermitted = 'not_permitted';

    /** An update named a field that has its own operation, or an identity field access owns (D-21). */
    case NotUpdatableHere = 'not_updatable_here';

    /** The page size is outside 1 to 200 (D-25). */
    case PageSizeInvalid = 'page_size_invalid';

    /** The pagination cursor is malformed, foreign or half a key (D-25). */
    case CursorInvalid = 'cursor_invalid';

    // Lookups and references.

    /** The row, or the employee it belongs to, does not exist or is soft-deleted. */
    case NotFound = 'not_found';

    /** The employee has no profile. */
    case ProfileNotFound = 'profile_not_found';

    /** The employee already has a profile. */
    case ProfileExists = 'profile_exists';

    /** A referenced row does not exist or is soft-deleted. */
    case ReferenceNotFound = 'reference_not_found';

    /** A referenced row exists but is deactivated, so nothing new may point at it. */
    case ReferenceInactive = 'reference_inactive';

    // Uniqueness.

    /** A department or designation code is already used, even by a soft-deleted row. */
    case CodeInUse = 'code_in_use';

    /** A live sibling already has the name. */
    case NameInUse = 'name_in_use';

    // Hierarchy.

    /** A department or a reporting line would point at itself. */
    case SelfReference = 'self_reference';

    /** The change would close a loop. */
    case Cycle = 'cycle';

    /** The result would be deeper than the limit. */
    case DepthExceeded = 'depth_exceeded';

    /** A department still has live children. */
    case HasChildren = 'has_children';

    // Lifecycle and dependents.

    /** Something live still references the row. */
    case InUse = 'in_use';

    /** An employee is still a department head or a manager (access's own list carries the same word, D-43). */
    case HasDependents = 'has_dependents';

    /** Deactivating a row that is already inactive. */
    case AlreadyInactive = 'already_inactive';

    /** Reactivating a row that is already active. */
    case AlreadyActive = 'already_active';

    /** A date falls before the date it must follow. */
    case DateOrder = 'date_order';

    // Documents.

    /** The staged file is empty. */
    case FileEmpty = 'file_empty';

    /** The staged file is over the configured maximum. */
    case FileTooLarge = 'file_too_large';

    /** The detected content type, or the name's extension, is not allowed. */
    case FileTypeNotAllowed = 'file_type_not_allowed';

    /** The employee already holds the maximum number of live documents. */
    case DocumentLimit = 'document_limit';

    /** The document store failed. */
    case StorageUnavailable = 'storage_unavailable';

    /** The row exists but its bytes are missing, foreign or fail their checksum. */
    case DocumentCorrupt = 'document_corrupt';

    // Attendance (T-041 D-27): the twenty cases the clock, corrections, overtime and lock add.

    /** The employee exists but its status is outside access's acting set. */
    case EmployeeNotActive = 'employee_not_active';

    /** The terminal is not active (paused and revoked are not told apart). */
    case TerminalNotActive = 'terminal_not_active';

    /** The event's branch is not the terminal's branch, or not the open session's branch. */
    case BranchMismatch = 'branch_mismatch';

    /** A clock-in while a session is open. */
    case AlreadyClockedIn = 'already_clocked_in';

    /** A clock-out, break start or break end with no open session. */
    case NotClockedIn = 'not_clocked_in';

    /** A break start while on a break. */
    case AlreadyOnBreak = 'already_on_break';

    /** A break end while not on a break. */
    case NotOnBreak = 'not_on_break';

    /** The open session is older than the stale limit, so the hours would be implausible. */
    case SessionStale = 'session_stale';

    /** Inserting the punch at its time would leave the ordered sequence invalid. */
    case SequenceInvalid = 'sequence_invalid';

    /** A device time later than the server clock plus the skew. */
    case TimeInFuture = 'time_in_future';

    /** A device time older than the offline limit. */
    case EventTooOld = 'event_too_old';

    /** The business date is locked by payroll. */
    case DayLocked = 'day_locked';

    /** The event id is already stored with a different payload. */
    case ReplayConflict = 'replay_conflict';

    /** A different id names an employee, type and instant already stored. */
    case DuplicatePunch = 'duplicate_punch';

    /** The employee already holds the most punches one business date may carry. */
    case PunchLimit = 'punch_limit';

    /** An assignment overlaps another of the employee on dates and weekdays. */
    case Overlap = 'overlap';

    /** The decider is the requester or the employee concerned. */
    case SelfApproval = 'self_approval';

    /** The correction or overtime record is no longer pending. */
    case NotPending = 'not_pending';

    /** The range cannot be locked yet. */
    case NotReady = 'not_ready';

    /** A date range or an employee list is outside its bound. */
    case RangeInvalid = 'range_invalid';

    // Leave (T-044 D-29): the four cases balances and decisions add.

    /** The request or a negative adjustment would take the balance below zero on a type that does not allow it. */
    case InsufficientBalance = 'insufficient_balance';

    /** An entitlement already exists for the employee, type and year. */
    case AlreadyGranted = 'already_granted';

    /** Approved leave cannot be cancelled once its first day has begun. */
    case LeaveStarted = 'leave_started';

    /** A revocation asked for a request that is not approved. */
    case NotApproved = 'not_approved';
}
