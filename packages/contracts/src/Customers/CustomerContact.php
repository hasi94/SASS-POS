<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Customers;

use InvalidArgumentException;

/**
 * An immutable view of one customer's contact data (T-040 AC-115).
 *
 * **Shape only**: the ids must be ULIDs (folded to upper case). Whether a
 * customer may be messaged is the notifications package's business, not this
 * constructor's. `status` is the customers package's own word and is carried
 * as a string so this contract imports nothing outside `Flexipos\Contracts`.
 */
final readonly class CustomerContact
{
    public string $id;

    public ?string $mergedIntoId;

    public function __construct(
        string $id,
        public bool $live,
        ?string $mergedIntoId,
        public string $status,
        public ?string $email,
        public ?string $phone,
    ) {
        if (preg_match('/\A[0-9A-Za-z]{26}\z/', $id) !== 1) {
            throw new InvalidArgumentException('[id] is not a 26-character ULID.');
        }

        if ($mergedIntoId !== null && preg_match('/\A[0-9A-Za-z]{26}\z/', $mergedIntoId) !== 1) {
            throw new InvalidArgumentException('[mergedIntoId] is not a 26-character ULID.');
        }

        $this->id = strtoupper($id);
        $this->mergedIntoId = $mergedIntoId === null ? null : strtoupper($mergedIntoId);
    }
}
