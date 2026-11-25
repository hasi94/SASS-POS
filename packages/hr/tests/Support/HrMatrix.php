<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Support;

use Flexipos\Hr\Features\CreateDepartment\CreateDepartment;
use Flexipos\Hr\Features\CreateDepartment\CreateDepartmentHandler;
use Flexipos\Hr\Features\CreateDesignation\CreateDesignation;
use Flexipos\Hr\Features\CreateDesignation\CreateDesignationHandler;
use Flexipos\Hr\Features\DeactivateDepartment\DeactivateDepartment;
use Flexipos\Hr\Features\DeactivateDepartment\DeactivateDepartmentHandler;
use Flexipos\Hr\Features\DeactivateDesignation\DeactivateDesignation;
use Flexipos\Hr\Features\DeactivateDesignation\DeactivateDesignationHandler;
use Flexipos\Hr\Features\DeleteDepartment\DeleteDepartment;
use Flexipos\Hr\Features\DeleteDepartment\DeleteDepartmentHandler;
use Flexipos\Hr\Features\DeleteDesignation\DeleteDesignation;
use Flexipos\Hr\Features\DeleteDesignation\DeleteDesignationHandler;
use Flexipos\Hr\Features\GetDepartment\GetDepartment;
use Flexipos\Hr\Features\GetDepartment\GetDepartmentHandler;
use Flexipos\Hr\Features\GetDepartmentTree\GetDepartmentTree;
use Flexipos\Hr\Features\GetDepartmentTree\GetDepartmentTreeHandler;
use Flexipos\Hr\Features\GetDesignation\GetDesignation;
use Flexipos\Hr\Features\GetDesignation\GetDesignationHandler;
use Flexipos\Hr\Features\ListDepartments\ListDepartments;
use Flexipos\Hr\Features\ListDepartments\ListDepartmentsHandler;
use Flexipos\Hr\Features\ListDesignations\ListDesignations;
use Flexipos\Hr\Features\ListDesignations\ListDesignationsHandler;
use Flexipos\Hr\Features\MoveDepartment\MoveDepartment;
use Flexipos\Hr\Features\MoveDepartment\MoveDepartmentHandler;
use Flexipos\Hr\Features\ReactivateDepartment\ReactivateDepartment;
use Flexipos\Hr\Features\ReactivateDepartment\ReactivateDepartmentHandler;
use Flexipos\Hr\Features\ReactivateDesignation\ReactivateDesignation;
use Flexipos\Hr\Features\ReactivateDesignation\ReactivateDesignationHandler;
use Flexipos\Hr\Features\UpdateDepartment\UpdateDepartment;
use Flexipos\Hr\Features\UpdateDepartment\UpdateDepartmentHandler;
use Flexipos\Hr\Features\UpdateDesignation\UpdateDesignation;
use Flexipos\Hr\Features\UpdateDesignation\UpdateDesignationHandler;

/**
 * One callable per slice for the authorization matrix (T-038 AC-14, plan
 * step 9): the finance shape. It grows with each step, and the matrix test
 * asserts its key set equals the operations directory, so a slice added
 * without a row here fails.
 *
 * Each callable takes the actor and a map of seeded targets and runs the
 * slice with a call that names a real target.
 */
final class HrMatrix
{
    /**
     * Seed the targets every callable may name.
     *
     * @return array{department: string, other: string, designation: string}
     */
    public static function targets(): array
    {
        return [
            'department' => HrSeed::department('T1'),
            'other' => HrSeed::department('T2'),
            'designation' => HrSeed::designation('G1', ['is_active' => false]),
        ];
    }

    /**
     * @return array<string, callable(?string, array{department: string, other: string, designation: string}): mixed>
     */
    public static function slices(): array
    {
        return [
            'CreateDepartment' => fn (?string $a, array $t) => app(CreateDepartmentHandler::class)->handle(new CreateDepartment(['code' => 'X1', 'name' => 'X'], $a)),
            'UpdateDepartment' => fn (?string $a, array $t) => app(UpdateDepartmentHandler::class)->handle(new UpdateDepartment($t['department'], ['name' => 'Y'], $a)),
            'MoveDepartment' => fn (?string $a, array $t) => app(MoveDepartmentHandler::class)->handle(new MoveDepartment($t['department'], $t['other'], $a)),
            'DeactivateDepartment' => fn (?string $a, array $t) => app(DeactivateDepartmentHandler::class)->handle(new DeactivateDepartment($t['department'], $a)),
            'ReactivateDepartment' => fn (?string $a, array $t) => app(ReactivateDepartmentHandler::class)->handle(new ReactivateDepartment($t['department'], $a)),
            'DeleteDepartment' => fn (?string $a, array $t) => app(DeleteDepartmentHandler::class)->handle(new DeleteDepartment($t['department'], $a)),
            'ListDepartments' => fn (?string $a, array $t) => app(ListDepartmentsHandler::class)->handle(new ListDepartments([], null, null, $a)),
            'GetDepartment' => fn (?string $a, array $t) => app(GetDepartmentHandler::class)->handle(new GetDepartment($t['department'], $a)),
            'GetDepartmentTree' => fn (?string $a, array $t) => app(GetDepartmentTreeHandler::class)->handle(new GetDepartmentTree($a)),
            'CreateDesignation' => fn (?string $a, array $t) => app(CreateDesignationHandler::class)->handle(new CreateDesignation(['code' => 'X1', 'name' => 'X', 'level' => 1], $a)),
            'UpdateDesignation' => fn (?string $a, array $t) => app(UpdateDesignationHandler::class)->handle(new UpdateDesignation($t['designation'], ['name' => 'Y'], $a)),
            'DeactivateDesignation' => fn (?string $a, array $t) => app(DeactivateDesignationHandler::class)->handle(new DeactivateDesignation($t['designation'], $a)),
            'ReactivateDesignation' => fn (?string $a, array $t) => app(ReactivateDesignationHandler::class)->handle(new ReactivateDesignation($t['designation'], $a)),
            'DeleteDesignation' => fn (?string $a, array $t) => app(DeleteDesignationHandler::class)->handle(new DeleteDesignation($t['designation'], $a)),
            'ListDesignations' => fn (?string $a, array $t) => app(ListDesignationsHandler::class)->handle(new ListDesignations([], null, null, $a)),
            'GetDesignation' => fn (?string $a, array $t) => app(GetDesignationHandler::class)->handle(new GetDesignation($t['designation'], $a)),
        ];
    }
}
