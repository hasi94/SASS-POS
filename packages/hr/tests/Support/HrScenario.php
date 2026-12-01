<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Support;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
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
use Flexipos\Hr\Profiles\ProfileFields;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Kernel\Files\DocumentStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The scripted scenario of T-038 (Ruling 12, D-50): every operation, enumerated
 * from the operations directory, run in a success shape and a refusal shape,
 * plus the extra shapes the sentinel criterion needs (a refusal that carries
 * the values, a sensitive value offered as a filter, forced failures).
 *
 * One scenario, three readers: `HrScenarioTest` checks the scenario itself,
 * `HrSentinelTest` scans what it produced (AC-59, AC-61) and
 * `HrQueryLogTest` scans the statements it issued (AC-2, AC-91, AC-98, AC-99,
 * AC-101).
 *
 * **The world is seeded before the query window opens**, by direct inserts,
 * so a seed is never mistaken for an operation's statement. The operations
 * run only through their handlers, with the one actor that holds every key
 * (the others are for the extra shapes that need a narrower one).
 *
 * The scripts of every slice are keyed by the slice's directory name, and
 * {@see self::unscripted()} reports an operation with no script: a slice
 * added tomorrow fails the guard until someone scripts it.
 */
final class HrScenario
{
    /** The eight fields AC-59 follows, in the spec's order. */
    public const FIELDS = ['nic', 'passport_no', 'personal_email', 'phone', 'address.line1', 'emergency_contact.phone', 'notes', 'exit_reason'];

    /** A valid ULID no fixture holds. */
    public const ABSENT = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

    /**
     * The values of the baseline run: ordinary, and not the sentinels.
     *
     * @return array<string, string>
     */
    public static function ordinary(): array
    {
        return [
            'nic' => 'ORD-NIC-0000001',
            'passport_no' => 'ORD-PPT-0000001',
            'personal_email' => 'ord-pem-0000001@example.test',
            'phone' => 'ORD-PHN-0000001',
            'address.line1' => 'ORD-ADDR-0000001',
            'emergency_contact.phone' => 'ORD-EPH-0000001',
            'notes' => 'ORD-NOTES-0000001',
            'exit_reason' => 'ORD-EXIT-0000001',
        ];
    }

    /**
     * One candidate set of sentinels, each at least twelve characters and
     * each distinct from the others. The caller moves `$attempt` until the
     * set appears nowhere in the baseline capture.
     *
     * @return array<string, string>
     */
    public static function sentinels(int $attempt): array
    {
        $number = 0x5A3C1F00 + $attempt * 977;

        return [
            'nic' => sprintf('SNTL-NIC-%08X', $number + 1),
            'passport_no' => sprintf('SNTL-PPT-%08X', $number + 2),
            'personal_email' => sprintf('sntl-pem-%08x@example.test', $number + 3),
            'phone' => sprintf('SNTL-PHN-%08X', $number + 4),
            'address.line1' => sprintf('SNTL-ADDR-%08X', $number + 5),
            'emergency_contact.phone' => sprintf('SNTL-EPH-%08X', $number + 6),
            'notes' => sprintf('SNTL-NOTES-%08X', $number + 7),
            'exit_reason' => sprintf('SNTL-EXIT-%08X', $number + 8),
        ];
    }

