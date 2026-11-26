<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Features\UpdateEmployeeProfile\UpdateEmployeeProfile;
use Flexipos\Hr\Features\UpdateEmployeeProfile\UpdateEmployeeProfileHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrDocs;
use Flexipos\Hr\Tests\Support\HrSeed;
use Flexipos\Hr\Tests\Support\HrTempFiles;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 QA - AC-83 (no workflow wiring) and a no-op that only reorders keys
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/hr-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    hrEnterTenant();
    HrDocs::bind();
});

afterEach(function () {
    HrTempFiles::cleanup();
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

it('leaves the three manager-style approver types unresolvable and the workflow package free of HR (AC-83)', function () {
    // Read as text: a test of this package cannot import the workflow's classes (deptrac).
    $source = (string) file_get_contents(dirname(__DIR__, 3).'/workflow/src/Definitions/ApproverType.php');
    preg_match('/RESOLVABLE\s*=\s*\[(.*?)\];/s', $source, $resolvable);

    expect($resolvable)->not->toBe([])
        ->and($resolvable[1])->toContain('self::Role')
        ->and($resolvable[1])->not->toContain('ManagerOfRequester')
        ->and($resolvable[1])->not->toContain('DepartmentHead')
        ->and($resolvable[1])->not->toContain('BranchManager');

    $hits = [];
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3).'/workflow/src', \FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        if ($file->getExtension() === 'php' && preg_match('/Contracts\\\\Hr\\\\|Flexipos\\\\Hr\\\\|employee_profiles|departments/', (string) file_get_contents($file->getPathname())) === 1) {
            $hits[] = $file->getPathname();
        }
    }

    expect($hits)->toBe([]);
});

it('treats a request that restates stored objects with their keys reordered as no change at all (AC-48)', function () {
    $actor = HrSeed::actor('qa-prof-manager', HrPermissions::EMPLOYEES_MANAGE);
    $employee = HrSeed::employee('qa-prof-1');
    $address = ['line1' => '1 High Street', 'city' => 'Colombo', 'country' => 'LK'];
    HrSeed::profile($employee, ['address' => json_encode($address), 'phone' => '0771234567']);

    $handler = app(UpdateEmployeeProfileHandler::class);
    $before = (array) HrSeed::connection()->table('employee_profiles')->where('employee_id', $employee)->first();
    $audit = HrSeed::connection()->table('audit_logs')->count();

    $handler->handle(new UpdateEmployeeProfile($employee, [
        'address' => ['country' => 'LK', 'city' => 'Colombo', 'line1' => '  1 High Street  '],
        'phone' => ' 0771234567 ',
    ], $actor));

    $after = (array) HrSeed::connection()->table('employee_profiles')->where('employee_id', $employee)->first();

    expect($after)->toBe($before)
        ->and(HrSeed::connection()->table('audit_logs')->count())->toBe($audit);
});
