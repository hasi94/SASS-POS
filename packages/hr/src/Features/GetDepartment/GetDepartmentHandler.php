<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\GetDepartment;

use Flexipos\Hr\Departments\DepartmentRows;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Org\ProfileCensus;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;

/**
 * Read one department (T-038 plan step 12, AC-26, AC-54).
 *
 * The list's fields plus `child_count` (live children) and
 * `live_profile_count` (profiles whose employee is live, D-46). The head is
 * an id only. An unknown or soft-deleted id is `not_found`.
 */
final class GetDepartmentHandler
{
    public const PERMISSION = HrPermissions::DEPARTMENTS_VIEW;

    public function __construct(
        private readonly Authorize $authorize,
        private readonly DepartmentRows $rows,
        private readonly ProfileCensus $profiles,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws HrRefused
     */
    public function handle(GetDepartment $query): array
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $id = Input::id($query->departmentId, 'department_id');
        $row = $this->rows->liveByIdUnlocked($id);

        if ($row === null) {
            throw Refusals::notFound('department', 'department_id');
        }

        return $this->rows->present($row) + [
            'child_count' => $this->rows->liveChildCountUnlocked($id),
            'live_profile_count' => $this->profiles->inDepartment($id, false),
        ];
    }
}
