<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\ListEmployeeProfiles;

use Flexipos\Contracts\Access\EmployeeIdentities;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Profiles\ProfileDirectory;
use Flexipos\Hr\Profiles\ProfileInput;
use Flexipos\Hr\Profiles\ProfileRows;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Support\PageSize;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * List employee profiles in the directory shape (T-038 plan step 17, AC-50,
 * AC-51, D-12, D-13).
 *
 * Authorized first, then every input is validated **before a statement
 * runs**: the page size (refused, never clamped), the cursor (this list's
 * own) and the filters. A filter, sort or search over a sensitive field is an
 * unknown key, refused `validation` by name and never echoing the value
 * (a filter over a value is an oracle for it).
 *
 * Identity never comes from a join. The HR filters pick the candidate
 * employee ids from `employee_profiles` (one column); access's published
 * contract pages the live ones among them by `code, id` with the `status`
 * and `name` filters; the page's profiles are then read in one statement
 * with the directory columns only. Nothing here selects a sensitive or an
 * internal column.
 */
final class ListEmployeeProfilesHandler
{
    public const PERMISSION = HrPermissions::EMPLOYEES_VIEW;

    /** The cursor's list name: a cursor from another list is `cursor_invalid`. */
    public const LIST = 'employee_profiles';

    public function __construct(
        private readonly Authorize $authorize,
        private readonly EmployeeIdentities $employees,
        private readonly ProfileRows $profiles,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(ListEmployeeProfiles $query): Page
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $size = PageSize::of($query->pageSize, (int) $this->config->get('hr.page_size', 50), (int) $this->config->get('hr.max_page_size', 200));
        $after = $query->cursor === null ? null : Cursor::decode($query->cursor, self::LIST, 2);

        $parsed = ProfileInput::filters($query->filters, $this->employees->statuses());

        if ($parsed['page_size'] !== null || $parsed['cursor'] !== null) {
            throw HrRefused::because(
                HrRefusal::Validation,
                'The page size and the cursor are arguments of the request, not filters.',
                'filters',
            );
        }

        $filters = $parsed['filters'];

        return ProfileDirectory::page(
            $this->employees,
            $this->profiles,
            $this->profiles->candidateIdsUnlocked($filters),
            $filters['status'] ?? null,
            $filters['name'] ?? null,
            $after,
            $size,
            self::LIST,
        );
    }
}
