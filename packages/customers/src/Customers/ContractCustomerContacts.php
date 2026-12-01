<?php

declare(strict_types=1);

namespace Flexipos\Customers\Customers;

use Flexipos\Contracts\Customers\CustomerContact;
use Flexipos\Contracts\Customers\CustomerContacts;
use Flexipos\Customers\Support\TenantConnection;
use Illuminate\Support\Str;

/**
 * The published door onto a customer's contact data (T-040 AC-115, D-42).
 *
 * `CustomersServiceProvider` binds `CustomerContacts` to this class, so the
 * notifications package reads a customer's address, status and liveness
 * without ever naming the `customers` table.
 *
 * **One plain read, with no `deleted_at` filter on purpose.** A merge
 * soft-deletes the source customer, and the caller has to tell "merged
 * away" and "deleted" from "never existed": those are answered, with `live`
 * false and `mergedIntoId` set for a merge, and only an id nobody holds is
 * answered with nothing. It selects exactly the six columns the contract
 * carries and no maintained column (credit balance, loyalty points).
 *
 * The id is folded to upper case before the read, like every id the
 * customers slices accept; text that is not a 26-character ULID is answered
 * with nothing without touching the database.
 */
final class ContractCustomerContacts implements CustomerContacts
{
    public function __construct(private readonly TenantConnection $tenant) {}

    public function contactOf(string $customerId): ?CustomerContact
    {
        if (strlen($customerId) !== 26 || ! Str::isUlid($customerId)) {
            return null;
        }

        $row = $this->tenant->get()
            ->table('customers')
            ->select(['id', 'deleted_at', 'merged_into_id', 'status', 'email', 'phone'])
            ->where('id', strtoupper($customerId))
            ->first();

        if ($row === null) {
            return null;
        }

        return new CustomerContact(
            (string) $row->id,
            $row->deleted_at === null,
            $row->merged_into_id === null ? null : (string) $row->merged_into_id,
            (string) $row->status,
            $row->email === null ? null : (string) $row->email,
            $row->phone === null ? null : (string) $row->phone,
        );
    }
}
