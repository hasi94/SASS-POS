<?php

declare(strict_types=1);

namespace Flexipos\Finance\Exceptions;

/**
 * The closed refusal vocabulary {@see FinanceRefused} carries (T-032 spec
 * AC-1 to AC-66, D-25, D-30).
 *
 * Every case is a stable snake_case identifier a client may switch on, so a
 * rename is a coordinated edit. Cases are grouped by the part of the spec
 * that names them. Two published contract vocabularies, `AccountRefusal` and
 * `PeriodRefusal`, are separate: they are what another module sees from
 * `ChartOfAccounts` and `PeriodGate`.
 */
enum FinanceRefusal: string
{
    // Input.

    /** A field is missing, of the wrong type, out of range, over-long, or not accepted here (AC-4, AC-5, AC-8, AC-9). */
    case Validation = 'validation';

    /** The account code is not a well-formed code (AC-2). */
    case InvalidCode = 'invalid_code';

    /** A date is not a real strict `Y-m-d` (AC-32, AC-48). */
    case InvalidDate = 'invalid_date';

    /** An update body named a field that has its own operation (AC-8, D-24). */
    case NotUpdatableHere = 'not_updatable_here';

    /** The caller lacks the permission key (AC-64). */
    case NotPermitted = 'not_permitted';

    /** The page size is outside 1 to 200 (AC-61). */
    case PageSizeInvalid = 'page_size_invalid';

    /** The pagination cursor is malformed (AC-61). */
    case CursorInvalid = 'cursor_invalid';

    // Account fields.

    /** The supplied normal balance differs from the one the type derives (AC-6). */
    case NormalBalanceMismatch = 'normal_balance_mismatch';

    /** The subtype does not belong to the type (AC-7). */
    case SubtypeMismatch = 'subtype_mismatch';

    /** Another account, live or soft-deleted, already has the code (AC-3). */
    case CodeInUse = 'code_in_use';

    /** Another year or period already has the name (AC-34). */
    case NameInUse = 'name_in_use';

    // Hierarchy (AC-10 to AC-15), in the order AC-10 checks them.
    case ParentNotFound = 'parent_not_found';
    case ParentNotLive = 'parent_not_live';
    case ParentInactive = 'parent_inactive';
    case ParentNotHeader = 'parent_not_header';
    case ParentTypeMismatch = 'parent_type_mismatch';
    case DepthExceeded = 'depth_exceeded';
    case Cycle = 'cycle';
    case HasChildren = 'has_children';
    case HasPostings = 'has_postings';
    case TypeChangeRefused = 'type_change_refused';

    // Control and system accounts (AC-16 to AC-19, AC-22).
    case ControlTypeMismatch = 'control_type_mismatch';
    case ControlAccountExists = 'control_account_exists';
    case ControlTypeLocked = 'control_type_locked';
    case CodeLocked = 'code_locked';
    case SystemAccountImmutable = 'system_account_immutable';

    // Lifecycle (AC-20, AC-23, AC-24).
    case AccountNotFound = 'account_not_found';
    case AccountNotLive = 'account_not_live';
    case InUse = 'in_use';
    case AlreadyInactive = 'already_inactive';
    case AlreadyActive = 'already_active';

    // Fiscal years and periods (AC-33, AC-37, AC-38 to AC-46).
    case FiscalYearNotContiguous = 'fiscal_year_not_contiguous';
    case FiscalYearNotFound = 'fiscal_year_not_found';
    case FiscalYearNotOpen = 'fiscal_year_not_open';
    case FiscalYearClosed = 'fiscal_year_closed';
    case FiscalYearInUse = 'fiscal_year_in_use';
    case LaterYearNotOpen = 'later_year_not_open';
    case NotLatestYear = 'not_latest_year';
    case PeriodNotFound = 'period_not_found';
    case NoFiscalPeriod = 'no_fiscal_period';
    case InvalidTransition = 'invalid_transition';
    case StatusChanged = 'status_changed';
    case PeriodOrderViolation = 'period_order_violation';
    case CloseBlocked = 'close_blocked';
    case ReasonRequired = 'reason_required';
    case PeriodsNotClosed = 'periods_not_closed';

