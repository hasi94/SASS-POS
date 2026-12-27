<?php

use Flexipos\Kernel\Schema\Support\MigrationTree;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\Finder;

/*
|--------------------------------------------------------------------------
| Host test helpers
|--------------------------------------------------------------------------
|
| Pest's BootFiles bootstrapper loads tests/Helpers.php *before* tests/Pest.php
| (see vendor/pestphp/pest/src/Bootstrappers/BootFiles.php's STRUCTURE order),
| on every command including a single-file run, so everything declared here is
| available to Pest.php itself as well as to every test.
|
| Two things live here rather than inside a test file, because more than one
| test file needs them and a bare function declared in whichever file happened
| to be collected first is exactly the trap T-004 FP-164 closes:
|
| - the `toolchain` group registry and its detector (FP-155), and
| - the shared fixture-directory teardown and fixture-name list (FP-155/FP-164).
|
*/

/**
 * Absolute path of the repository root.
 *
 * Computed from this file's own location, not from base_path(): Pest.php calls
 * toolchainGroupFiles() at bootstrap time, before the application container
 * exists, so no framework path helper is available yet.
 */
function toolchainRepositoryRoot(): string
{
    return dirname(__DIR__, 3);
}

/**
 * The canonical `toolchain` group registry.
 *
 * Every test file here spawns a child process that boots a whole tool - Pint,
 * PHPStan, Deptrac, Pest itself, `module:make`, `config:cache`, `route:cache` - and
 * exists to prove that toolchain or generator mechanism works (decision D-37).
 * Measured on 2026-09-29: these files account for 60 % of test-case time across
 * 17 % of the cases, and a filtered child run still performs full collection
 * before filtering, so their cost grows with every test file added anywhere.
 *
 * This list is declared in exactly one place and used twice: tests/Pest.php
 * turns it into the group tag, and ToolchainGroupCoverageTest asserts it still
 * equals the set of files that genuinely spawn. Membership is decided by
 * purpose, never merely by "uses Process::" - see toolchainGroupExemptions().
 *
 * Paths are relative to the repository root, with forward slashes.
 *
 * @return list<string>
 */
function toolchainGroupFiles(): array
{
    return [
        'modules/host/tests/Feature/ConfigCacheGuardTest.php',
        'modules/host/tests/Feature/DeptracBoundaryEnforcementTest.php',
        'modules/host/tests/Feature/GateStepTimerTest.php',
        'modules/host/tests/Feature/HostTestAnalysisEnforcementTest.php',
        'modules/host/tests/Feature/HostTestSuiteCollectionTest.php',
        'modules/host/tests/Feature/PintLintFixRoundTripTest.php',
        'modules/host/tests/Feature/ModuleMakeAtomicGenerationTest.php',
        'modules/host/tests/Feature/QaCacheGuardBranchesTest.php',
        'modules/host/tests/Feature/QaGeneratedModuleTestDiscoveryTest.php',
        'modules/host/tests/Feature/QaHostSuiteCollectionProofTest.php',
        'modules/host/tests/Feature/QaManifestTrustAttackTest.php',
        'modules/host/tests/Feature/QaModuleConnectionRemovalTest.php',
        'modules/host/tests/Feature/QaRegenerationGuardTest.php',
        'modules/host/tests/Feature/QaTestCodeAnalysisCoverageTest.php',
        'modules/host/tests/Feature/QaTestSuiteIsolationTest.php',
        'modules/host/tests/Feature/RouteCachingTest.php',
        // This one polices the list it is on: it spawns Pest children to prove the
        // group declaration binds, so it belongs to the group it describes. Its
        // sibling ToolchainGroupCoverageTest.php spawns nothing and is therefore
        // deliberately absent, so the registry lint runs in test:fast too.
        'modules/host/tests/Feature/ToolchainGroupBindingTest.php',
        // T-038 review round 1: the two cases that make a directory link, which on
        // Windows starts a child process. Split out so their files' other cases stay fast.
        'packages/hr/tests/Documents/HrStagedFileReaderLinkTest.php',
        'packages/kernel/tests/Files/LocalDocumentStoreLinkTest.php',
    ];
}