    /**
     * Seed everything the scripts name, with direct inserts.
     *
     * @return array<string, string> role to id
     */
    public static function world(string $suffix): array
    {
        $store = app(DocumentStore::class);
        $code = strtoupper($suffix);

        $emp = HrSeed::employee("scn-{$suffix}-emp");
        $boss = HrSeed::employee("scn-{$suffix}-boss");
        $branch = HrSeed::branch();

        HrSeed::profile($emp, ['branch_id' => $branch, 'reports_to_employee_id' => $boss]);

        $world = [
            'admin' => HrSeed::admin("scn-{$suffix}-admin"),
            'nobody' => HrSeed::nobody("scn-{$suffix}-nobody"),
            'viewer' => HrSeed::actor("scn-{$suffix}-viewer", HrPermissions::EMPLOYEES_VIEW),
            'branch' => $branch,
            'emp' => $emp,
            'boss' => $boss,
            'fresh' => HrSeed::employee("scn-{$suffix}-fresh"),
            'fresh2' => HrSeed::employee("scn-{$suffix}-fresh2"),
            'fresh3' => HrSeed::employee("scn-{$suffix}-fresh3"),
            'dept' => HrSeed::department("{$code}-D1"),
            'dept_move' => HrSeed::department("{$code}-D2"),
            'dept_parent' => HrSeed::department("{$code}-D3"),
            'dept_deact' => HrSeed::department("{$code}-D4"),
            'dept_react' => HrSeed::department("{$code}-D5", ['is_active' => false]),
            'dept_del' => HrSeed::department("{$code}-D6"),
            'desig' => HrSeed::designation("{$code}-G1"),
            'desig_deact' => HrSeed::designation("{$code}-G2"),
            'desig_react' => HrSeed::designation("{$code}-G3", ['is_active' => false]),
            'desig_del' => HrSeed::designation("{$code}-G4"),
            'doc' => HrDocs::seed($store, $emp, ['title' => 'Seeded '.$suffix]),
            'doc_del' => HrDocs::seed($store, $emp, ['title' => 'Delete me '.$suffix]),
            'doc_tamper' => HrDocs::seed($store, $emp, ['title' => 'Tampered '.$suffix, 'checksum' => str_repeat('0', 64)]),
            'code' => $code,
            'suffix' => $suffix,
        ];

        return $world;
    }

    /**
     * The body of a profile write carrying all eight values.
     *
     * @param  array<string, string>  $v
     * @return array<string, mixed>
     */
    public static function body(array $v): array
    {
        return [
            'nic' => $v['nic'],
            'passport_no' => $v['passport_no'],
            'personal_email' => $v['personal_email'],
            'phone' => $v['phone'],
            'address' => ['line1' => $v['address.line1'], 'city' => 'Colombo'],
            'emergency_contact' => ['name' => 'Next of kin', 'phone' => $v['emergency_contact.phone']],
            'notes' => $v['notes'],
            'exit_reason' => $v['exit_reason'],
        ];
    }

