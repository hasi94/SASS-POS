<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\GetLeaveRequest;

use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Leave\Rows\RequestDayRows;
use Flexipos\Hr\Leave\Rows\RequestRows;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;

/**
 * Read one leave request (T-044 plan step 13, AC-45): the fields of the list and
 * its counted dates with their quantities, in date order. An unknown id is
 * `not_found`. Nothing joins a parent, so a request of a soft-deleted employee
 * or of an inactive type is still read.
 */
final class GetLeaveRequestHandler
{
    public const PERMISSION = LeavePermissions::VIEW;

    /** @var list<HrRefusal> */
    public const REFUSALS = [HrRefusal::NotPermitted, HrRefusal::Validation, HrRefusal::NotFound];

    public function __construct(
        private readonly Authorize $authorize,
        private readonly RequestRows $requests,
        private readonly RequestDayRows $days,
    ) {}

    /**
     * @return array<string, mixed> the request's fields and `counted_dates`
     *
     * @throws HrRefused
     */
    public function handle(GetLeaveRequest $query): array
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $id = Input::id($query->requestId, 'request_id');
        $row = $this->requests->byIdUnlocked($id);

        if ($row === null) {
            throw Refusals::notFound('leave request', 'request_id');
        }

        return $this->requests->present($row) + ['counted_dates' => $this->days->ofRequestUnlocked($id)];
    }
}