/**
 * Files that spawn a child process on purpose and are deliberately NOT in the
 * group, so `composer test:fast` still runs them.
 *
 * Decision D-37 and spec AC-5: membership is decided by what a test proves, not
 * by which API it reaches for. QaCredentialSurfaceSweepTest spawns a child to
 * inspect the dump() handler the real application installs - it is a
 * credential-surface proof, and T-003's BUG-1 was found on exactly that
 * surface. The one thing the fast command must never skip is the proof that a
 * tenant password does not leak, so it is exempt by name.
 *
 * Every entry is asserted to exist on disk, so a stale exemption cannot quietly
 * hide a real gap in the registry.
 *
 * @return list<string>
 */
function toolchainGroupExemptions(): array
{
    return [
        'packages/kernel/tests/Feature/QaCredentialSurfaceSweepTest.php',
    ];
}

/**
 * How a child process is started, as literal token => the pattern that finds it.
 *
 * The keys are literal source fragments so a test can build a synthetic source
 * string from them instead of writing one out - a test file containing a real
 * token would otherwise be reported as a spawner by the sweep below.
 *
 * Every function form is matched only as a bare call, never as a method or
 * static call: a naive /\bexec\s*\(/ also matches $pdo->exec('create table
 * ...'), which would sweep the whole tenancy fixture in as a toolchain test.
 * `exec(` also excludes a preceding `function `, so a test double declaring
 * a method literally named exec() (T-026's TenantStatementExecutor seam) is
 * not swept in as a spawner either - it never calls the real builtin.
 *
 * @return array<string, non-empty-string>
 */
function toolchainSpawnTokens(): array
{
    return [
        'Process::' => '/Process::/',
        'proc_open(' => '/(?<![\w$>:])proc_open\s*\(/',
        'shell_exec(' => '/(?<![\w$>:])shell_exec\s*\(/',
        'popen(' => '/(?<![\w$>:])popen\s*\(/',
        'passthru(' => '/(?<![\w$>:])passthru\s*\(/',
        'exec(' => '/(?<![\w$>:]|function\s)exec\s*\(/',
    ];
}

/**
 * Whether a piece of PHP source starts a child process.
 */
function toolchainSourceSpawns(string $source): bool
{
    foreach (toolchainSpawnTokens() as $pattern) {
        if (preg_match($pattern, $source) === 1) {
            return true;
        }
    }

    return false;
}

/**
 * Every *Test.php under every tests directory of a modules/ or packages/
 * package, as absolute paths.
 *
 * The same enumeration QaAssertionShapeGuardTest::qaShapeTestFiles() uses, minus
 * the throwaway packages other tests generate while they run: those come and go
 * inside a single suite run, so including them would make any list built from
 * this one depend on test order.
 *
 * Declared separately from filesSpawningChildProcesses() below because a second
 * registry check needs the same walk without the spawn filter: the probe
 * registry check in HostTestAnalysisEnforcementTest discovers probe-planting
 * functions, and one of the files declaring one (ToolchainGroupCoverageTest)
 * deliberately spawns nothing. One walk, two filters.
 *
 * @return list<string>
 */
function packageTestFiles(): array
{
    $root = toolchainRepositoryRoot();
    $files = [];

    foreach (['modules', 'packages'] as $group) {
        foreach (glob($root.DIRECTORY_SEPARATOR.$group.DIRECTORY_SEPARATOR.'*'.DIRECTORY_SEPARATOR.'tests', GLOB_ONLYDIR) ?: [] as $directory) {
            if (in_array(basename(dirname($directory)), qaFixturePackageNames(), true)) {
                continue;
            }

            foreach (Finder::create()->in($directory)->files()->name('*Test.php') as $file) {
                $files[] = $file->getPathname();
            }
        }
    }

    sort($files);

    return $files;
}

/**
 * Every *Test.php under every tests directory of a modules/ or packages/
 * package whose source starts a child process, relative to the repository root.
 *
 * @return list<string>
 */
function filesSpawningChildProcesses(): array
{
    $root = toolchainRepositoryRoot();
    $spawners = [];

    foreach (packageTestFiles() as $file) {
        if (! toolchainSourceSpawns((string) file_get_contents($file))) {
            continue;
        }

        $spawners[] = str_replace('\\', '/', substr($file, strlen($root) + 1));
    }

    sort($spawners);

    return $spawners;
}