    /**
     * Success and refusal for every slice, by the slice's directory name.
     *
     * `carrier` marks the one success that returns the sensitive values: it
     * is the only permitted carrier (AC-59 sink 4).
     *
     * @param  array<string, string>  $w
     * @param  array<string, string>  $v
     * @return array<string, array{success: Closure(): mixed, refusal: Closure(): mixed, reason: HrRefusal, carrier: bool}>
     */
    public static function scripts(array $w, array $v): array
    {
        $a = $w['admin'];
        $absent = self::ABSENT;
        $suffix = $w['suffix'];
        $code = $w['code'];
        $body = self::body($v);

        $entry = static fn (Closure $success, Closure $refusal, HrRefusal $reason, bool $carrier = false): array => [
            'success' => $success, 'refusal' => $refusal, 'reason' => $reason, 'carrier' => $carrier,
        ];

        return [
            'AddEmployeeDocument' => $entry(
                fn () => app(AddEmployeeDocumentHandler::class)->handle(new AddEmployeeDocument($w['emp'], ['type' => 'contract', 'title' => 'Contract '.$suffix], HrDocs::staged(HrDocs::pdf('add-'.$suffix), 'add.pdf'), $a)),
                fn () => app(AddEmployeeDocumentHandler::class)->handle(new AddEmployeeDocument($w['emp'], ['type' => 'bogus', 'title' => 'x'], HrDocs::staged(), $a)),
                HrRefusal::Validation,
            ),
            'CreateDepartment' => $entry(
                fn () => app(CreateDepartmentHandler::class)->handle(new CreateDepartment(['code' => "{$code}-N1", 'name' => 'Created '.$suffix], $a)),
                fn () => app(CreateDepartmentHandler::class)->handle(new CreateDepartment(['code' => '', 'name' => ''], $a)),
                HrRefusal::Validation,
            ),
            'CreateDesignation' => $entry(
                fn () => app(CreateDesignationHandler::class)->handle(new CreateDesignation(['code' => "{$code}-N2", 'name' => 'Created '.$suffix, 'level' => 3], $a)),
                fn () => app(CreateDesignationHandler::class)->handle(new CreateDesignation([], $a)),
                HrRefusal::Validation,
            ),
            'CreateEmployeeProfile' => $entry(
                fn () => app(CreateEmployeeProfileHandler::class)->handle(new CreateEmployeeProfile($w['fresh'], ['branch_id' => $w['branch'], 'employment_type' => 'permanent', 'joining_date' => '2024-01-01'] + $body, $a)),
                fn () => app(CreateEmployeeProfileHandler::class)->handle(new CreateEmployeeProfile($w['fresh3'], ['branch_id' => $w['branch'], 'employment_type' => 'permanent', 'joining_date' => 'not-a-date'] + $body, $a)),
                HrRefusal::Validation,
            ),
            'DeactivateDepartment' => $entry(
                fn () => app(DeactivateDepartmentHandler::class)->handle(new DeactivateDepartment($w['dept_deact'], $a)),
                fn () => app(DeactivateDepartmentHandler::class)->handle(new DeactivateDepartment($absent, $a)),
                HrRefusal::NotFound,
            ),
            'DeactivateDesignation' => $entry(
                fn () => app(DeactivateDesignationHandler::class)->handle(new DeactivateDesignation($w['desig_deact'], $a)),
                fn () => app(DeactivateDesignationHandler::class)->handle(new DeactivateDesignation($absent, $a)),
                HrRefusal::NotFound,
            ),
            'DeleteDepartment' => $entry(
                fn () => app(DeleteDepartmentHandler::class)->handle(new DeleteDepartment($w['dept_del'], $a)),
                fn () => app(DeleteDepartmentHandler::class)->handle(new DeleteDepartment($absent, $a)),
                HrRefusal::NotFound,
            ),
            'DeleteDesignation' => $entry(
                fn () => app(DeleteDesignationHandler::class)->handle(new DeleteDesignation($w['desig_del'], $a)),
                fn () => app(DeleteDesignationHandler::class)->handle(new DeleteDesignation($absent, $a)),
                HrRefusal::NotFound,
            ),
            'DeleteEmployeeDocument' => $entry(
                fn () => app(DeleteEmployeeDocumentHandler::class)->handle(new DeleteEmployeeDocument($w['doc_del'], $a)),
                fn () => app(DeleteEmployeeDocumentHandler::class)->handle(new DeleteEmployeeDocument($absent, $a)),
                HrRefusal::NotFound,
            ),
            'DownloadEmployeeDocument' => $entry(
                fn () => self::download($w['doc'], $a),
                fn () => self::download($absent, $a),
                HrRefusal::NotFound,
            ),
            'GetDepartment' => $entry(
                fn () => app(GetDepartmentHandler::class)->handle(new GetDepartment($w['dept'], $a)),
                fn () => app(GetDepartmentHandler::class)->handle(new GetDepartment($absent, $a)),
                HrRefusal::NotFound,
            ),
            'GetDepartmentTree' => $entry(
                fn () => app(GetDepartmentTreeHandler::class)->handle(new GetDepartmentTree($a)),
                fn () => app(GetDepartmentTreeHandler::class)->handle(new GetDepartmentTree($w['nobody'])),
                HrRefusal::NotPermitted,
            ),
            'GetDesignation' => $entry(
                fn () => app(GetDesignationHandler::class)->handle(new GetDesignation($w['desig'], $a)),
                fn () => app(GetDesignationHandler::class)->handle(new GetDesignation($absent, $a)),
                HrRefusal::NotFound,
            ),
            'GetEmployeeDocument' => $entry(
                fn () => app(GetEmployeeDocumentHandler::class)->handle(new GetEmployeeDocument($w['doc'], $a)),
                fn () => app(GetEmployeeDocumentHandler::class)->handle(new GetEmployeeDocument($absent, $a)),
                HrRefusal::NotFound,
            ),
            // The success shape is the sensitive one (the flag true and both keys),
            // so it is the one audited read, and the one permitted carrier.
            'GetEmployeeProfile' => $entry(
                fn () => app(GetEmployeeProfileHandler::class)->handle(new GetEmployeeProfile($w['emp'], true, $a)),
                fn () => app(GetEmployeeProfileHandler::class)->handle(new GetEmployeeProfile($w['emp'], 'true', $a)),
                HrRefusal::Validation,
                true,
            ),
            'ListDepartments' => $entry(
                fn () => app(ListDepartmentsHandler::class)->handle(new ListDepartments([], 10, null, $a)),
                fn () => app(ListDepartmentsHandler::class)->handle(new ListDepartments([], 0, null, $a)),
                HrRefusal::PageSizeInvalid,
            ),
            'ListDesignations' => $entry(
                fn () => app(ListDesignationsHandler::class)->handle(new ListDesignations([], 10, null, $a)),
                fn () => app(ListDesignationsHandler::class)->handle(new ListDesignations([], 0, null, $a)),
                HrRefusal::PageSizeInvalid,
            ),
            'ListDirectReports' => $entry(
                fn () => app(ListDirectReportsHandler::class)->handle(new ListDirectReports($w['boss'], 10, null, $a)),
                fn () => app(ListDirectReportsHandler::class)->handle(new ListDirectReports($w['boss'], 0, null, $a)),
                HrRefusal::PageSizeInvalid,
            ),
            'ListEmployeeDocuments' => $entry(
                fn () => app(ListEmployeeDocumentsHandler::class)->handle(new ListEmployeeDocuments($w['emp'], [], 10, null, $a)),
                fn () => app(ListEmployeeDocumentsHandler::class)->handle(new ListEmployeeDocuments($w['emp'], [], 0, null, $a)),
                HrRefusal::PageSizeInvalid,
            ),
            'ListEmployeeProfiles' => $entry(
                fn () => app(ListEmployeeProfilesHandler::class)->handle(new ListEmployeeProfiles([], 10, null, $a)),
                fn () => app(ListEmployeeProfilesHandler::class)->handle(new ListEmployeeProfiles([], 0, null, $a)),
                HrRefusal::PageSizeInvalid,
            ),
            'ListExpiringDocuments' => $entry(
                fn () => app(ListExpiringDocumentsHandler::class)->handle(new ListExpiringDocuments(30, true, 10, null, $a)),
                fn () => app(ListExpiringDocumentsHandler::class)->handle(new ListExpiringDocuments(0, false, 10, null, $a)),
                HrRefusal::Validation,
            ),
            'MoveDepartment' => $entry(
                fn () => app(MoveDepartmentHandler::class)->handle(new MoveDepartment($w['dept_move'], $w['dept_parent'], $a)),
                fn () => app(MoveDepartmentHandler::class)->handle(new MoveDepartment($absent, $w['dept_parent'], $a)),
                HrRefusal::NotFound,
            ),
            'ReactivateDepartment' => $entry(
                fn () => app(ReactivateDepartmentHandler::class)->handle(new ReactivateDepartment($w['dept_react'], $a)),
                fn () => app(ReactivateDepartmentHandler::class)->handle(new ReactivateDepartment($absent, $a)),
                HrRefusal::NotFound,
            ),
            'ReactivateDesignation' => $entry(
                fn () => app(ReactivateDesignationHandler::class)->handle(new ReactivateDesignation($w['desig_react'], $a)),
                fn () => app(ReactivateDesignationHandler::class)->handle(new ReactivateDesignation($absent, $a)),
                HrRefusal::NotFound,
            ),
            'UpdateDepartment' => $entry(
                fn () => app(UpdateDepartmentHandler::class)->handle(new UpdateDepartment($w['dept'], ['name' => 'Renamed '.$suffix], $a)),
                fn () => app(UpdateDepartmentHandler::class)->handle(new UpdateDepartment($absent, ['name' => 'Renamed'], $a)),
                HrRefusal::NotFound,
            ),
            'UpdateDesignation' => $entry(
                fn () => app(UpdateDesignationHandler::class)->handle(new UpdateDesignation($w['desig'], ['name' => 'Renamed '.$suffix], $a)),
                fn () => app(UpdateDesignationHandler::class)->handle(new UpdateDesignation($absent, ['name' => 'Renamed'], $a)),
                HrRefusal::NotFound,
            ),
            'UpdateEmployeeDocument' => $entry(
                fn () => app(UpdateEmployeeDocumentHandler::class)->handle(new UpdateEmployeeDocument($w['doc'], ['title' => 'Renamed '.$suffix], $a)),
                fn () => app(UpdateEmployeeDocumentHandler::class)->handle(new UpdateEmployeeDocument($absent, ['title' => 'Renamed'], $a)),
                HrRefusal::NotFound,
            ),
            'UpdateEmployeeProfile' => $entry(
                fn () => app(UpdateEmployeeProfileHandler::class)->handle(new UpdateEmployeeProfile($w['emp'], $body, $a)),
                fn () => app(UpdateEmployeeProfileHandler::class)->handle(new UpdateEmployeeProfile($w['fresh3'], $body, $a)),
                HrRefusal::ProfileNotFound,
            ),
        ];
    }

