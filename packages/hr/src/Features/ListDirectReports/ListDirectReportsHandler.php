<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\ListDirectReports;

use Flexipos\Contracts\Access\EmployeeIdentities;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Profiles\ProfileDirectory;
use Flexipos\Hr\Profiles\ProfileRows;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Support\PageSize;
use Flexipos\Hr\Support\Refusals;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * The live employees whose profile names an employee as their manager, in
 * the directory shape, paged as the profile list is (T-038 plan step 17,
 * AC-54, AC-104).
 *
 * The manager must be a live employee (`not_found` otherwise, as every HR
 * read of a soft-deleted or unknown employee is, AC-49). The candidates are
 * the profiles naming the manager; access pages the live ones among them.
 */
final class ListDirectReportsHandler
{
    public const PERMISSION = HrPermissions::EMPLOYEES_VIEW;

    /** The cursor's list name: a cursor from another list is `cursor_invalid`. */
    public const LIST = 'direct_reports';

    public function __construct(
        private readonly Authorize $authorize,
        private readonly EmployeeIdentities $employees,
        private readonly ProfileRows $profiles,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(ListDirectReports $query): Page
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $managerId = Input::id($query->employeeId, 'employee_id');
        $size = PageSize::of($query->pageSize, (int) $this->config->get('hr.page_size', 50), (int) $this->config->get('hr.max_page_size', 200));
        $after = $query->cursor === null ? null : Cursor::decode($query->cursor, self::LIST, 2);

        if (! isset($this->employees->identitiesOf([$managerId])[$managerId])) {
            throw Refusals::notFound('employee', 'employee_id');
        }

        return ProfileDirectory::page(
            $this->employees,
            $this->profiles,
            $this->profiles->reporterIdsUnlocked($managerId),
            null,
            null,
            $after,
            $size,
            self::LIST,
        );
    }
}
