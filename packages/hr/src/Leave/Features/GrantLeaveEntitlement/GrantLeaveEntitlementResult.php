<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\GrantLeaveEntitlement;

/**
 * What a grant wrote: the new ledger entry's id and the days it carries, as
 * the four-decimal string the store holds.
 */
final readonly class GrantLeaveEntitlementResult
{
    public function __construct(
        public string $entryId,
        public string $days,
    ) {}
}