    /**
     * Slices that are not scripted: a slice in the directory with no entry.
     *
     * @param  list<string>  $slices
     * @param  array<string, mixed>  $scripts
     * @return list<string>
     */
    public static function unscripted(array $slices, array $scripts): array
    {
        $missing = [];

        foreach ($slices as $slice) {
            $entry = $scripts[$slice] ?? null;

            if (! is_array($entry) || ! ($entry['success'] ?? null) instanceof Closure || ! ($entry['refusal'] ?? null) instanceof Closure) {
                $missing[] = "{$slice} has no script with a success and a refusal path";
            }
        }

        return $missing;
    }

    /**
     * The order the scripts run in: the writes first, the reads after, so a
     * read sees what the writes stored.
     *
     * @param  list<string>  $slices
     * @return list<string>
     */
    public static function order(array $slices): array
    {
        usort($slices, static function (string $x, string $y): int {
            $reads = static fn (string $slice): int => str_starts_with($slice, 'Get') || str_starts_with($slice, 'List') ? 1 : 0;

            return [$reads($x), $x] <=> [$reads($y), $y];
        });

        return $slices;
    }

    /**
     * Run the whole scenario once and capture what it produced.
     *
     * @param  array<string, string>  $v  the eight values
     * @return array{world: array<string, string>, records: list<array{label: string, kind: string, expected: string, outcome: string, hr_statements: int}>, perm_before: array<string, int>, perm_after: array<string, int>, access_log_before: int, access_log_after: int, master_before: array<string, int>, master_after: array<string, int>}
     */
    public static function run(HrCapture $capture, HrQueryLog $log, array $v, string $suffix): array
    {
        $world = self::world($suffix);
        $scripts = self::scripts($world, $v);
        $records = [];

        // Taken after the world exists and before the first operation, so the
        // comparison covers every fixture employee and nothing an operation made.
        $permBefore = self::permVersions();
        $accessLogBefore = HrSeed::connection()->table('access_log')->count();
        $masterBefore = self::masterCounts();

        foreach (self::order(array_keys($scripts)) as $slice) {
            $script = $scripts[$slice];

            $records[] = self::attempt($capture, $log, $slice.' success', 'success', 'ok', $script['success'], $script['carrier']);
            $records[] = self::attempt($capture, $log, $slice.' refusal', 'refusal', 'refused:'.$script['reason']->value, $script['refusal']);
        }

        foreach (self::extras($world, $v) as $extra) {
            $records[] = self::attempt($capture, $log, $extra['label'], $extra['kind'], $extra['expected'], $extra['run'], $extra['carrier']);
        }

        return [
            'world' => $world,
            'records' => $records,
            'perm_before' => $permBefore,
            'perm_after' => self::permVersions(),
            'access_log_before' => $accessLogBefore,
            'access_log_after' => HrSeed::connection()->table('access_log')->count(),
            'master_before' => $masterBefore,
            'master_after' => self::masterCounts(),
        ];
    }