    // The journal's read slices (T-033 AC-68, D-37).

    /**
     * No journal entry has the id or the source key asked for (AC-68). The same string as
     * `PostingRefusal::EntryNotFound`, so a caller switches on one code whichever door it came through.
     */
    case EntryNotFound = 'entry_not_found';

    // Cash and bank (T-042 AC-80). Where `PostingRefusal` carries the same string, the meaning is the same.

    /** The body names a key the operation does not define; every offender is named (AC-14, AC-44). */
    case UnknownField = 'unknown_field';

    /** The financial account type is not exactly one lower-case documented value (AC-8). */
    case InvalidType = 'invalid_type';

    /** The type is documented but not accepted yet (AC-8, D-5). */
    case TypeNotSupported = 'type_not_supported';

    /** The ledger account is not an asset of the subtype the financial account type needs, or the offset is not equity (AC-9, AC-19). */
    case LedgerAccountMismatch = 'ledger_account_mismatch';

    /** A live financial account already holds the ledger account (AC-10). */
    case LedgerAccountInUse = 'ledger_account_in_use';

    /** An update names a field that never changes after creation (AC-24, D-7). */
    case FieldImmutable = 'field_immutable';

    /** `allow_negative` cannot be turned off while the balance is below zero (AC-25). */
    case BalanceNegative = 'balance_negative';

    /** An account cannot be deactivated while its balance is not zero (AC-26). */
    case BalanceNotZero = 'balance_not_zero';

    /** A movement names the account, as account or as contra, so it cannot be deleted (AC-29). */
    case HasMovements = 'has_movements';

    /** The transfer id is absent, null or not a 26-character ULID (AC-39). */
    case InvalidTransferId = 'invalid_transfer_id';

    /** Source and destination are one account (AC-40). */
    case SameAccount = 'same_account';

    /** An amount is not a plain non-negative decimal string within the column (AC-20, AC-41). */
    case InvalidAmount = 'invalid_amount';

    /** A transfer amount is zero (AC-41). */
    case AmountNotPositive = 'amount_not_positive';

    /** The source would go below zero and does not allow it (AC-56, AC-64). */
    case InsufficientBalance = 'insufficient_balance';

    /** A transfer id was used before with a different payload (AC-51). */
    case IdempotencyConflict = 'idempotency_conflict';

    /** No transfer has the id asked for (AC-60, AC-67). */
    case TransferNotFound = 'transfer_not_found';

    /** The transfer was reversed before, with another date or reason (AC-60). */
    case AlreadyReversed = 'already_reversed';

    /** A movement of the transfer is reconciled, so the transfer cannot be reversed (AC-65). */
    case TransferReconciled = 'transfer_reconciled';

    /** The reversal reason is over-long, not a string or holds a control character (AC-61). */
    case InvalidReason = 'invalid_reason';

    /** No financial account has the id (AC-24, AC-49). Also published as `FinancialAccountRefusal`. */
    case FinancialAccountNotFound = 'financial_account_not_found';

    /** The financial account is soft-deleted (AC-24, AC-49). Also published as `FinancialAccountRefusal`. */
    case FinancialAccountNotLive = 'financial_account_not_live';

    /** The financial account is deactivated and may not take a movement (AC-28). Also published as `FinancialAccountRefusal`. */
    case FinancialAccountInactive = 'financial_account_inactive';

    /** The branch id is not a 26-character ULID (AC-11). */
    case InvalidBranch = 'invalid_branch';

    /** A named branch does not exist or is deleted (AC-11). */
    case UnknownReference = 'unknown_reference';

    /**
     * The entry belongs to a transfer, which is corrected by its own reversal and not through the journal (plan Q-1, step
     * E4). `field` is `entry_id` and `context` carries the entry's `source_type` and `source_id`.
     */
    case ReversalOwnedBySource = 'reversal_owned_by_source';

