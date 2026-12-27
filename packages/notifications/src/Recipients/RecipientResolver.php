<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Recipients;

use Flexipos\Contracts\Access\EmployeeDirectory;
use Flexipos\Contracts\Access\RoleHolders;
use Flexipos\Contracts\Customers\CustomerContacts;
use Flexipos\Contracts\Notifications\Category;
use Flexipos\Contracts\Notifications\RecipientType;

/**
 * Reads a recipient through the published contracts and applies
 * {@see RecipientRules} (T-040 AC-51, AC-68, AC-73; plan Ruling 7 step 4).
 *
 * **Two unlocked reads, advisory at request time and asked again at the
 * attempt**, where the answer decides. An employee goes through
 * `EmployeeDirectory::isLive` and, only when live, `RoleHolders::actingAmong`
 * (the platform's one authority for "acting", so no list of statuses is copied
 * here); a customer goes through `CustomerContacts::contactOf`. Nothing in
 * this package reads `employees` or `customers` itself.
 */
final class RecipientResolver
{
    public function __construct(
        private readonly EmployeeDirectory $employees,
        private readonly RoleHolders $holders,
        private readonly CustomerContacts $customers,
    ) {}

    public function check(RecipientType $type, string $recipientId, Category $category): RecipientCheck
    {
        if ($type === RecipientType::Employee) {
            $live = $this->employees->isLive($recipientId);
            $acting = $live && in_array(
                strtoupper($recipientId),
                array_map('strtoupper', $this->holders->actingAmong([$recipientId])),
                true,
            );

            return new RecipientCheck(RecipientRules::employee($live, $acting), null);
        }

        $contact = $this->customers->contactOf($recipientId);

        return new RecipientCheck(RecipientRules::customer($contact, $category), $contact);
    }
}
