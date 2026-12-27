<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Support;

use Flexipos\Payroll\Calculation\SalaryCalculation;
use Flexipos\Payroll\Components\PayComponentResult;
use Flexipos\Payroll\Components\PayComponentView;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Features\AssignSalary\AssignSalary;
use Flexipos\Payroll\Features\AssignSalary\AssignSalaryHandler;
use Flexipos\Payroll\Features\CalculateSalary\CalculateSalary;
use Flexipos\Payroll\Features\CalculateSalary\CalculateSalaryHandler;
use Flexipos\Payroll\Features\CloneSalaryStructure\CloneSalaryStructure;
use Flexipos\Payroll\Features\CloneSalaryStructure\CloneSalaryStructureHandler;
use Flexipos\Payroll\Features\CreatePayComponent\CreatePayComponent;
use Flexipos\Payroll\Features\CreatePayComponent\CreatePayComponentHandler;
use Flexipos\Payroll\Features\CreateSalaryStructure\CreateSalaryStructure;
use Flexipos\Payroll\Features\CreateSalaryStructure\CreateSalaryStructureHandler;
use Flexipos\Payroll\Features\DeactivatePayComponent\DeactivatePayComponent;
use Flexipos\Payroll\Features\DeactivatePayComponent\DeactivatePayComponentHandler;
use Flexipos\Payroll\Features\DeactivateSalaryStructure\DeactivateSalaryStructure;
use Flexipos\Payroll\Features\DeactivateSalaryStructure\DeactivateSalaryStructureHandler;
use Flexipos\Payroll\Features\DeletePayComponent\DeletePayComponent;
use Flexipos\Payroll\Features\DeletePayComponent\DeletePayComponentHandler;
use Flexipos\Payroll\Features\DeleteSalaryStructure\DeleteSalaryStructure;
use Flexipos\Payroll\Features\DeleteSalaryStructure\DeleteSalaryStructureHandler;
use Flexipos\Payroll\Features\GetPayComponent\GetPayComponent;
use Flexipos\Payroll\Features\GetPayComponent\GetPayComponentHandler;
use Flexipos\Payroll\Features\GetSalaryInForce\GetSalaryInForce;
use Flexipos\Payroll\Features\GetSalaryInForce\GetSalaryInForceHandler;
use Flexipos\Payroll\Features\GetSalaryStructure\GetSalaryStructure;
use Flexipos\Payroll\Features\GetSalaryStructure\GetSalaryStructureHandler;
use Flexipos\Payroll\Features\ListPayComponents\ListPayComponents;
use Flexipos\Payroll\Features\ListPayComponents\ListPayComponentsHandler;
use Flexipos\Payroll\Features\ListSalaryAssignments\ListSalaryAssignments;
use Flexipos\Payroll\Features\ListSalaryAssignments\ListSalaryAssignmentsHandler;
use Flexipos\Payroll\Features\ListSalaryOverrides\ListSalaryOverrides;
use Flexipos\Payroll\Features\ListSalaryOverrides\ListSalaryOverridesHandler;
use Flexipos\Payroll\Features\ListSalaryStructures\ListSalaryStructures;
use Flexipos\Payroll\Features\ListSalaryStructures\ListSalaryStructuresHandler;
use Flexipos\Payroll\Features\ReactivatePayComponent\ReactivatePayComponent;
use Flexipos\Payroll\Features\ReactivatePayComponent\ReactivatePayComponentHandler;
use Flexipos\Payroll\Features\ReactivateSalaryStructure\ReactivateSalaryStructure;
use Flexipos\Payroll\Features\ReactivateSalaryStructure\ReactivateSalaryStructureHandler;
use Flexipos\Payroll\Features\ReplaceStructureLines\ReplaceStructureLines;
use Flexipos\Payroll\Features\ReplaceStructureLines\ReplaceStructureLinesHandler;
use Flexipos\Payroll\Features\SetSalaryOverride\SetSalaryOverride;
use Flexipos\Payroll\Features\SetSalaryOverride\SetSalaryOverrideHandler;
use Flexipos\Payroll\Features\UpdatePayComponent\UpdatePayComponent;
use Flexipos\Payroll\Features\UpdatePayComponent\UpdatePayComponentHandler;
use Flexipos\Payroll\Features\UpdateSalaryStructure\UpdateSalaryStructure;
use Flexipos\Payroll\Features\UpdateSalaryStructure\UpdateSalaryStructureHandler;
use Flexipos\Payroll\Salaries\HistoryPage;
use Flexipos\Payroll\Salaries\SalaryAssignmentResult;
use Flexipos\Payroll\Salaries\SalaryAssignmentView;
use Flexipos\Payroll\Salaries\SalaryOverrideResult;
use Flexipos\Payroll\Salaries\SalaryOverrideView;
use Flexipos\Payroll\Structures\SalaryStructureResult;
use Flexipos\Payroll\Structures\SalaryStructureSummary;
use Flexipos\Payroll\Structures\SalaryStructureView;
use Flexipos\Payroll\Support\Page;
use Illuminate\Support\Str;