/**
 * The registry the group *should* hold, given a set of spawning files: every
 * spawner that is not exempt.
 *
 * Takes the spawners as an argument rather than calling
 * filesSpawningChildProcesses() itself, so the subtraction can be tested on
 * synthetic input without touching the disk.
 *
 * @param  list<string>  $spawners
 * @return list<string>
 */
function toolchainExpectedGroupFiles(array $spawners): array
{
    $expected = array_values(array_diff($spawners, toolchainGroupExemptions()));

    sort($expected);

    return $expected;
}

/**
 * Which of the given repository-relative paths name no file on disk.
 *
 * Applied to the registry and to the exemption list: a registry entry pointing
 * at a deleted file is a silently shrinking group, and a stale exemption is a
 * hole the registry lint would otherwise not see.
 *
 * @param  list<string>  $paths
 * @return list<string>
 */
function toolchainMissingPaths(array $paths): array
{
    $missing = [];

    foreach ($paths as $path) {
        if (! is_file(toolchainRepositoryRoot().DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path))) {
            $missing[] = $path;
        }
    }

    return $missing;
}

/**
 * Try to remove a fixture directory, allowing for Windows. Never throws.
 *
 * File::deleteDirectory() opens a FilesystemIterator over the directory and then
 * rmdir()s it; on Windows the iterator's handle can outlive the unset, so the
 * files go but the directory stays. `module:make` then refuses the name outright
 * ("... already exists. Nothing was created or modified.") and the next case in
 * the same file fails for a reason that has nothing to do with what it asserts.
 * That is a real, observed flake, not a theory: a cold gate run failed in
 * ModuleRegistryManifestTrustTest, whose eight cases create and delete
 * modules/trustfixture in turn.
 *
 * Retried with a real backoff, not in a tight loop. Measured on this platform:
 * while any handle inside the directory is open, unlink() on the files SUCCEEDS
 * and rmdir() on the directory FAILS; the moment the handle closes, rmdir()
 * succeeds immediately. An immediate second and third pass therefore complete in
 * microseconds and cannot outlast whatever is still holding it - which is exactly
 * what happened: a three-attempt tight loop still lost modules/trustfixture and
 * the flake recurred. gc_collect_cycles() drops a FilesystemIterator that is only
 * reachable through a reference cycle; the sleep covers everything else. The first
 * attempt never sleeps, so the normal case costs nothing.
 *
 * The reasoning started as QaCredentialSurfaceSweepTest::qaCredDeleteFixtureRoot()'s
 * second pass, generalised so the module:make teardowns share it instead of each
 * rediscovering it - and then corrected, because a second pass is demonstrably
 * not enough for the heavier generated-package fixtures.
 *
 * Use this variant, and branch on the result, wherever a teardown has more work
 * to do after the delete - restoring a moved directory, above all. See
 * deleteFixtureDirectory() for why that distinction is load-bearing.
 *
 * @return bool whether the directory is gone
 */
function tryDeleteFixtureDirectory(string $directory): bool
{
    for ($attempt = 0; $attempt < 12; $attempt++) {
        if ($attempt > 0) {
            gc_collect_cycles();

            usleep(50_000);
        }

        File::deleteDirectory($directory);

        clearstatcache();

        if (! File::isDirectory($directory)) {
            return true;
        }
    }

    return false;
}

/**
 * Remove a fixture directory, or fail loudly.
 *
 * The default for an ordinary afterEach whose only job is the delete: a leftover
 * directory would otherwise poison a later test silently.
 *
 * Failure is a thrown RuntimeException rather than an expect() call on purpose:
 * this runs from afterEach hooks of tests whose assertion counts must not
 * change, and a leftover directory has to be loud rather than counted.
 *
 * It throws, so it must never be the first statement of a teardown that still
 * has to put something back. QA BUG-3: ModuleMakeDemoRegenerationTest's finally
 * deleted the regenerated modules/demo and then restored the backup, so one
 * delete failure - exactly the condition this helper exists for - skipped the
 * restore, and the afterEach safety net then saw modules/demo still present,
 * declined to restore, and deleted the backup. That path could destroy the
 * committed module and its only copy together. Reach for
 * tryDeleteFixtureDirectory() on any path like that.
 */
