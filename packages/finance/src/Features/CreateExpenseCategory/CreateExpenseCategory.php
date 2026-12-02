<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\CreateExpenseCategory;

/**
 * Create an expense category (T-046 AC-1 to AC-5).
 *
 * `body` is the decoded request: `code`, `name` and `account_id`. Every value is
 * validated by the handler in one fixed order; a key the operation does not
 * define is refused as an unknown field.
 */
final class CreateExpenseCategory
{
    /**
     * @param  array<array-key, mixed>  $body
     */
    public function __construct(
        public readonly array $body,
        public readonly ?string $actorId = null,
    ) {}
}