    /**
     * Every employee's `perm_version`, by id.
     *
     * @return array<string, int>
     */
    public static function permVersions(): array
    {
        $versions = [];

        foreach (HrSeed::connection()->table('employees')->orderBy('id')->get(['id', 'perm_version']) as $row) {
            $versions[(string) $row->id] = (int) $row->perm_version;
        }

        return $versions;
    }

    /**
     * The row count of every master table.
     *
     * @return array<string, int>
     */
    public static function masterCounts(): array
    {
        $counts = [];

        foreach (Schema::connection('master')->getTables() as $table) {
            $name = (string) $table['name'];

            if (! str_starts_with($name, 'sqlite_')) {
                $counts[$name] = DB::connection('master')->table($name)->count();
            }
        }

        ksort($counts);

        return $counts;
    }

    /**
     * The shapes beyond one success and one refusal per slice.
     *
     * @param  array<string, string>  $w
     * @param  array<string, string>  $v
     * @return list<array{label: string, kind: string, expected: string, run: Closure(): mixed, carrier: bool}>
     */
    public static function extras(array $w, array $v): array
    {
        $a = $w['admin'];
        $body = self::body($v);
        $extras = [];

        $add = static function (string $label, string $kind, string $expected, Closure $run, bool $carrier = false) use (&$extras): void {
            $extras[] = ['label' => $label, 'kind' => $kind, 'expected' => $expected, 'run' => $run, 'carrier' => $carrier];
        };

        $update = static fn (array $fields, ?string $employee = null) => fn () => app(UpdateEmployeeProfileHandler::class)->handle(new UpdateEmployeeProfile($employee ?? $w['emp'], $fields, $a));

        // The directory-detail shapes: these ARE scanned (the sensitive result is the only carrier).
        $add('GetEmployeeProfile directory', 'success', 'ok', fn () => app(GetEmployeeProfileHandler::class)->handle(new GetEmployeeProfile($w['emp'], false, $a)));
        $add('GetEmployeeProfile flag without view_sensitive', 'success', 'ok', fn () => app(GetEmployeeProfileHandler::class)->handle(new GetEmployeeProfile($w['emp'], true, $w['viewer'])));

        // Refusals whose request carries the values.
        $add('CreateEmployeeProfile duplicate', 'refusal', 'refused:profile_exists', fn () => app(CreateEmployeeProfileHandler::class)->handle(new CreateEmployeeProfile($w['emp'], ['branch_id' => $w['branch'], 'employment_type' => 'permanent', 'joining_date' => '2024-01-01'] + $body, $a)));
        $add('UpdateEmployeeProfile identity field', 'refusal', 'refused:not_updatable_here', $update(['first_name' => $v['nic'], 'nic' => $v['nic']]));
        $add('UpdateEmployeeProfile bad shape', 'refusal', 'refused:validation', $update(['address' => ['line1' => $v['address.line1'], 'bogus' => $v['phone']], 'notes' => $v['notes']]));
        $add('UpdateEmployeeProfile not an email', 'refusal', 'refused:validation', $update(['personal_email' => $v['nic'], 'phone' => $v['phone']]));
        $add('UpdateEmployeeProfile date order', 'refusal', 'refused:date_order', $update(['joining_date' => '2024-06-01', 'confirmation_date' => '2024-01-01', 'notes' => $v['notes'], 'exit_reason' => $v['exit_reason']]));

        // A sensitive value offered as a filter, sort or search term (AC-51, AC-59 sink 6).
        $offered = ['nic' => $v['nic'], 'passport_no' => $v['passport_no'], 'personal_email' => $v['personal_email'], 'phone' => $v['phone'], 'address' => $v['address.line1'], 'emergency_contact' => $v['emergency_contact.phone'], 'notes' => $v['notes'], 'exit_reason' => $v['exit_reason'], 'sort' => $v['nic'], 'search' => $v['phone']];

        foreach ($offered as $key => $value) {
            $add("ListEmployeeProfiles filter {$key}", 'filter', 'refused:validation', fn () => app(ListEmployeeProfilesHandler::class)->handle(new ListEmployeeProfiles([$key => $value], 10, null, $a)));
        }

        // The forced failures: the row, the audit row and (for a document) the file exist when it arrives.
        $add('CreateEmployeeProfile forced failure', 'failure', 'threw:RuntimeException', fn () => HrFailingAudit::during(fn () => app(CreateEmployeeProfileHandler::class)->handle(new CreateEmployeeProfile($w['fresh2'], ['branch_id' => $w['branch'], 'employment_type' => 'permanent', 'joining_date' => '2024-01-01'] + $body, $a))));
        $add('UpdateEmployeeProfile forced failure', 'failure', 'threw:RuntimeException', fn () => HrFailingAudit::during($update(['nationality' => 'Forced', 'notes' => $v['notes'], 'exit_reason' => $v['exit_reason'], 'phone' => $v['phone']])));
        $add('AddEmployeeDocument forced failure', 'failure', 'threw:RuntimeException', fn () => HrFailingAudit::during(fn () => app(AddEmployeeDocumentHandler::class)->handle(new AddEmployeeDocument($w['emp'], ['type' => 'contract', 'title' => 'Never kept', 'notes' => 'forced'], HrDocs::staged(HrDocs::pdf('forced-'.$w['suffix']), 'forced.pdf'), $a))));

        // A tampered document: refused, and an error-level log line.
        $add('DownloadEmployeeDocument tampered', 'refusal', 'refused:document_corrupt', fn () => self::download($w['doc_tamper'], $a));

        return $extras;
    }