function deleteFixtureDirectory(string $directory): void
{
    if (tryDeleteFixtureDirectory($directory)) {
        return;
    }

    throw new RuntimeException(
        'could not remove the fixture directory '.$directory.'; a later test that generates the same '.
        'name will fail for an unrelated reason. Close any process holding a handle inside it and delete it by hand.'
    );
}

/**
 * The exact names of the throwaway modules this suite generates while
 * it runs (T-002 AC-18, decision D-23).
 *
 * Relocated verbatim from QaToolchainRegistryCoverageTest.php by T-004 FP-164,
 * with no call site changed: two files read it now - the registry-coverage
 * sweep, which must not mistake a fixture for a permanent package needing
 * registration in phpstan.neon.dist/deptrac.yaml, and
 * filesSpawningChildProcesses() above, which must not let a package that exists
 * only for the duration of one test change its result.
 *
 * This used to be `str_contains($name, 'fixture')`, which would also have
 * exempted a legitimately named permanent module - `data-fixtures`, say - from
 * every coverage check in QaToolchainRegistryCoverageTest, silently and forever.
 * An exact list cannot do that: the worst it can do is fail loudly when a new
 * test starts generating a package under a name nobody added here, which is the
 * safe direction to be wrong in.
 *
 * Every test that generates a module must add its exact name here and
 * delete the package in afterEach. Names currently in use, by file:
 * ModuleMakeValidationTest (modulemakefixture, module-make-fixture),
 * QaModuleNameValidationTest (qa-name-fixture), QaGeneratedModuleTestDiscoveryTest
 * (qadiscoveryfixture), QaModuleRegistryContractTest (qabrokenfixture),
 * ModuleMakeGeneratedModuleReachableTest (reachablefixture),
 * UnlistedModuleReturns404Test (unlistedfixture), ModuleRegistryManifestTrustTest
 * (trustfixture), ModuleMakeAtomicGenerationTest (atomicfixture),
 * QaManifestTrustAttackTest (qatrustfixture), QaCacheGuardBranchesTest
 * (qacachefixture).
 *
 * @return list<string>
 */
function qaFixturePackageNames(): array
{
    return [
        'atomicfixture',
        'qa-name-fixture',
        'qaatomicfixture',
        'qabrokenfixture',
        'qacachefixture',
        'qadocfixture',
        'qadiscoveryfixture',
        'qatenancyfixture',
        'qatrustfixture',
        'reachablefixture',
        'module-make-fixture',
        'modulemakefixture',
        'trustfixture',
        'unlistedfixture',
    ];
}

/*
|--------------------------------------------------------------------------
| The table lists of T-008's two schemas
|--------------------------------------------------------------------------
|
| Here rather than in a test file because three files need them - the static
| tree sweep, the master apply and the tenant baseline apply - and a bare
| function declared in whichever file happened to be collected first is the trap
| FP-164 closes: it would make a single-file run fail and a full run pass.
|
| These are the *criteria's* lists, written out once so that a table added to a
| migration tree has to be added here too, in a diff a reviewer sees.
|
*/

/**
 * The master application tables AC-1 governs, plus T-009's four.
 *
 * T-009 step 3 adds `login_history`, `refresh_tokens`, `security_events` and
 * `signing_keys` (AC-50, FP-207), taking the list from seventeen to
 * twenty-one. The four are `docs/database.md` section 4.1's and were absent
 * from the tree; the counts pinned in MigrationTreeDisciplineTest and
 * QaSchemaSignatureInstrumentTest move with them.
 *
 * AC-1 and `docs/database.md` section 4.10 disagree about one name - the design
 * lists `personal_access_tokens`, AC-1 lists `sessions` - and **AC-1 governs**
 * (D-27, D-18): nothing in this task issues an API token, and the stock
 * `sessions` table stays because the shipped `.env.example` names the database
 * session driver and a test pins it. A recount against the design will differ
 * by that one name and that is not a defect.
 *
 * @return list<string>
 */
function masterApplicationTables(): array
{
    return [
        'database_servers',
        'feature_flags',
        'licences',
        'login_history',
        'plan_features',
        'plan_limits',
        'plans',
        'platform_audit_logs',
        'platform_settings',
        // T-019 step 3: the master-side plugin registry and enablement model
        // (docs/database.md section 4.3).
        'plugin_dependencies',
        'plugin_tenant_access',
        'plugin_versions',
        'plugins',
        'refresh_tokens',
        'schema_versions',
        'security_events',
        'signing_keys',
        'subscriptions',
        'tenant_databases',
        'tenant_feature_flags',
        'tenant_migration_jobs',
        'tenant_migration_runs',
        'tenant_plugins',
        // T-026 step 1: the resumable provisioning run (docs/database.md
        // section 4.7).
        'tenant_provisioning_runs',
        'tenant_provisioning_steps',
        'tenant_users',
        'tenants',
        'users',
    ];
}

