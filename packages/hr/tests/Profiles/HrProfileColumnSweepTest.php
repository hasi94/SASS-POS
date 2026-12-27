<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Profiles;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Features\GetEmployeeProfile\GetEmployeeProfile;
use Flexipos\Hr\Features\GetEmployeeProfile\GetEmployeeProfileHandler;
use Flexipos\Hr\Features\ListDirectReports\ListDirectReports;
use Flexipos\Hr\Features\ListDirectReports\ListDirectReportsHandler;
use Flexipos\Hr\Features\ListEmployeeProfiles\ListEmployeeProfiles;
use Flexipos\Hr\Features\ListEmployeeProfiles\ListEmployeeProfilesHandler;
use Flexipos\Hr\Profiles\ProfileFields;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 17 - the AC-56 sweep: every profile column has one class
|--------------------------------------------------------------------------
|
| The domain is the LIVE table's columns, read from the schema at test time.
| Every one must be in exactly one of sensitive, directory and internal, the
| three lists are pairwise disjoint, no column is left unclassified, and no
| HR read returns an internal column. The classes are printed.
|
| Mutation controls, each one a run of this file: a scratch column offered to
| the rule is reported unclassified; `nic` moved into the directory list
| turns the directory assertions red (and `ListEmployeeProfilesTest`'s thirteen
| keys); `updated_by` moved into the directory list turns the internal
| assertion red.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/hr-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    hrEnterTenant();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * What is wrong with this set of columns against the three classes.
 *
 * @param  list<string>  $columns
 * @param  list<string>  $sensitive
 * @param  list<string>  $directory
 * @param  list<string>  $internal
 * @return list<string>
 */
function profileClassificationProblems(array $columns, array $sensitive, array $directory, array $internal): array
{
    $problems = [];
    $classes = ['sensitive' => $sensitive, 'directory' => $directory, 'internal' => $internal];

    foreach ($columns as $column) {
        $in = array_keys(array_filter($classes, static fn (array $list): bool => in_array($column, $list, true)));

        if ($in === []) {
            $problems[] = "{$column} is unclassified";
        } elseif (count($in) > 1) {
            $problems[] = "{$column} is in more than one class: ".implode(', ', $in);
        }
    }

    foreach ($classes as $name => $list) {
        foreach ($list as $field) {
            if (! in_array($field, $columns, true)) {
                $problems[] = "{$field} is classified {$name} but is not a column";
            }
        }
    }

    return $problems;
}

/**
 * @return list<string>
 */
function profileLiveColumns(): array
{
    return HrSeed::connection()->getSchemaBuilder()->getColumnListing('employee_profiles');
}

it('classifies every live column of employee_profiles in exactly one class, and prints them (AC-56)', function () {
    $columns = profileLiveColumns();

    fwrite(STDOUT, "\nemployee_profiles: ".count($columns)." live columns\n");
    fwrite(STDOUT, '  sensitive ('.count(ProfileFields::SENSITIVE).'): '.implode(', ', ProfileFields::SENSITIVE)."\n");
    fwrite(STDOUT, '  directory ('.count(ProfileFields::DIRECTORY).'): '.implode(', ', ProfileFields::DIRECTORY)."\n");
    fwrite(STDOUT, '  internal  ('.count(ProfileFields::INTERNAL).'): '.implode(', ', ProfileFields::INTERNAL)."\n");

    expect($columns)->not->toBe([])
        ->and(profileClassificationProblems($columns, ProfileFields::SENSITIVE, ProfileFields::DIRECTORY, ProfileFields::INTERNAL))->toBe([])
        ->and(count(ProfileFields::SENSITIVE))->toBe(16)
        ->and(count($columns))->toBe(count(ProfileFields::all()));
});

