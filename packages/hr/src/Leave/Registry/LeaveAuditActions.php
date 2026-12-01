<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Registry;

use Flexipos\Hr\Leave\Features\AdjustLeaveBalance\AdjustLeaveBalanceHandler;
use Flexipos\Hr\Leave\Features\ApproveLeave\ApproveLeaveHandler;
use Flexipos\Hr\Leave\Features\CancelLeave\CancelLeaveHandler;
use Flexipos\Hr\Leave\Features\CreateLeaveType\CreateLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\DeactivateLeaveType\DeactivateLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\DeleteLeaveType\DeleteLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\GrantLeaveEntitlement\GrantLeaveEntitlementHandler;
use Flexipos\Hr\Leave\Features\ReactivateLeaveType\ReactivateLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\RejectLeave\RejectLeaveHandler;
use Flexipos\Hr\Leave\Features\RequestLeave\RequestLeaveHandler;
use Flexipos\Hr\Leave\Features\RevokeLeave\RevokeLeaveHandler;
use Flexipos\Hr\Leave\Features\UpdateLeaveType\UpdateLeaveTypeHandler;
use Flexipos\Hr\Registry\HrAuditActions;

/**
 * The audit actions leave's handlers write through `AuditTrail::record()`
 * (T-044 plan Ruling 12, AC-63, D-28).
 *
 * **Built from each handler's own `ACTION` constant, so no literal is
 * copied** (the {@see HrAuditActions} precedent): this list cannot drift from
 * what the handlers actually pass. It **grows with each slice**: the plan's
 * full set of twelve (five leave-type actions, the entitlement and the
 * adjustment, the request and its four decisions) is complete when the last
 * slice lands, and the sweep of step 17 pins the whole set.
 *
 * The module is the same one HR's earlier actions use: leave is part of the
 * `hr` module.
 */
final class LeaveAuditActions
{
    /** The module every action below belongs to. */
    public const MODULE = 'hr';

    public const SUBJECT_TYPE = 'leave_type';

    public const SUBJECT_REQUEST = 'leave_request';

    /** The subject of a grant or an adjustment: the new ledger entry's id (D-51). */
    public const SUBJECT_LEDGER_ENTRY = 'leave_ledger_entry';

    /**
     * @var list<string>
     */
    public const ALL = [
        CreateLeaveTypeHandler::ACTION,
        UpdateLeaveTypeHandler::ACTION,
        DeactivateLeaveTypeHandler::ACTION,
        ReactivateLeaveTypeHandler::ACTION,
        DeleteLeaveTypeHandler::ACTION,
        GrantLeaveEntitlementHandler::ACTION,
        AdjustLeaveBalanceHandler::ACTION,
        RequestLeaveHandler::ACTION,
        ApproveLeaveHandler::ACTION,
        RejectLeaveHandler::ACTION,
        CancelLeaveHandler::ACTION,
        RevokeLeaveHandler::ACTION,
    ];

    private function __construct() {}
}