/**
 * The Laravel system tables the master tree creates: seven of AC-1's eight.
 *
 * `migrations` is the eighth and is deliberately absent - the framework creates
 * it itself before it runs the first migration, so a tree that created it would
 * fail on the statement that records it.
 *
 * @return list<string>
 */
function masterSystemTables(): array
{
    return [
        'cache',
        'cache_locks',
        'failed_jobs',
        'job_batches',
        'jobs',
        'password_reset_tokens',
        'sessions',
    ];
}

/**
 * The six tables of the tenant baseline (AC-23).
 *
 * `migrations` is Laravel's own and is created by the runner, for the same
 * reason it is absent from the master list. There is **no projection-state
 * table and no claim-mark column** (D-1): `docs/patterns.md` section 5 requires
 * a measurement before a projection exists and there is none, and the mark the
 * first relay needs is already served by the (status, occurred_at) index.
 *
 * @return list<string>
 */
function tenantBaselineTables(): array
{
    return [
        'audit_logs',
        'number_sequences',
        'outbox_events',
        'schema_meta',
        'settings',
        'settings_registry',
    ];
}

/**
 * Every table the shipped tenant tree creates: T-008's baseline six plus
 * T-010's eight plus T-014's five (branches, locations, terminals, devices,
 * terminal_credentials) plus T-017's one (audit_logs_archive).
 *
 * **Two concepts, deliberately not one list** (T-010 Ruling 2). Three sites
 * read "the whole tree" and three read "the baseline", and until T-010 those
 * were the same set, so one helper answered both. Widening
 * {@see tenantBaselineTables()} to fourteen would have made its own name
 * false; it keeps its six and is accurate for the first time, and the
 * whole-tree sites moved here.
 *
 * @return list<string>
 */
function tenantTreeTables(): array
{
    $tables = array_merge(tenantBaselineTables(), [
        'access_log',
        'audit_logs_archive',
        'branches',
        // T-027 step 3: the twelve catalog tables (docs/database.md section
        // 6.3).
        'brands',
        'categories',
        'devices',
        'employee_branches',
        'employee_permissions',
        'employee_roles',
        'employees',
        // T-021 AC-26: the idempotency store (docs/database.md section 6.21).
        'idempotency_keys',
        'locations',
        'modifier_groups',
        'modifiers',
        'permissions',
        // T-019 step 4: the tenant-side plugin data tables
        // (docs/database.md section 6.20).
        'plugin_execution_logs',
        'plugin_migrations',
        'plugin_settings',
        'product_barcodes',
        'product_branches',
        'product_components',
        'product_locations',
        'product_modifier_groups',
        'products',
        'role_permissions',
        'roles',
        'terminal_credentials',
        'terminals',
        'unit_conversions',
        'units',
        // T-020 step 3: the five workflow-engine tables (docs/database.md
        // section 6.15).
        'workflow_definitions',
        'workflow_events',
        'workflow_instances',
        'workflow_steps',
        'workflow_tasks',
        // T-028 step 3: the eight customer tables (docs/database.md section
        // 6.9).
        'customer_groups',
        'customers',
        'customer_addresses',
        'customer_ledger',
        'loyalty_programs',
        'loyalty_transactions',
        'customer_notes',
        'customer_communications',
        // T-029 step 2: the nine pricing and tax tables (docs/database.md
        // section 6.4).
        'tax_authorities',
        'taxes',
        'tax_rates',
        'tax_groups',
        'tax_group_taxes',
        'price_lists',
        'price_list_items',
        'price_list_assignments',
        'discounts',
        // T-030 step 6: the eight Sales tables (docs/database.md sections 6.7
        // and 6.8, plus this task's own sale_holds).
        'payment_methods',
        'cash_shifts',
        'cash_movements',
        'approval_requests',
        'sales',
        'sale_items',
        'sale_tenders',
        'sale_holds',
        // T-032 step 2: the three finance tables (docs/database.md section
        // 6.10).
        'accounts',
        'fiscal_years',
        'fiscal_periods',
        // T-033 step A2: the two journal tables (docs/database.md section
        // 6.10).
        'journal_entries',
        'journal_lines',
        // T-042 step A1: the two cash and bank tables (docs/database.md
        // section 6.10).
        'financial_accounts',
        'bank_transactions',
        // T-034 step 4: the six Purchasing tables.
        'suppliers',
        'purchase_requests',
        'purchase_orders',
        'purchase_order_items',
        'purchase_request_items',
        'purchase_order_receipt_applications',
        // T-040 step 2: the five notification tables (docs/database.md
        // section 6.16, plus this task's own notification_consents).
        'notification_templates',
        'channel_configs',
        'deliveries',
        'notifications',
        'notification_consents',
        // T-038 step 2: the four HR tables (docs/database.md section 6.12).
        'departments',
        'designations',
        'employee_profiles',
        'employee_documents',
        // T-041 step 1: the seven attendance tables (docs/database.md section
        // 6.12).
        'shifts',
        'shift_assignments',
        'attendance_records',
        'attendance_record_voids',
        'attendance_corrections',
        'attendance_days',
        'overtime_records',
        // T-044 step 1: the five leave tables (docs/database.md section
        // 6.12).
        'leave_types',
        'leave_requests',
        'leave_request_days',
        'leave_ledger_entries',
        'leave_balances',
        // T-046 step A1: the three expense tables (docs/database.md section
        // 6.11).
        'expense_categories',
        'expenses',
        'expense_payments',
        // T-048 step A2: the five payroll tables (docs/database.md section
        // 6.13).
        'pay_components',
        'salary_structures',
        'salary_structure_components',
        'employee_salary_assignments',
        'employee_salary_components',
    ]);

    sort($tables);

    return $tables;
}

