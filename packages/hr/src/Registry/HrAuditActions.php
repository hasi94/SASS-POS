<?php

declare(strict_types=1);

namespace Flexipos\Hr\Registry;

use Flexipos\Hr\Features\CreateDepartment\CreateDepartmentHandler;
use Flexipos\Hr\Features\CreateDesignation\CreateDesignationHandler;
use Flexipos\Hr\Features\CreateEmployeeProfile\CreateEmployeeProfileHandler;
use Flexipos\Hr\Features\DeactivateDepartment\DeactivateDepartmentHandler;
use Flexipos\Hr\Features\DeactivateDesignation\DeactivateDesignationHandler;
use Flexipos\Hr\Features\DeleteDepartment\DeleteDepartmentHandler;
use Flexipos\Hr\Features\DeleteDesignation\DeleteDesignationHandler;
use Flexipos\Hr\Features\GetEmployeeProfile\GetEmployeeProfileHandler;
use Flexipos\Hr\Features\MoveDepartment\MoveDepartmentHandler;
use Flexipos\Hr\Features\ReactivateDepartment\ReactivateDepartmentHandler;
use Flexipos\Hr\Features\ReactivateDesignation\ReactivateDesignationHandler;
use Flexipos\Hr\Features\UpdateDepartment\UpdateDepartmentHandler;
use Flexipos\Hr\Features\UpdateDesignation\UpdateDesignationHandler;
use Flexipos\Hr\Features\UpdateEmployeeProfile\UpdateEmployeeProfileHandler;

/**
 * The audit actions this package's handlers write through
 * `AuditTrail::record()` (T-038 plan Ruling 10, AC-88, T-017 Ruling 3).
 *
 * **Built from each handler's own `ACTION` constant, so no literal is
 * copied** (the finance precedent): this list cannot drift from what the
 * handlers actually pass. It grows with each slice; the plan's full set of
 * eighteen is complete when the profile and document slices land.
 */
final class HrAuditActions
{
    /** The module every action below belongs to. */
    public const MODULE = 'hr';

    public const SUBJECT_DEPARTMENT = 'department';

    public const SUBJECT_DESIGNATION = 'designation';

    public const SUBJECT_PROFILE = 'employee_profile';

    public const SUBJECT_DOCUMENT = 'employee_document';

    /**
     * @var list<string>
     */
    public const ALL = [
        CreateDepartmentHandler::ACTION,
        UpdateDepartmentHandler::ACTION,
        MoveDepartmentHandler::ACTION,
        DeactivateDepartmentHandler::ACTION,
        ReactivateDepartmentHandler::ACTION,
        DeleteDepartmentHandler::ACTION,
        CreateDesignationHandler::ACTION,
        UpdateDesignationHandler::ACTION,
        DeactivateDesignationHandler::ACTION,
        ReactivateDesignationHandler::ACTION,
        DeleteDesignationHandler::ACTION,
        CreateEmployeeProfileHandler::ACTION,
        UpdateEmployeeProfileHandler::ACTION,
        GetEmployeeProfileHandler::ACTION,
    ];

    private function __construct() {}
}