    /**
     * Download through the real handler and close the stream.
     */
    private static function download(string $documentId, string $actor): mixed
    {
        $result = app(DownloadEmployeeDocumentHandler::class)->handle(new DownloadEmployeeDocument($documentId, $actor));

        if (is_resource($result->stream)) {
            fclose($result->stream);
        }

        return $result;
    }

    /**
     * Run one call, record what happened and capture what it produced.
     *
     * @param  Closure(): mixed  $call
     * @return array{label: string, kind: string, expected: string, outcome: string, hr_statements: int}
     */
    private static function attempt(HrCapture $capture, HrQueryLog $log, string $label, string $kind, string $expected, Closure $call, bool $carrier = false): array
    {
        $mark = count($log->entries);

        try {
            $result = $log->during($call);
            $outcome = 'ok';

            $capture->add($carrier ? 'carrier' : 'returned', self::flatten($result));
        } catch (HrRefused $refused) {
            $outcome = 'refused:'.$refused->reason->value;

            $capture->add($kind === 'filter' ? 'filter_refusals' : 'exceptions', self::describe($refused));
        } catch (Throwable $thrown) {
            $outcome = 'threw:'.(new \ReflectionClass($thrown))->getShortName();

            $capture->add('exceptions', self::describe($thrown));
        }

        $hr = count(array_filter($log->since($mark), static fn (array $entry): bool => HrQueryLog::touchesHrTable($entry['sql'])));

        return ['label' => $label, 'kind' => $kind, 'expected' => $expected, 'outcome' => $outcome, 'hr_statements' => $hr];
    }