    // Bank transactions (T-043 AC-67).

    /** The transaction type is absent, not a string, or not exactly one documented value (T-043 AC-2). */
    case InvalidTransactionType = 'invalid_transaction_type';

    /** The type is documented but written only by another operation: `transfer_in` and `transfer_out` (T-043 AC-2). */
    case TransactionTypeNotSupported = 'transaction_type_not_supported';

    /** The type may not be posted on a financial account of this type (T-043 AC-3). */
    case TransactionTypeNotAllowed = 'transaction_type_not_allowed';

    /** An adjustment's direction is not exactly `in` or `out` (T-043 AC-5). */
    case InvalidDirection = 'invalid_direction';

    /** The counter ledger account is not of a kind the transaction type may post against (T-043 AC-15 to AC-17). */
    case CounterAccountMismatch = 'counter_account_mismatch';

    /** The bank transaction id is absent, null or not a 26-character ULID (T-043 AC-7). */
    case InvalidBankTransactionId = 'invalid_bank_transaction_id';

    /** No stored movement has the id asked for (T-043 AC-41, AC-51). */
    case BankTransactionNotFound = 'bank_transaction_not_found';

    /** The movement has been reconciled, so it cannot be reversed (T-043 AC-46). */
    case TransactionReconciled = 'transaction_reconciled';

    // Expenses (T-046 AC-68).

    /** An expense id is absent, null or not a 26-character ULID (T-046 AC-12). */
    case InvalidExpenseId = 'invalid_expense_id';

    /** No expense has the id asked for (T-046 AC-12). */
    case ExpenseNotFound = 'expense_not_found';

    /** An expense payment id is absent, null or not a 26-character ULID (T-046 AC-32, AC-48). */
    case InvalidExpensePaymentId = 'invalid_expense_payment_id';

    /** No expense payment has the id asked for (T-046 AC-50). */
    case ExpensePaymentNotFound = 'expense_payment_not_found';

    /** The expense's status does not allow the operation; `context` is `{status, allowed}` (T-046 AC-25, AC-27, AC-34). */
    case InvalidExpenseStatus = 'invalid_expense_status';

    /** The actor of an approval or a rejection is the employee who recorded the expense (T-046 AC-24). */
    case SelfApprovalNotAllowed = 'self_approval_not_allowed';

    /** No expense category has the id asked for (T-046 AC-6, AC-13). */
    case ExpenseCategoryNotFound = 'expense_category_not_found';

    /** The expense category is soft-deleted (T-046 AC-6, AC-13). */
    case ExpenseCategoryNotLive = 'expense_category_not_live';

    /** The expense category is deactivated and takes no new expense (T-046 AC-13). */
    case ExpenseCategoryInactive = 'expense_category_inactive';

    /** The ledger account is not an expense account of the operating or other subtype with no control type (T-046 AC-4). */
    case ExpenseAccountMismatch = 'expense_account_mismatch';

    /** An expense of any status names the category, so it cannot be deleted or its account changed (T-046 AC-6, AC-8). */
    case CategoryHasExpenses = 'category_has_expenses';

    // Financial statements (T-049 AC-62).

    /** A range's `from` is after its `to` (T-049 AC-9). `field` names `from` (or `compare_from`). */
    case InvalidRange = 'invalid_range';

    /** A range spans more than 3660 days, `from` to `to` inclusive; `context` is `{days, max}` (T-049 AC-9, D-18). */
    case RangeTooLarge = 'range_too_large';

    /**
     * The ledger account is a header and holds no line (T-049 AC-25). The same string and meaning as the chart's
     * published `AccountRefusal::AccountNotPostable`.
     */
    case AccountNotPostable = 'account_not_postable';

    /** The report offers no branch filter, so `branch_id` is refused; the balance sheet (T-049 AC-11, AC-41, D-8). */
    case BranchFilterNotSupported = 'branch_filter_not_supported';
}
