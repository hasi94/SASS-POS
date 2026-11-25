<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\GetDesignation;

use Flexipos\Hr\Designations\DesignationRows;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Org\ProfileCensus;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;

/**
 * Read one designation (T-038 plan step 13, AC-38): the list's fields plus
 * `live_profile_count` (profiles whose employee is live, D-46, the reading
 * of "behaves as AC-26"). An unknown or soft-deleted id is `not_found`.
 */
final class GetDesignationHandler
{
    public const PERMISSION = HrPermissions::DESIGNATIONS_VIEW;

    public function __construct(
        private readonly Authorize $authorize,
        private readonly DesignationRows $rows,
        private readonly ProfileCensus $profiles,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws HrRefused
     */
    public function handle(GetDesignation $query): array
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $id = Input::id($query->designationId, 'designation_id');
        $row = $this->rows->liveByIdUnlocked($id);

        if ($row === null) {
            throw Refusals::notFound('designation', 'designation_id');
        }

        return $this->rows->present($row) + [
            'live_profile_count' => $this->profiles->withDesignation($id, false),
        ];
    }
}