    /**
     * Everything an exception can show a reader: its class, its message and,
     * for a refusal, the field and the context.
     */
    public static function describe(Throwable $thrown): string
    {
        $text = $thrown::class.': '.$thrown->getMessage();

        if ($thrown instanceof HrRefused) {
            $text .= ' | field='.(string) $thrown->field.' | context='.json_encode($thrown->context, JSON_PARTIAL_OUTPUT_ON_ERROR);
        }

        if ($thrown->getPrevious() !== null) {
            $text .= ' | previous='.self::describe($thrown->getPrevious());
        }

        return $text;
    }

    /**
     * A returned value as the text a reader of it could see.
     */
    public static function flatten(mixed $value): string
    {
        return (string) json_encode(self::plain($value), JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private static function plain(mixed $value): mixed
    {
        if (is_resource($value)) {
            return '(resource)';
        }

        if (is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::plain($item), $value);
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('c');
        }

        if (is_object($value)) {
            return array_map(static fn (mixed $item): mixed => self::plain($item), get_object_vars($value));
        }

        return $value;
    }

    /**
     * Point the default log channel at a fresh file and return its path.
     */
    public static function redirectLog(): string
    {
        $directory = storage_path('framework'.DIRECTORY_SEPARATOR.'testing');
        File::ensureDirectoryExists($directory);

        $path = $directory.DIRECTORY_SEPARATOR.'hr-scenario-'.bin2hex(random_bytes(6)).'.log';

        config()->set('logging.channels.hr_scenario', ['driver' => 'single', 'path' => $path, 'level' => 'debug']);
        config()->set('logging.default', 'hr_scenario');
        Log::forgetChannel('hr_scenario');

        return $path;
    }

    public static function readLog(string $path): string
    {
        clearstatcache(true, $path);

        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    public static function removeLog(string $path): void
    {
        Log::forgetChannel('hr_scenario');

        if (is_file($path)) {
            unlink($path);
        }
    }

    /**
     * Every column of every table of both databases, as one text per table.
     *
     * The `employee_profiles` columns that legitimately store the values (the
     * sixteen sensitive ones) are the single exception: they are returned as
     * their own text under `exempt` and checked there, not scanned.
     *
     * @return array{tables: list<string>, columns: int, cells: int, text: array<string, string>, exempt: string}
     */
    public static function scanDatabases(): array
    {
        $scan = ['tables' => [], 'columns' => 0, 'cells' => 0, 'text' => [], 'exempt' => ''];

        $connections = ['master' => 'master', 'tenant' => AccessTenantFixture::connectionName()];

        foreach ($connections as $label => $connection) {
            $tables = array_values(array_filter(
                array_map(static fn (array $table): string => (string) $table['name'], Schema::connection($connection)->getTables()),
                static fn (string $name): bool => ! str_starts_with($name, 'sqlite_'),
            ));

            sort($tables);

            foreach ($tables as $table) {
                $columns = array_map(static fn (array $column): string => (string) $column['name'], Schema::connection($connection)->getColumns($table));
                $lines = [];

                foreach (DB::connection($connection)->table($table)->get() as $row) {
                    foreach ((array) $row as $column => $value) {
                        $cell = $table.'.'.$column.'='.($value === null ? '' : (is_scalar($value) ? (string) $value : '(binary)'));

                        if ($label === 'tenant' && $table === 'employee_profiles' && ProfileFields::isSensitive((string) $column)) {
                            $scan['exempt'] .= "\n".$cell;

                            continue;
                        }

                        $lines[] = $cell;
                        $scan['cells']++;
                    }
                }

                $scan['tables'][] = $label.'.'.$table;
                $scan['columns'] += count($columns);
                $scan['text'][$label.'.'.$table] = implode("\n", $lines);
            }
        }

        return $scan;
    }
}