/**
 * How many migration files the tenant tree holds.
 *
 * **Derived, because the identity it used to be written as has broken.**
 * Three sites used `count(tenantBaselineTables())` as a stand-in for the
 * number of tenant migration files - the highest catalogue version, the
 * published row count, the version after the baseline. That held only
 * because T-008 shipped one table per file. T-010 was planned to break it
 * with a step that creates no table (AC-10's foreign key); Ruling 3
 * correction (c) withdrew that step, so T-010 ships eight files and eight
 * tables and the identity happens to hold again. One number with two homes
 * is FP-181's shape regardless, so the number comes from the tree itself.
 *
 * It globs rather than calling `migrationTreeSources()`, which is declared in
 * a *test file*: a filtered single-file run that never loads that file would
 * otherwise die on an undefined function, and one of the three callers lives
 * in `packages/kernel/tests`. The directory still has one authority,
 * {@see migrationTreeDirectory()}.
 */
function tenantMigrationFileCount(): int
{
    $directory = migrationTreeDirectory(MigrationTree::Tenant);

    return count(glob($directory.DIRECTORY_SEPARATOR.'*.php') ?: []);
}

/*
|--------------------------------------------------------------------------
| Where the two migration trees are
|--------------------------------------------------------------------------
|
| T-008 step 5. Three files apply or scan a tree - the static tree sweep, the
| source-rules scan and the baseline apply - and each of them used to build
| `database/migrations-tenant` out of a literal of its own. config/schema.php's
| `tenant_migration_path` is now the **one authority** for that location, and
| these two helpers are the only place the suite reads it, so a tree that moves
| moves for every caller at once.
|
| The master tree is deliberately *not* a configuration key: it is the
| directory Laravel itself discovers, so the framework is its authority and
| `database_path('migrations')` is how to ask.
|
| Both are proven to follow the configuration rather than merely agree with it:
| SchemaCataloguePublishTest moves the key and asserts the helpers move with it.
|
*/

/**
 * The tenant tree's path relative to the base path - the form `migrate --path`
 * takes.
 */
function tenantMigrationPath(): string
{
    return (string) config('schema.tenant_migration_path');
}

/**
 * The absolute directory of one migration tree.
 */
function migrationTreeDirectory(MigrationTree $tree): string
{
    return $tree === MigrationTree::Tenant
        ? base_path(tenantMigrationPath())
        : database_path('migrations');
}