/**
 * One call per operation, through the container, as a test needs it (T-048 plan
 * step E1): each takes the request body or id and the acting employee, and
 * returns what the handler returns.
 */
final class PayrollOps
{
    public static function ulid(): string
    {
        return strtoupper((string) Str::ulid());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function componentBody(array $overrides = []): array
    {
        return array_merge([
            'component_id' => self::ulid(), 'code' => 'transport', 'name' => 'Transport allowance',
            'kind' => 'earning', 'calculation' => 'fixed', 'is_taxable' => true,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function structureBody(array $overrides = []): array
    {
        return array_merge(['structure_id' => self::ulid(), 'code' => 'cashier', 'name' => 'Cashier pay'], $overrides);
    }

    /**
     * An assignment of no structure, basic `5000`, monthly, from 2026-10-01, unless overridden.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function assignmentBody(string $employeeId, array $overrides = []): array
    {
        return array_merge([
            'assignment_id' => self::ulid(), 'employee_id' => $employeeId, 'effective_from' => '2026-10-01',
            'salary_structure_id' => null, 'basic_salary' => '5000', 'pay_frequency' => 'monthly',
        ], $overrides);
    }

    /**
     * An override from 2026-10-01 with no value field: the caller adds `amount`, `percent` or `clear`.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function overrideBody(string $employeeId, string $componentId, array $overrides = []): array
    {
        return array_merge([
            'override_id' => self::ulid(), 'employee_id' => $employeeId, 'component_id' => $componentId, 'effective_from' => '2026-10-01',
        ], $overrides);
    }

    /**
     * @param  array<array-key, mixed>  $fields
     */
    public static function assignSalary(array $fields, ?string $actor): SalaryAssignmentResult
    {
        return app(AssignSalaryHandler::class)->handle(new AssignSalary($fields, $actor));
    }

    /**
     * @param  array<array-key, mixed>  $fields
     */
    public static function setOverride(array $fields, ?string $actor): SalaryOverrideResult
    {
        return app(SetSalaryOverrideHandler::class)->handle(new SetSalaryOverride($fields, $actor));
    }

    /**
     * @param  array<array-key, mixed>  $filters
     * @return HistoryPage<SalaryAssignmentView>
     */
    public static function listAssignments(array $filters, mixed $size, mixed $cursor, ?string $actor): HistoryPage
    {
        return app(ListSalaryAssignmentsHandler::class)->handle(new ListSalaryAssignments($filters, $size, $cursor, $actor));
    }

    /**
     * @param  array<array-key, mixed>  $filters
     * @return HistoryPage<SalaryOverrideView>
     */
    public static function listOverrides(array $filters, mixed $size, mixed $cursor, ?string $actor): HistoryPage
    {
        return app(ListSalaryOverridesHandler::class)->handle(new ListSalaryOverrides($filters, $size, $cursor, $actor));
    }

    /**
     * @param  array<array-key, mixed>  $fields
     */
    public static function getInForce(array $fields, ?string $actor): SalaryAssignmentView
    {
        return app(GetSalaryInForceHandler::class)->handle(new GetSalaryInForce($fields, $actor));
    }

    /**
     * @param  array<array-key, mixed>  $fields
     */
    public static function calculate(array $fields, ?string $actor): SalaryCalculation
    {
        return app(CalculateSalaryHandler::class)->handle(new CalculateSalary($fields, $actor));
    }

    /**
     * What a call refused with, as `[reason, field, context]`, or null when it did not refuse.
     *
     * @return array{0: string, 1: ?string, 2: array<string, mixed>}|null
     */
    public static function refusal(callable $call): ?array
    {
        try {
            $call();
        } catch (PayrollRefused $e) {
            return [$e->reason->value, $e->field, $e->context];
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $fields
     */
    public static function createComponent(array $fields, ?string $actor): PayComponentResult
    {
        return app(CreatePayComponentHandler::class)->handle(new CreatePayComponent($fields, $actor));
    }

    /**
     * @param  array<array-key, mixed>  $fields
     */
    public static function updateComponent(mixed $id, array $fields, ?string $actor): PayComponentView
    {
        return app(UpdatePayComponentHandler::class)->handle(new UpdatePayComponent($id, $fields, $actor));
    }

    public static function deactivateComponent(mixed $id, ?string $actor): PayComponentView
    {
        return app(DeactivatePayComponentHandler::class)->handle(new DeactivatePayComponent($id, $actor));
    }

    public static function reactivateComponent(mixed $id, ?string $actor): PayComponentView
    {
        return app(ReactivatePayComponentHandler::class)->handle(new ReactivatePayComponent($id, $actor));
    }

    public static function deleteComponent(mixed $id, ?string $actor): PayComponentView
    {
        return app(DeletePayComponentHandler::class)->handle(new DeletePayComponent($id, $actor));
    }

    public static function getComponent(mixed $id, ?string $actor): PayComponentView
    {
        return app(GetPayComponentHandler::class)->handle(new GetPayComponent($id, $actor));
    }

    /**
     * @param  array<array-key, mixed>  $filters
     * @return Page<PayComponentView>
     */
    public static function listComponents(array $filters, mixed $size, mixed $afterCode, mixed $afterId, ?string $actor): Page
    {
        return app(ListPayComponentsHandler::class)->handle(new ListPayComponents($filters, $size, $afterCode, $afterId, $actor));
    }

    /**
     * @param  array<array-key, mixed>  $fields
     */
    public static function createStructure(array $fields, ?string $actor): SalaryStructureResult
    {
        return app(CreateSalaryStructureHandler::class)->handle(new CreateSalaryStructure($fields, $actor));
    }

    /**
     * @param  array<array-key, mixed>  $fields
     */
    public static function updateStructure(mixed $id, array $fields, ?string $actor): SalaryStructureView
    {
        return app(UpdateSalaryStructureHandler::class)->handle(new UpdateSalaryStructure($id, $fields, $actor));
    }

    public static function deactivateStructure(mixed $id, ?string $actor): SalaryStructureView
    {
        return app(DeactivateSalaryStructureHandler::class)->handle(new DeactivateSalaryStructure($id, $actor));
    }

    public static function reactivateStructure(mixed $id, ?string $actor): SalaryStructureView
    {
        return app(ReactivateSalaryStructureHandler::class)->handle(new ReactivateSalaryStructure($id, $actor));
    }

    public static function deleteStructure(mixed $id, ?string $actor): SalaryStructureView
    {
        return app(DeleteSalaryStructureHandler::class)->handle(new DeleteSalaryStructure($id, $actor));
    }

    /**
     * @param  array<array-key, mixed>  $fields
     */
    public static function replaceLines(array $fields, ?string $actor): SalaryStructureView
    {
        return app(ReplaceStructureLinesHandler::class)->handle(new ReplaceStructureLines($fields, $actor));
    }

    /**
     * @param  array<array-key, mixed>  $fields
     */
    public static function cloneStructure(array $fields, ?string $actor): SalaryStructureResult
    {
        return app(CloneSalaryStructureHandler::class)->handle(new CloneSalaryStructure($fields, $actor));
    }

    public static function getStructure(mixed $id, ?string $actor): SalaryStructureView
    {
        return app(GetSalaryStructureHandler::class)->handle(new GetSalaryStructure($id, $actor));
    }

    /**
     * @param  array<array-key, mixed>  $filters
     * @return Page<SalaryStructureSummary>
     */
    public static function listStructures(array $filters, mixed $size, mixed $afterCode, mixed $afterId, ?string $actor): Page
    {
        return app(ListSalaryStructuresHandler::class)->handle(new ListSalaryStructures($filters, $size, $afterCode, $afterId, $actor));
    }
}
