<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Support;

use Flexipos\Hr\Features\AddEmployeeDocument\AddEmployeeDocument;
use Flexipos\Hr\Features\AddEmployeeDocument\AddEmployeeDocumentHandler;
use Flexipos\Hr\Features\CreateDepartment\CreateDepartment;
use Flexipos\Hr\Features\CreateDepartment\CreateDepartmentHandler;
use Flexipos\Hr\Features\CreateDesignation\CreateDesignation;
use Flexipos\Hr\Features\CreateDesignation\CreateDesignationHandler;
use Flexipos\Hr\Features\CreateEmployeeProfile\CreateEmployeeProfile;
use Flexipos\Hr\Features\CreateEmployeeProfile\CreateEmployeeProfileHandler;
use Flexipos\Hr\Features\DeactivateDepartment\DeactivateDepartment;
use Flexipos\Hr\Features\DeactivateDepartment\DeactivateDepartmentHandler;
use Flexipos\Hr\Features\DeactivateDesignation\DeactivateDesignation;
use Flexipos\Hr\Features\DeactivateDesignation\DeactivateDesignationHandler;
use Flexipos\Hr\Features\DeleteDepartment\DeleteDepartment;
use Flexipos\Hr\Features\DeleteDepartment\DeleteDepartmentHandler;
use Flexipos\Hr\Features\DeleteDesignation\DeleteDesignation;
use Flexipos\Hr\Features\DeleteDesignation\DeleteDesignationHandler;
use Flexipos\Hr\Features\DeleteEmployeeDocument\DeleteEmployeeDocument;
use Flexipos\Hr\Features\DeleteEmployeeDocument\DeleteEmployeeDocumentHandler;
use Flexipos\Hr\Features\DownloadEmployeeDocument\DownloadEmployeeDocument;
use Flexipos\Hr\Features\DownloadEmployeeDocument\DownloadEmployeeDocumentHandler;
use Flexipos\Hr\Features\DownloadEmployeeDocument\DownloadEmployeeDocumentResult;
use Flexipos\Hr\Features\GetDepartment\GetDepartment;
use Flexipos\Hr\Features\GetDepartment\GetDepartmentHandler;
use Flexipos\Hr\Features\GetDepartmentTree\GetDepartmentTree;
use Flexipos\Hr\Features\GetDepartmentTree\GetDepartmentTreeHandler;
use Flexipos\Hr\Features\GetDesignation\GetDesignation;
use Flexipos\Hr\Features\GetDesignation\GetDesignationHandler;
use Flexipos\Hr\Features\GetEmployeeDocument\GetEmployeeDocument;
use Flexipos\Hr\Features\GetEmployeeDocument\GetEmployeeDocumentHandler;
use Flexipos\Hr\Features\GetEmployeeProfile\GetEmployeeProfile;
use Flexipos\Hr\Features\GetEmployeeProfile\GetEmployeeProfileHandler;
use Flexipos\Hr\Features\ListDepartments\ListDepartments;
use Flexipos\Hr\Features\ListDepartments\ListDepartmentsHandler;
use Flexipos\Hr\Features\ListDesignations\ListDesignations;
use Flexipos\Hr\Features\ListDesignations\ListDesignationsHandler;
use Flexipos\Hr\Features\ListDirectReports\ListDirectReports;
use Flexipos\Hr\Features\ListDirectReports\ListDirectReportsHandler;
use Flexipos\Hr\Features\ListEmployeeDocuments\ListEmployeeDocuments;
use Flexipos\Hr\Features\ListEmployeeDocuments\ListEmployeeDocumentsHandler;
use Flexipos\Hr\Features\ListEmployeeProfiles\ListEmployeeProfiles;
use Flexipos\Hr\Features\ListEmployeeProfiles\ListEmployeeProfilesHandler;
use Flexipos\Hr\Features\ListExpiringDocuments\ListExpiringDocuments;
use Flexipos\Hr\Features\ListExpiringDocuments\ListExpiringDocumentsHandler;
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
use Flexipos\Hr\Features\UpdateEmployeeDocument\UpdateEmployeeDocument;
use Flexipos\Hr\Features\UpdateEmployeeDocument\UpdateEmployeeDocumentHandler;
use Flexipos\Hr\Features\UpdateEmployeeProfile\UpdateEmployeeProfile;
use Flexipos\Hr\Features\UpdateEmployeeProfile\UpdateEmployeeProfileHandler;
use Flexipos\Kernel\Files\DocumentStore;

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
     * The document targets need the in-memory store the test bound (its
     * counters are read as deltas around each run, so seeding them is not a
     * call the slice made).
     *
     * @return array{department: string, other: string, designation: string, employee: string, branch: string, document: string, secret: string}
     */
    public static function targets(): array
    {
        $employee = HrSeed::employee('target-emp');
        $store = app(DocumentStore::class);

        return [
            'department' => HrSeed::department('T1'),
            'other' => HrSeed::department('T2'),
            'designation' => HrSeed::designation('G1', ['is_active' => false]),
            'employee' => $employee,
            'branch' => HrSeed::branch(),
            'document' => HrDocs::seed($store, $employee, ['is_confidential' => false]),
            'secret' => HrDocs::seed($store, $employee, ['is_confidential' => true]),
        ];
    }

    /**
     * @return array<string, callable(?string, array{department: string, other: string, designation: string, employee: string, branch: string, document: string, secret: string}): mixed>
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
            'CreateEmployeeProfile' => fn (?string $a, array $t) => app(CreateEmployeeProfileHandler::class)->handle(new CreateEmployeeProfile($t['employee'], ['branch_id' => $t['branch'], 'employment_type' => 'permanent', 'joining_date' => '2024-01-01'], $a)),
            'UpdateEmployeeProfile' => fn (?string $a, array $t) => app(UpdateEmployeeProfileHandler::class)->handle(new UpdateEmployeeProfile($t['employee'], ['gender' => 'f'], $a)),
            'ListEmployeeProfiles' => fn (?string $a, array $t) => app(ListEmployeeProfilesHandler::class)->handle(new ListEmployeeProfiles([], null, null, $a)),
            'GetEmployeeProfile' => fn (?string $a, array $t) => app(GetEmployeeProfileHandler::class)->handle(new GetEmployeeProfile($t['employee'], false, $a)),
            'ListDirectReports' => fn (?string $a, array $t) => app(ListDirectReportsHandler::class)->handle(new ListDirectReports($t['employee'], null, null, $a)),
            'AddEmployeeDocument' => fn (?string $a, array $t) => app(AddEmployeeDocumentHandler::class)->handle(new AddEmployeeDocument($t['employee'], ['type' => 'contract', 'title' => 'Contract'], HrDocs::staged(), $a)),
            'ListEmployeeDocuments' => fn (?string $a, array $t) => app(ListEmployeeDocumentsHandler::class)->handle(new ListEmployeeDocuments($t['employee'], [], null, null, $a)),
            'GetEmployeeDocument' => fn (?string $a, array $t) => app(GetEmployeeDocumentHandler::class)->handle(new GetEmployeeDocument($t['document'], $a)),
            'DownloadEmployeeDocument' => function (?string $a, array $t): DownloadEmployeeDocumentResult {
                $result = app(DownloadEmployeeDocumentHandler::class)->handle(new DownloadEmployeeDocument($t['document'], $a));

                if (is_resource($result->stream)) {
                    fclose($result->stream);
                }

                return $result;
            },
            'UpdateEmployeeDocument' => fn (?string $a, array $t) => app(UpdateEmployeeDocumentHandler::class)->handle(new UpdateEmployeeDocument($t['document'], ['title' => 'Renamed'], $a)),
            'DeleteEmployeeDocument' => fn (?string $a, array $t) => app(DeleteEmployeeDocumentHandler::class)->handle(new DeleteEmployeeDocument($t['document'], $a)),
            'ListExpiringDocuments' => fn (?string $a, array $t) => app(ListExpiringDocumentsHandler::class)->handle(new ListExpiringDocuments(30, false, null, null, $a)),
        ];
    }
}