it('reports a scratch column that nobody classified, and a column in two classes (the mutation controls)', function () {
    // A real column added to this test's copy of the table (a fixture tenant
    // database is a per-test file), read back through the live schema.
    HrSeed::connection()->statement('alter table employee_profiles add column scratch_column text null');

    $columns = profileLiveColumns();

    expect($columns)->toContain('scratch_column')
        ->and(profileClassificationProblems($columns, ProfileFields::SENSITIVE, ProfileFields::DIRECTORY, ProfileFields::INTERNAL))
        ->toBe(['scratch_column is unclassified']);

    // The same table without it is clean: the report is the column's, not the rule's.
    expect(profileClassificationProblems(array_values(array_diff($columns, ['scratch_column'])), ProfileFields::SENSITIVE, ProfileFields::DIRECTORY, ProfileFields::INTERNAL))->toBe([]);

    expect(profileClassificationProblems(array_values(array_diff($columns, ['scratch_column'])), ProfileFields::SENSITIVE, [...ProfileFields::DIRECTORY, 'nic'], ProfileFields::INTERNAL))
        ->toBe(['nic is in more than one class: sensitive, directory']);

    expect(profileClassificationProblems(array_values(array_diff($columns, ['scratch_column'])), ProfileFields::SENSITIVE, [...ProfileFields::DIRECTORY, 'updated_by'], ProfileFields::INTERNAL))
        ->toBe(['updated_by is in more than one class: directory, internal']);
});

it('keeps the three lists apart: no sensitive field in the directory, no internal one in either (AC-56)', function () {
    expect(array_intersect(ProfileFields::SENSITIVE, ProfileFields::DIRECTORY))->toBe([])
        ->and(array_intersect(ProfileFields::SENSITIVE, ProfileFields::INTERNAL))->toBe([])
        ->and(array_intersect(ProfileFields::DIRECTORY, ProfileFields::INTERNAL))->toBe([])
        ->and(ProfileFields::DIRECTORY)->not->toContain('nic')
        ->and(ProfileFields::DIRECTORY)->not->toContain('updated_by');
});

it('returns no internal column and no sensitive key from any HR read at directory level (AC-56, AC-50)', function () {
    $branch = HrSeed::branch();
    $boss = HrSeed::employee('SW-BOSS');
    $subject = HrSeed::employee('SW-1');

    HrSeed::profile($boss, ['branch_id' => $branch]);
    HrSeed::profile($subject, [
        'branch_id' => $branch,
        'reports_to_employee_id' => $boss,
        'nic' => 'SENTINEL-NIC-SWEEP1',
        'created_by' => $boss,
        'updated_by' => $boss,
    ]);

    $viewer = HrSeed::actor('sw-viewer', HrPermissions::EMPLOYEES_VIEW);
    $both = HrSeed::actor('sw-both', HrPermissions::EMPLOYEES_VIEW, HrPermissions::EMPLOYEES_VIEW_SENSITIVE);

    $results = [
        'ListEmployeeProfiles' => app(ListEmployeeProfilesHandler::class)->handle(new ListEmployeeProfiles([], null, null, $viewer))->items,
        'ListDirectReports' => app(ListDirectReportsHandler::class)->handle(new ListDirectReports($boss, null, null, $viewer))->items,
        'GetEmployeeProfile (directory)' => [app(GetEmployeeProfileHandler::class)->handle(new GetEmployeeProfile($subject, true, $viewer))],
        'GetEmployeeProfile (flag, both keys)' => [app(GetEmployeeProfileHandler::class)->handle(new GetEmployeeProfile($subject, true, $both))],
    ];

    foreach ($results as $read => $items) {
        expect($items)->not->toBe([]);

        foreach ($items as $item) {
            foreach (ProfileFields::INTERNAL as $internal) {
                expect(array_key_exists($internal, $item))->toBeFalse("{$read} returned the internal column {$internal}");
            }

            // Only the one both-keys read may carry a sensitive key.
            if ($read !== 'GetEmployeeProfile (flag, both keys)') {
                foreach (ProfileFields::SENSITIVE as $sensitive) {
                    expect(array_key_exists($sensitive, $item))->toBeFalse("{$read} returned the sensitive column {$sensitive}");
                }
            }
        }

        fwrite(STDOUT, sprintf("\n  %-38s %d key(s) per item, no internal column", $read, count($items[0])));
    }

    fwrite(STDOUT, "\n");
});
